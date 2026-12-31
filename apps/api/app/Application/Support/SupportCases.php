<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\DriverChangeAsked;
use App\Events\SupportCaseChanged;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
use App\Models\SupportSlaTarget;
use App\Models\SupportTeam;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Support cases with response and resolution targets (audit G-129).
 *
 * Every request for help becomes a case: a driver stuck at a door, a customer
 * with a problem on an order, a dispute. A case is routed to a team, may be
 * assigned to one person, and carries the times by which it must be answered
 * and resolved, from the targets for its priority. A scheduled job flags the
 * ones that missed; the flag stays even after the case is closed, because a
 * target that was missed was missed.
 */
final class SupportCases
{
    public const TOPICS = ['driver_stuck', 'order_late', 'order_wrong', 'payment', 'account', 'dispute', 'other'];

    public const PRIORITIES = ['urgent', 'high', 'normal', 'low'];

    /** What a customer may write to support about (TL-011). */
    public const CUSTOMER_TOPICS = ['order_late', 'order_wrong', 'payment', 'account', 'other'];

    /** The steps of a case its requester sees: their own messages and support's replies. */
    private const REQUESTER_VISIBLE = ['customer_message', 'replied'];

    /** Used when the targets table is empty, so a case can always open. */
    private const FALLBACK_TARGETS = [
        'urgent' => [5, 60], 'high' => [15, 240], 'normal' => [60, 1440], 'low' => [240, 4320],
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array{order?: ?Order, delivery?: ?Delivery, dispute?: ?Dispute}  $about
     */
    public function open(string $source, string $topic, string $priority, ?User $requester, ?string $message, string $teamCode, array $about = []): SupportCase
    {
        $order = $about['order'] ?? null;
        $delivery = $about['delivery'] ?? null;
        $dispute = $about['dispute'] ?? null;

        $cityId = ($order === null ? null : Branch::withTrashed()->whereKey($order->branch_id)->value('city_id'))
            ?? app(CityDirectory::class)->defaultId();
        [$respond, $resolve] = $this->targets($priority);
        $opened = now();

        return DB::transaction(function () use ($source, $topic, $priority, $requester, $message, $teamCode, $order, $delivery, $dispute, $cityId, $respond, $resolve, $opened): SupportCase {
            $team = SupportTeam::where('code', $teamCode)->where('active', true)->first();

            $case = SupportCase::create([
                'reference' => 'SC-'.strtoupper(Str::random(8)),
                'source' => $source,
                'topic_code' => $topic,
                'message' => $message === null || trim($message) === '' ? null : trim($message),
                'priority' => $priority,
                'status' => 'open',
                'support_team_id' => $team?->getKey(),
                'requester_id' => $requester?->id,
                'city_id' => $cityId,
                'order_id' => $order?->id,
                'delivery_id' => $delivery?->id,
                'dispute_id' => $dispute?->getKey(),
                'opened_at' => $opened,
                'respond_by' => $opened->copy()->addMinutes($respond),
                'resolve_by' => $opened->copy()->addMinutes($resolve),
            ]);

            $this->event($case, 'opened', $requester, null);

            return $case;
        });
    }

    /**
     * A driver's help request on a delivery. Sent again, it is the same case.
     */
    public function openForDriverHelp(Delivery $delivery, User $driverUser, string $reason): SupportCase
    {
        $existing = SupportCase::where('delivery_id', $delivery->id)->where('source', 'driver_help')->where('status', '!=', 'resolved')->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->open('driver_help', 'driver_stuck', 'urgent', $driverUser, $reason, 'operations', [
                'delivery' => $delivery,
                'order' => $delivery->order instanceof Order ? $delivery->order : null,
            ]);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                return SupportCase::where('delivery_id', $delivery->id)->where('source', 'driver_help')->where('status', '!=', 'resolved')->firstOrFail();
            }

            throw $e;
        }
    }

    /**
     * A restaurant asks TastyLife for another driver on a live delivery
     * (portal redesign: "Change" beside the driver). Dispatch stays
     * TastyLife's: operations gets an urgent case on the order. Asked again
     * while it is open, it is the same case.
     */
    public function onDriverChangeAsked(DriverChangeAsked $event): void
    {
        $order = Order::find($event->orderId);
        $by = User::find($event->userId);
        if ($order === null || $by === null) {
            return;
        }
        $open = SupportCase::where('order_id', $order->id)->where('source', 'restaurant')->where('topic_code', 'driver_stuck')->where('status', '!=', 'resolved')->exists();
        if ($open) {
            return;
        }

        $why = match ($event->reason) {
            'late' => __('the driver is late'),
            'unreachable' => __('the driver cannot be reached'),
            'wrong_way' => __('the driver is going the wrong way'),
            'behaviour' => __("the driver's behaviour"),
            default => __('another reason'),
        };
        $message = __('The restaurant asks for another driver: :reason', ['reason' => $why])
            .($event->note === null || trim($event->note) === '' ? '' : ' - '.trim($event->note));

        $case = $this->open('restaurant', 'driver_stuck', 'urgent', $by, $message, 'operations', [
            'order' => $order,
            'delivery' => Delivery::find($event->deliveryId),
        ]);
        $this->audit->record(action: 'support.driver_change_asked', subject: $case, actor: $by, after: ['order' => $order->public_id, 'reason' => $event->reason]);
    }

    public function openForDispute(Dispute $dispute, Order $order, User $opener): SupportCase
    {
        $team = $dispute->getAttribute('opened_by_party') === 'restaurant' ? 'restaurant-success' : 'customer-care';

        return $this->open('dispute', 'dispute', 'normal', $opener, null, $team, ['order' => $order, 'dispute' => $dispute]);
    }

    /** When support has promised to answer about a dispute, or null. */
    public function respondByForDispute(Dispute $dispute): ?Carbon
    {
        $at = SupportCase::where('dispute_id', $dispute->getKey())->orderByDesc('id')->value('respond_by');

        return $at === null ? null : Carbon::parse($at);
    }

    public function resolveForDispute(Dispute $dispute, ?User $actor): void
    {
        SupportCase::where('dispute_id', $dispute->getKey())->where('status', '!=', 'resolved')->get()
            ->each(fn (SupportCase $case) => $this->resolve($case, $actor, 'dispute_closed'));
    }

    public function assign(SupportCase $case, ?SupportTeam $team, ?User $assignee, User $actor): SupportCase
    {
        if ($assignee !== null && $team !== null && ! $team->members()->whereKey($assignee->id)->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['assignee_id' => [__('That person is not in the chosen team.')]]);
        }

        return DB::transaction(function () use ($case, $team, $assignee, $actor): SupportCase {
            $before = ['team' => $case->getAttribute('support_team_id'), 'assigned_to' => $case->getAttribute('assigned_to')];
            $case->forceFill([
                'support_team_id' => $team?->getKey() ?? $case->getAttribute('support_team_id'),
                'assigned_to' => $assignee?->id,
            ])->save();
            $this->event($case, 'assigned', $actor, null);
            $this->audit->record('support.case_assigned', $case, $actor, null, $before, [
                'team' => $case->getAttribute('support_team_id'), 'assigned_to' => $case->getAttribute('assigned_to'),
            ]);

            return $case;
        });
    }

    /** The first answer: stops the response clock. */
    public function acknowledge(SupportCase $case, User $actor, ?string $note): SupportCase
    {
        if ($case->getAttribute('status') !== 'open') {
            throw DomainException::of(ErrorCode::InvalidStageTransition, ['from' => $case->getAttribute('status'), 'to' => 'acknowledged']);
        }

        return DB::transaction(function () use ($case, $actor, $note): SupportCase {
            $case->forceFill(['status' => 'acknowledged', 'first_response_at' => now()])->save();
            $this->event($case, 'acknowledged', $actor, $note);
            $this->tellRequester($case, 'status');

            return $case;
        });
    }

    public function resolve(SupportCase $case, ?User $actor, string $code, ?string $note = null): SupportCase
    {
        if ($case->getAttribute('status') === 'resolved') {
            throw DomainException::of(ErrorCode::InvalidStageTransition, ['from' => 'resolved', 'to' => 'resolved']);
        }

        return DB::transaction(function () use ($case, $actor, $code, $note): SupportCase {
            $case->forceFill([
                'status' => 'resolved',
                'resolution_code' => $code,
                'resolved_at' => now(),
                'first_response_at' => $case->getAttribute('first_response_at') ?? now(),
            ])->save();
            $this->event($case, 'resolved', $actor, $note);
            $this->tellRequester($case, 'status');

            return $case;
        });
    }

    /**
     * A customer writes to support from the app (TL-011): about one of their
     * orders, or about anything else.
     */
    public function openForCustomer(User $requester, string $topic, string $message, ?Order $order): SupportCase
    {
        return $this->open('customer', $topic, $topic === 'order_late' ? 'high' : 'normal',
            $requester, $message, 'customer-care', ['order' => $order]);
    }

    /**
     * The requests a person sent, newest first, as they see them.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function forRequester(User $requester, int $perPage = 20): LengthAwarePaginator
    {
        $page = SupportCase::where('requester_id', $requester->id)
            ->where('source', 'customer')
            ->with('order:id,public_id,reference,restaurant_name')
            ->withCount(['events as replies_count' => fn ($q) => $q->where('action', 'replied')])
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $page->setCollection($page->getCollection()->map(fn (SupportCase $case): array => $this->presentForRequester($case)));

        return $page;
    }

    /**
     * One request with its conversation, for the person who sent it.
     *
     * @return array<string, mixed>
     */
    public function requesterCase(User $requester, string $publicId): array
    {
        $case = $this->ownCase($requester, $publicId);

        return $this->presentForRequester($case) + ['messages' => $this->conversation($case)];
    }

    /**
     * The requester adds to their own request. A closed one is not reopened:
     * they are asked to send a new one, so it reaches someone.
     *
     * @return array<string, mixed>
     */
    public function addRequesterMessage(User $requester, string $publicId, string $message): array
    {
        $case = $this->ownCase($requester, $publicId);

        if ($case->getAttribute('status') === 'resolved') {
            throw DomainException::of(ErrorCode::ValidationFailed, ['message' => [__('This request is closed. Send a new one if you still need help.')]]);
        }

        $this->event($case, 'customer_message', $requester, $message);

        return $this->requesterCase($requester, $publicId);
    }

    /**
     * Support answers the customer who asked (TL-011). Seen in the app and
     * sent to their phone; the first answer stops the response clock.
     */
    public function reply(SupportCase $case, User $actor, string $message): SupportCaseEvent
    {
        return DB::transaction(function () use ($case, $actor, $message): SupportCaseEvent {
            if ($case->getAttribute('status') === 'open') {
                $case->forceFill(['status' => 'acknowledged', 'first_response_at' => now()])->save();
            }

            $event = $this->event($case, 'replied', $actor, $message);
            $this->tellRequester($case, 'reply');

            return $event;
        });
    }

    /**
     * A customer's own message to support moved on or was answered: they
     * are told, in their inbox and on their phone unless they turned order
     * updates off (plan S3; Notifications decides, on SupportCaseChanged).
     * Only for what they sent from the app: a dispute's case tells them
     * through the dispute (Disputes::transition), and a driver's is not a
     * customer's.
     */
    private function tellRequester(SupportCase $case, string $change): void
    {
        $requesterId = $case->getAttribute('requester_id');

        if ($requesterId === null || $case->getAttribute('source') !== 'customer') {
            return;
        }

        event(new SupportCaseChanged(
            (int) $requesterId,
            (string) $case->getAttribute('public_id'),
            'request',
            (string) $case->getAttribute('reference'),
            $change,
            (string) $case->getAttribute('status'),
        ));
    }

    /**
     * The case opened with a dispute: its reference is the one the customer
     * is given, and its response target the time they are promised an
     * answer by (plan S2).
     */
    public static function forDispute(int $disputeId): ?SupportCase
    {
        return SupportCase::where('dispute_id', $disputeId)->where('source', 'dispute')->orderBy('id')->first();
    }

    private function ownCase(User $requester, string $publicId): SupportCase
    {
        return SupportCase::where('public_id', $publicId)
            ->where('requester_id', $requester->id)
            ->where('source', 'customer')
            ->with('order:id,public_id,reference,restaurant_name')
            ->withCount(['events as replies_count' => fn ($q) => $q->where('action', 'replied')])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /**
     * Allow-listed: no team, assignee, priority, targets or staff notes.
     *
     * @return array<string, mixed>
     */
    private function presentForRequester(SupportCase $case): array
    {
        $order = $case->getRelationValue('order');

        return [
            'id' => $case->getAttribute('public_id'),
            'reference' => $case->getAttribute('reference'),
            'topic' => $case->getAttribute('topic_code'),
            // open | acknowledged (support has answered or is on it) | resolved
            'status' => $case->getAttribute('status'),
            'message' => $case->getAttribute('message'),
            'order' => $order instanceof Order ? [
                'id' => $order->public_id,
                'reference' => $order->reference,
                'restaurant' => $order->restaurant_name,
            ] : null,
            'replies' => (int) $case->getAttribute('replies_count'),
            'opened_at' => $case->getAttribute('opened_at')?->toIso8601String(),
            'resolved_at' => $case->getAttribute('resolved_at')?->toIso8601String(),
        ];
    }

    /** @return list<array{from: string, body: string, at: ?string}> */
    private function conversation(SupportCase $case): array
    {
        $messages = [];
        $first = $case->getAttribute('message');
        if (is_string($first) && $first !== '') {
            $messages[] = ['from' => 'you', 'body' => $first, 'at' => $case->getAttribute('opened_at')?->toIso8601String()];
        }

        $events = SupportCaseEvent::where('support_case_id', $case->getKey())
            ->whereIn('action', self::REQUESTER_VISIBLE)
            ->whereNotNull('note')
            ->orderBy('occurred_at')->orderBy('id')
            ->get();

        foreach ($events as $event) {
            $messages[] = [
                'from' => $event->getAttribute('action') === 'replied' ? 'support' : 'you',
                'body' => (string) $event->getAttribute('note'),
                'at' => $event->getAttribute('occurred_at')?->toIso8601String(),
            ];
        }

        return $messages;
    }

    public function note(SupportCase $case, User $actor, string $note): SupportCaseEvent
    {
        return $this->event($case, 'note', $actor, $note);
    }

    /**
     * Flag every case that has missed a target. Run by the scheduler.
     *
     * @return array{response: int, resolution: int}
     */
    public function flagBreaches(): array
    {
        $now = now();

        $newlyLate = SupportCase::whereNull('response_breached_at')
            ->where('respond_by', '<', $now)
            ->where(fn ($q) => $q->whereNull('first_response_at')->orWhereColumn('first_response_at', '>', 'respond_by'));

        // Unanswered and still open: moved up a priority, once (staging
        // report, R11). Every open case on staging had missed its target for
        // days and nothing told anyone; now each one climbs the queue the
        // moment it is late, and its history says why.
        $toEscalate = (clone $newlyLate)->whereNull('first_response_at')->where('status', '<>', 'resolved')->get();

        $response = $newlyLate->update(['response_breached_at' => $now, 'updated_at' => $now]);

        foreach ($toEscalate as $case) {
            $this->escalate($case);
        }

        $resolution = SupportCase::whereNull('resolution_breached_at')
            ->where('resolve_by', '<', $now)
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhereColumn('resolved_at', '>', 'resolve_by'))
            ->update(['resolution_breached_at' => $now, 'updated_at' => $now]);

        return ['response' => $response, 'resolution' => $resolution];
    }

    /** The next priority up, for a case that missed its answer target. */
    private const ESCALATES_TO = ['low' => 'normal', 'normal' => 'high', 'high' => 'urgent'];

    private function escalate(SupportCase $case): void
    {
        $to = self::ESCALATES_TO[(string) $case->getAttribute('priority')] ?? null;

        DB::transaction(function () use ($case, $to): void {
            if ($to !== null) {
                $case->forceFill(['priority' => $to])->save();
            }

            // The console words the action in the reader's language.
            $this->event($case, $to === null ? 'escalated_urgent' : 'escalated', null, null);
        });
    }

    /**
     * @return array{0: int, 1: int} minutes to respond, minutes to resolve
     */
    private function targets(string $priority): array
    {
        $row = SupportSlaTarget::where('priority', $priority)->first();

        if ($row === null) {
            return self::FALLBACK_TARGETS[$priority] ?? self::FALLBACK_TARGETS['normal'];
        }

        return [(int) $row->getAttribute('response_minutes'), (int) $row->getAttribute('resolution_minutes')];
    }

    private function event(SupportCase $case, string $action, ?User $actor, ?string $note): SupportCaseEvent
    {
        return SupportCaseEvent::create([
            'support_case_id' => $case->getKey(),
            'action' => $action,
            'actor_id' => $actor?->id,
            'note' => $note === null || trim($note) === '' ? null : trim($note),
            'occurred_at' => now(),
        ]);
    }
}
