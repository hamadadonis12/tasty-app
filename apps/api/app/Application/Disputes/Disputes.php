<?php

declare(strict_types=1);

namespace App\Application\Disputes;

use App\Application\Audit\AuditLogger;
use App\Application\Support\SupportCases;
use App\Domain\Disputes\DisputeReason;
use App\Domain\Disputes\RefundRoute;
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
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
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

    /**
     * Resolutions that give the customer money or its worth back: a refund
     * decided by support, and points given by the automatic rules. Together
     * they can never pass what the order cost (QA D1).
     */
    public const GIVEN_BACK = ['refund_customer', 'credit_customer_points'];

    /** The fewest characters a description of the problem may have (QA D7, D11). */
    public const DESCRIPTION_MIN = 3;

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

        // Every report says what happened, from the customer or the
        // restaurant (QA D7, D11): a bare "Never arrived" gives support
        // nothing to check, and the trail nothing to show later.
        if (mb_strlen(trim((string) $description)) < self::DESCRIPTION_MIN) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['description' => [__('Tell us what happened.')]]);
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

            // The order is locked too: two disputes on one order resolved at
            // the same moment must not both fit under its total (QA D1).
            $order = Order::query()->whereKey($locked->getAttribute('order_id'))->lockForUpdate()->firstOrFail();

            // The restaurant (or the customer) is owed a reason (QA D12).
            if ($to === 'rejected' && trim((string) $note) === '') {
                throw DomainException::of(ErrorCode::ValidationFailed, ['note' => [__('Say why the dispute is rejected.')]]);
            }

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

                // A refund counts what was already given back on this order
                // (QA D1): 5 000 FC on one complaint and 21 000 FC on a
                // second gave 26 000 FC back on a 24 585 FC order.
                /*
                 * A cancelled order has nothing left to give back (security
                 * review): a payment made online goes back whole with the
                 * cancellation, and a cash order was never paid. Support
                 * agreeing a refund on one paid the customer for an order
                 * they never paid for, or paid them twice.
                 */
                if ($resolution === 'refund_customer' && $order->status === OrderStatus::Cancelled) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'resolution_code' => [__('This order was cancelled: anything paid online goes back in full with the cancellation, and a cash order was never paid.')],
                        'refundable_minor' => 0,
                    ]);
                }

                $left = self::refundableLeft($order);
                if ($resolution === 'refund_customer' && (int) $amount > $left) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'resolution_amount_minor' => [$left === 0
                            ? __('Everything this order cost has already been given back.')
                            : __('At most :amount can still be given back on this order.', ['amount' => self::words($left, (string) ($order->currency ?? 'CDF'))])],
                        'refundable_minor' => $left,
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

    /**
     * What the customer has already had back on an order (QA D1): every
     * refund or points settlement of its disputes, or - when the whole
     * payment went back through the provider (a cancellation, a refund from
     * a support chat, or finance refunding a flagged payment, which the
     * providers only do in full) - that payment, whichever is more. The two
     * are not added: a payment flagged by a dispute refund and then given
     * back by hand holds that refund.
     */
    public static function givenBack(Order $order): int
    {
        return self::givenBackOn((int) $order->getKey());
    }

    /** givenBack() for an order known by its id (MoneyGivenBack). */
    public static function givenBackOn(int $orderId): int
    {
        $disputes = (int) Dispute::query()
            ->where('order_id', $orderId)
            ->where('status', 'resolved')
            ->whereIn('resolution_code', self::GIVEN_BACK)
            ->sum('resolution_amount_minor');

        /*
         * A payment counts from the moment it is flagged to go back, not
         * only once the provider has been asked (security review). Between
         * a support refund or a cancellation and the refund being sent - a
         * queue that has not run yet, a provider error being retried, no
         * provider connected - the payment used to count as nothing, so the
         * automatic rules added points on top of a full refund and support
         * could agree a second refund past what the order cost. A flagged
         * payment goes back whole: the providers take no partial refunds.
         * A late success (paid for a payment already given up on) is not
         * money for this order and is left out.
         */
        $payments = (int) Payment::query()
            ->where('order_id', $orderId)
            ->where('purpose', Payment::FOR_ORDER)
            ->where(fn ($q) => $q->whereNotNull('refund_requested_at')->orWhereNotNull('refunded_at')->orWhere('status', PaymentStatus::Refunded->value)
                ->orWhere(fn ($flagged) => $flagged->whereNotNull('refund_required_at')->whereNull('late_succeeded_at')))
            ->sum('amount_centimes');

        return max($disputes, $payments);
    }

    /** What can still be given back on an order: its total less what already was. */
    public static function refundableLeft(Order $order): int
    {
        return max(0, (int) $order->total_centimes - self::givenBack($order));
    }

    /** "5 000 FC" or "12 USD", for a message. */
    private static function words(int $minor, string $currency): string
    {
        return number_format(intdiv($minor, 100), 0, ',', ' ').' '.($currency === 'USD' ? 'USD' : 'FC');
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
     * has yet, their photos behind short-lived links, and - once settled -
     * the money agreed back and how it reaches them (QA D8). No staff
     * notes, no assignee.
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
            // Money agreed back: how much, how it reaches them, by when (QA D8).
            'refund' => self::refundFor($dispute),
            'created_at' => $dispute->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /**
     * The money a resolved report gives back, as the customer is told it
     * (QA D8): "5 000 FC back to your M-Pesa account by Tuesday", "support
     * will call you to send 5 000 FC by Monday" for a cash payer, or the
     * points already added. Null while open, or when nothing is given back.
     *
     * @return array{amount_minor: int, currency: string, route: string, points: ?int, agreed_at: ?string, expected_by: ?string, paid_back_at: ?string}|null
     */
    public static function refundFor(Dispute $dispute): ?array
    {
        $amount = (int) $dispute->getAttribute('resolution_amount_minor');

        if ($dispute->getAttribute('status') !== 'resolved' || $amount <= 0) {
            return null;
        }

        // The customer's lists load the order with a few columns only; how
        // it was paid is needed here.
        $order = $dispute->getRelationValue('order');
        $order = $order instanceof Order && array_key_exists('payment_method', $order->getAttributes())
            ? $order
            : Order::query()->whereKey($dispute->getAttribute('order_id'))->first();
        if ($order === null) {
            return null;
        }

        $route = RefundRoute::for((string) $dispute->getAttribute('resolution_code'), $order->paymentMethod()->isPrepaid());
        if ($route === null) {
            return null;
        }

        $agreed = $dispute->getAttribute('resolved_at');
        $agreed = $agreed instanceof CarbonInterface ? $agreed : null;
        // A provider refund finished: the money is back.
        $paidBack = $route === RefundRoute::MobileMoney
            ? Payment::query()->where('order_id', $order->getKey())->where('purpose', Payment::FOR_ORDER)->whereNotNull('refunded_at')->max('refunded_at')
            : null;
        $decision = (array) ($dispute->getAttribute('auto_decision') ?? []);

        return [
            'amount_minor' => $amount,
            'currency' => (string) ($dispute->getAttribute('currency') ?? $order->currency ?? 'CDF'),
            // points, mobile_money (back to the account they paid with) or
            // support_pays (a cash payer: support calls and sends it).
            'route' => $route->value,
            'points' => $route === RefundRoute::Points && isset($decision['points']) ? (int) $decision['points'] : null,
            'agreed_at' => $agreed?->toIso8601String(),
            'expected_by' => $paidBack === null ? $route->expectedBy($agreed)?->toIso8601String() : null,
            'paid_back_at' => $paidBack === null ? null : Carbon::parse((string) $paidBack)->toIso8601String(),
        ];
    }

    /**
     * What staff see beside a report in the console: its support case
     * (reference, answer and resolution targets) and the customer's photos,
     * fetched one by one through the console's own audited route.
     *
     * And what support needs before deciding (QA D1, D7): every other
     * report on the same order with how it ended, the money already given
     * back on it and how much can still be, whether this is a repeat
     * complaint, and how the customer paid (a cash payer is paid back by
     * support, not through a provider).
     *
     * @return array<string, mixed>
     */
    public function forStaff(Dispute $dispute): array
    {
        $case = SupportCases::forDispute((int) $dispute->getKey());
        $order = Order::query()->whereKey($dispute->getAttribute('order_id'))->first();
        $others = Dispute::query()
            ->where('order_id', $dispute->getAttribute('order_id'))
            ->whereKeyNot($dispute->getKey())
            ->orderBy('id')
            ->get();

        return [
            'other_disputes' => $others->map(fn (Dispute $d): array => [
                'id' => $d->getAttribute('public_id'),
                'opened_by_party' => $d->getAttribute('opened_by_party'),
                'reason_code' => $d->getAttribute('reason_code'),
                'reason' => DisputeReason::tryFrom((string) $d->getAttribute('reason_code'))?->label(),
                'description' => $d->getAttribute('description'),
                'status' => $d->getAttribute('status'),
                'resolution_code' => $d->getAttribute('resolution_code'),
                'resolution_amount_minor' => $d->getAttribute('resolution_amount_minor'),
                'settled_automatically' => $d->getAttribute('auto_resolved_at') !== null,
                'created_at' => $d->getAttribute('created_at')?->toIso8601String(),
                'resolved_at' => $d->getAttribute('resolved_at')?->toIso8601String(),
            ])->values()->all(),
            // The same party complained about this order before (QA D7).
            'repeat_complaint' => $others->contains(fn (Dispute $d): bool => $d->getAttribute('opened_by_party') === $dispute->getAttribute('opened_by_party')
                && (int) $d->getKey() < (int) $dispute->getKey()),
            'given_back_minor' => $order === null ? 0 : self::givenBack($order),
            'refundable_minor' => $order === null ? 0 : self::refundableLeft($order),
            'payment_method' => $order?->paymentMethod()->value,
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
