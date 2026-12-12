<?php

declare(strict_types=1);

namespace App\Application\Disputes;

use App\Application\Audit\AuditLogger;
use App\Application\Support\SupportCases;
use App\Domain\Disputes\DisputeReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\SupportCaseChanged;
use App\Models\Branch;
use App\Models\Dispute;
use App\Models\DisputeEvent;
use App\Models\DisputePhoto;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Disputes on an order and how they are resolved (audit G-123).
 *
 * A customer or the restaurant opens one; TastyLife staff investigate and
 * resolve or reject it. Every step - opening, comments, assignment, each
 * status change and the resolution - is written to the dispute's own trail
 * and to the audit log, in the same transaction as the change.
 *
 * Resolving with money creates a settlement adjustment, so the restaurant's
 * next statement carries it. A refund to the customer is recorded, not paid:
 * there is no payment provider, so a mobile-money payment is flagged as
 * needing a refund for finance to handle.
 */
final class Disputes
{
    /** How long after an order a dispute can be opened. */
    public const WINDOW_DAYS = 30;

    public const RESOLUTIONS = ['refund_customer', 'credit_restaurant', 'no_action'];

    /** @var array<string, list<string>> */
    private const NEXT = [
        'open' => ['investigating', 'resolved', 'rejected'],
        'investigating' => ['resolved', 'rejected'],
        'resolved' => [],
        'rejected' => [],
    ];

    public function __construct(private readonly AuditLogger $audit, private readonly DisputePhotos $photos) {}

    /**
     * @param  list<array{line_id: string, quantity: int}>  $items  the order's lines the problem is about
     */
    public function open(Order $order, string $party, User $opener, string $reason, ?string $description, array $items = []): Dispute
    {
        if (! in_array($order->status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)) {
            throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'order_in_progress'],
                __('A dispute can be opened once the order has been delivered or cancelled.'));
        }

        $placed = $order->placed_at ?? $order->created_at;
        if ($placed !== null && $placed->lt(now()->subDays(self::WINDOW_DAYS))) {
            throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'too_late'],
                __('Disputes can be opened up to :days days after the order.', ['days' => self::WINDOW_DAYS]));
        }

        if (! in_array($reason, DisputeReason::forParty($party), true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reason_code' => [__('Choose a reason from the list.')]]);
        }

        $lines = $this->lines($order, $items);

        try {
            return DB::transaction(function () use ($order, $party, $opener, $reason, $description, $lines): Dispute {
                $dispute = Dispute::create([
                    'order_id' => $order->id,
                    'opened_by_party' => $party,
                    'opened_by' => $opener->id,
                    'reason_code' => $reason,
                    'description' => $description === null ? null : trim($description),
                    'status' => 'open',
                    'currency' => $order->currency ?? 'CDF',
                    'items' => $lines === [] ? null : $lines,
                    'claimed_minor' => $lines === [] ? null : array_sum(array_column($lines, 'value_minor')),
                ]);

                $this->event($dispute, 'opened', null, 'open', $party, $opener, $description);
                $this->audit->record('dispute.opened', $dispute, $opener, null, null, ['order' => $order->reference, 'reason' => $reason, 'party' => $party]);

                app(SupportCases::class)->openForDispute($dispute, $order, $opener);

                return $dispute;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'already_open'],
                    __('There is already an open dispute on this order.'));
            }

            throw $e;
        }
    }

    /**
     * The order's lines a problem is about, checked against the order: each
     * line once, no more than was ordered, and what it cost when ordered (a
     * line's share of its total, options included).
     *
     * @param  list<array{line_id: string, quantity: int}>  $items
     * @return list<array{line_id: string, name: string, quantity: int, value_minor: int}>
     */
    private function lines(Order $order, array $items): array
    {
        if ($items === []) {
            return [];
        }

        $ordered = $order->items()->get()->keyBy(fn ($item): string => (string) $item->getAttribute('public_id'));
        $lines = [];

        foreach ($items as $i => $item) {
            $line = $ordered->get($item['line_id']);
            $quantity = (int) $item['quantity'];

            if ($line === null || isset($lines[$item['line_id']])) {
                throw DomainException::of(ErrorCode::ValidationFailed, ["items.{$i}.line_id" => [__('Choose items from this order.')]]);
            }

            $orderedQuantity = max(1, (int) $line->getAttribute('quantity'));
            if ($quantity < 1 || $quantity > $orderedQuantity) {
                throw DomainException::of(ErrorCode::ValidationFailed, ["items.{$i}.quantity" => [__('Choose between 1 and :max.', ['max' => $orderedQuantity])]]);
            }

            $lines[$item['line_id']] = [
                'line_id' => (string) $item['line_id'],
                'name' => (string) $line->getAttribute('name'),
                'quantity' => $quantity,
                'value_minor' => intdiv((int) $line->getAttribute('line_total_centimes') * $quantity, $orderedQuantity),
            ];
        }

        return array_values($lines);
    }

    /**
     * Settle a dispute by the automatic rules (AutoResolution), without a
     * person: the same records as a resolution by support (a settlement
     * adjustment when the restaurant is charged, a refund flagged for
     * finance), the dispute's trail, the audit log, and its case closed.
     *
     * @param  array<string, mixed>  $decision  what was checked and why
     */
    public function resolveAutomatically(Dispute $dispute, Order $order, string $resolution, int $amount, bool $chargeRestaurant, array $decision): Dispute
    {
        $note = __('Settled automatically');

        $dispute->forceFill([
            'status' => 'resolved',
            'resolution_code' => $resolution,
            'resolution_amount_minor' => $amount,
            'resolved_at' => now(),
            'auto_resolved_at' => now(),
            'auto_decision' => $decision,
        ])->save();

        if ($chargeRestaurant) {
            $restaurantId = (int) Branch::withTrashed()->whereKey($order->branch_id)->value('restaurant_id');
            SettlementAdjustment::create([
                'party_type' => 'restaurant',
                'restaurant_id' => $restaurantId,
                'currency' => $order->currency ?? 'CDF',
                'amount_minor' => -$amount,
                'reason_code' => 'dispute_refund',
                'note' => $note,
                'order_id' => $order->id,
                'dispute_id' => $dispute->getKey(),
                'created_by' => null,
            ]);
        }

        if ($resolution === 'refund_customer') {
            Payment::where('order_id', $order->id)
                ->where('purpose', Payment::FOR_ORDER)
                ->where('status', PaymentStatus::Succeeded)
                ->whereNull('refund_required_at')
                ->orderByDesc('id')
                ->first()
                ?->forceFill(['refund_required_at' => now()])->save();
        }

        $this->event($dispute, 'resolved', 'open', 'resolved', 'system', null, $note);
        $this->audit->record('dispute.auto_resolved', $dispute, null, $note, ['status' => 'open'], [
            'status' => 'resolved',
            'resolution_code' => $resolution,
            'resolution_amount_minor' => $amount,
            'charge_restaurant' => $chargeRestaurant,
            'decision' => $decision,
        ]);

        app(SupportCases::class)->resolveForDispute($dispute, null);

        return $dispute;
    }

    /**
     * The automatic rules did not settle it: kept, with why, for the person
     * who takes the case.
     *
     * @param  array<string, mixed>  $decision
     */
    public function noteAutomaticDecision(Dispute $dispute, array $decision): void
    {
        $dispute->forceFill(['auto_decision' => $decision])->save();
        $this->audit->record('dispute.auto_declined', $dispute, null, null, null, ['decision' => $decision]);
    }

    /**
     * Add a note. An internal one (administrators only) is never shown to
     * the restaurant (review L5).
     */
    public function comment(Dispute $dispute, string $party, User $actor, string $note, bool $internal = false): DisputeEvent
    {
        if (in_array($dispute->getAttribute('status'), ['resolved', 'rejected'], true)) {
            throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'closed'], __('This dispute is closed.'));
        }

        return $this->event($dispute, 'commented', null, null, $party, $actor, $note, $internal && $party === 'admin');
    }

    public function assign(Dispute $dispute, ?User $assignee, User $actor): Dispute
    {
        return DB::transaction(function () use ($dispute, $assignee, $actor): Dispute {
            $before = $dispute->getAttribute('assigned_to');
            $dispute->forceFill(['assigned_to' => $assignee?->id])->save();
            $this->event($dispute, 'assigned', null, null, 'admin', $actor, $assignee?->getAttribute('name'));
            $this->audit->record('dispute.assigned', $dispute, $actor, null, ['assigned_to' => $before], ['assigned_to' => $assignee?->id]);

            return $dispute;
        });
    }

    /**
     * Move a dispute on. Resolving needs a resolution; one with money needs
     * an amount, which cannot exceed what the order cost.
     */
    public function transition(Dispute $dispute, string $to, User $actor, ?string $resolution = null, ?int $amount = null, ?string $note = null): Dispute
    {
        return DB::transaction(function () use ($dispute, $to, $actor, $resolution, $amount, $note): Dispute {
            /** @var Dispute $locked */
            $locked = Dispute::whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();
            $from = (string) $locked->getAttribute('status');

            if (! in_array($to, self::NEXT[$from] ?? [], true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['from' => $from, 'to' => $to]);
            }

            $order = Order::findOrFail($locked->getAttribute('order_id'));

            if ($to === 'resolved') {
                if (! in_array($resolution, self::RESOLUTIONS, true)) {
                    throw DomainException::of(ErrorCode::ValidationFailed, ['resolution_code' => [__('Choose how the dispute was resolved.')]]);
                }

                $needsMoney = $resolution !== 'no_action';
                if ($needsMoney && ($amount === null || $amount <= 0 || $amount > (int) $order->total_centimes)) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'resolution_amount_minor' => [__('Enter an amount above zero and no more than the order total.')],
                    ]);
                }

                $locked->forceFill([
                    'resolution_code' => $resolution,
                    'resolution_amount_minor' => $needsMoney ? $amount : null,
                    'resolved_by' => $actor->id,
                    'resolved_at' => now(),
                ]);

                if ($needsMoney) {
                    $this->settle($locked, $order, (string) $resolution, (int) $amount, $actor, $note);
                }
            }

            if ($to === 'rejected') {
                $locked->forceFill(['resolved_by' => $actor->id, 'resolved_at' => now()]);
            }

            $locked->forceFill(['status' => $to])->save();

            $this->event($locked, $to === 'investigating' ? 'investigating' : $to, $from, $to, 'admin', $actor, $note);
            $this->audit->record('dispute.'.$to, $locked, $actor, $note, ['status' => $from], [
                'status' => $to, 'resolution_code' => $locked->getAttribute('resolution_code'),
                'resolution_amount_minor' => $locked->getAttribute('resolution_amount_minor'),
            ]);

            if (in_array($to, ['resolved', 'rejected'], true)) {
                app(SupportCases::class)->resolveForDispute($locked, $actor);
            }

            $this->tellCustomer($locked, $to);

            return $locked;
        });
    }

    /** The largest photo a report takes, in kilobytes (plan S2). */
    public static function photoMaxKilobytes(): int
    {
        return DisputePhotos::maxKilobytes();
    }

    /**
     * A photo for the customer's own report (plan S2), while it is open.
     * Another person's report, or one that does not exist, is not found.
     */
    public function addPhoto(string $disputeId, User $customer, UploadedFile $photo): DisputePhoto
    {
        $dispute = Dispute::where('public_id', $disputeId)
            ->where('opened_by', $customer->id)
            ->where('opened_by_party', 'customer')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return $this->photos->add($dispute, $customer, $photo);
    }

    /**
     * A report as the customer who sent it sees it (plan S2, S3): the case
     * reference they were given, when support promised to answer (the case's
     * response target, from the support targets by priority) while nobody
     * has yet, and their photos behind short-lived links. No staff notes,
     * no assignee, no amounts.
     *
     * @return array<string, mixed>
     */
    public function forCustomer(Dispute $dispute, ?string $orderReference = null): array
    {
        $case = SupportCases::forDispute((int) $dispute->getKey());
        $waiting = $dispute->getAttribute('status') === 'open' && $case?->getAttribute('first_response_at') === null;

        return [
            'id' => $dispute->getAttribute('public_id'),
            'order_reference' => $orderReference
                ?? $dispute->getRelationValue('order')?->getAttribute('reference')
                ?? Order::whereKey($dispute->getAttribute('order_id'))->value('reference'),
            'reason_code' => $dispute->getAttribute('reason_code'),
            'reason' => DisputeReason::tryFrom((string) $dispute->getAttribute('reason_code'))?->label(),
            'status' => $dispute->getAttribute('status'),
            'resolution_code' => $dispute->getAttribute('resolution_code'),
            // The reference to quote, e.g. SC-7Q2M4KX1 (the support case's).
            'case_reference' => $case?->getAttribute('reference'),
            // "We will reply before 20:30": until support first answers.
            'reply_by' => $waiting ? $case?->getAttribute('respond_by')?->toIso8601String() : null,
            'photos' => $this->photos->forCustomer($dispute),
            'created_at' => $dispute->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /**
     * What staff see beside a report in the console: its support case
     * (reference, answer and resolution targets) and the customer's photos,
     * fetched one by one through the console's own audited route.
     *
     * @return array{case: array<string, mixed>|null, photos: list<array<string, mixed>>}
     */
    public function forStaff(Dispute $dispute): array
    {
        $case = SupportCases::forDispute((int) $dispute->getKey());

        return [
            'case' => $case === null ? null : [
                'id' => $case->getAttribute('public_id'),
                'reference' => $case->getAttribute('reference'),
                'status' => $case->getAttribute('status'),
                'respond_by' => $case->getAttribute('respond_by')?->toIso8601String(),
                'resolve_by' => $case->getAttribute('resolve_by')?->toIso8601String(),
                'first_response_at' => $case->getAttribute('first_response_at')?->toIso8601String(),
                'response_breached' => $case->getAttribute('response_breached_at') !== null,
            ],
            'photos' => $this->photos->forStaff($dispute),
        ];
    }

    /**
     * The customer who reported a problem hears when it moves on (plan S3):
     * Notifications keeps it in their inbox and pushes it, on
     * SupportCaseChanged. A restaurant's dispute tells no customer.
     */
    private function tellCustomer(Dispute $dispute, string $status): void
    {
        $opener = $dispute->getAttribute('opened_by');

        if ($opener === null || $dispute->getAttribute('opened_by_party') !== 'customer') {
            return;
        }

        event(new SupportCaseChanged(
            (int) $opener,
            (string) $dispute->getAttribute('public_id'),
            'dispute',
            // The case reference they were given; the order's for a report
            // from before reports had one.
            (string) (SupportCases::forDispute((int) $dispute->getKey())?->getAttribute('reference')
                ?? Order::whereKey($dispute->getAttribute('order_id'))->value('reference')),
            'status',
            $status,
        ));
    }

    /**
     * The money side of a resolution, as records.
     */
    private function settle(Dispute $dispute, Order $order, string $resolution, int $amount, User $actor, ?string $note): void
    {
        $restaurantId = (int) Branch::withTrashed()->whereKey($order->branch_id)->value('restaurant_id');

        SettlementAdjustment::create([
            'party_type' => 'restaurant',
            'restaurant_id' => $restaurantId,
            'currency' => $order->currency ?? 'CDF',
            // A refund the restaurant is responsible for is taken from what
            // it is owed; a credit is added to it.
            'amount_minor' => $resolution === 'refund_customer' ? -$amount : $amount,
            'reason_code' => $resolution === 'refund_customer' ? 'dispute_refund' : 'dispute_credit',
            'note' => $note,
            'order_id' => $order->id,
            'dispute_id' => $dispute->getKey(),
            'created_by' => $actor->id,
        ]);

        if ($resolution === 'refund_customer') {
            $paid = Payment::where('order_id', $order->id)
                ->where('purpose', Payment::FOR_ORDER)
                ->where('status', PaymentStatus::Succeeded)
                ->whereNull('refund_required_at')
                ->orderByDesc('id')
                ->first();

            $paid?->forceFill(['refund_required_at' => now()])->save();
        }
    }

    private function event(Dispute $dispute, string $action, ?string $from, ?string $to, string $party, ?User $actor, ?string $note, bool $internal = false): DisputeEvent
    {
        return DisputeEvent::create([
            'dispute_id' => $dispute->getKey(),
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'actor_party' => $party,
            'actor_id' => $actor?->id,
            'note' => $note === null || trim($note) === '' ? null : trim($note),
            'internal' => $internal,
            'occurred_at' => now(),
        ]);
    }
}
