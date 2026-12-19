<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Growth\LoyaltyProgramme;
use App\Application\Growth\LoyaltyTiers;
use App\Application\Growth\OrderChallenge;
use App\Application\Growth\PlusBenefits;
use App\Application\Money\ExchangeRates;
use App\Domain\Customers\GoodwillReason;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Points earned and spent.
 *
 * The balance is always the sum of the ledger, never a stored number that can
 * drift from it. Reading is slightly more work; being unable to explain a
 * customer's balance is much more.
 */
final class LoyaltyLedger
{
    /** The code a partial give-back is noted with; LoyaltyController words it. */
    public const PARTIAL_RETURN_NOTE = 'item_taken_off';

    public function balanceFor(Customer $customer): int
    {
        return (int) LoyaltyEntry::where('customer_id', $customer->id)->sum('points');
    }

    /**
     * Award points for a delivered order.
     *
     * Only ever called on delivery, never on placement: an order that is
     * cancelled after being paid for should not have earned anything, and
     * awarding at checkout would mean clawing points back from someone who did
     * nothing wrong.
     */
    public function earnForDelivered(Order $order): ?LoyaltyEntry
    {
        if ($order->status->value !== 'delivered') {
            return null;
        }

        // The monthly order challenge's bonus, on its own ledger line, when
        // this order reaches a milestone (off unless the points rules say).
        app(OrderChallenge::class)->awardFor((int) $order->id, (int) $order->customer_id, $order->delivered_at ?? now());
        // The on-time promise: points when it arrived late (off unless the
        // points rules say).
        $this->creditIfLate($order);

        // The rates, the Plus multiplier and the cap are the
        // administrators' (points rules, LoyaltyProgramme).
        $rules = app(LoyaltyProgramme::class)->rules();
        if (! $rules['enabled']) {
            return null;
        }

        /*
         * Earned on the food, not on the delivery fee, the small-order fee or
         * tax (audit G-174): points reward what was bought from the
         * restaurant, less every discount (points and codes alike).
         *
         * Then valued in francs (audit G-122): a dollar order is converted
         * at the administrators' rate first, rather than its cents being
         * counted as centimes. A tier raises the earning (audit G-127).
         */
        $food = max(0, (int) $order->subtotal_centimes - (int) $order->discount_centimes);
        $francs = $this->francValue($food, (string) ($order->currency ?? 'CDF'), $order->delivered_at ?? now());
        $base = intdiv($francs * $rules['points_per_1000_fc'], 1000 * 100);
        $customer = Customer::find($order->customer_id);
        $multiplier = $customer === null ? 100 : app(LoyaltyTiers::class)->tierFor($customer)['earn_multiplier_percent'];
        // A TastyLife Plus member when the order was placed earns more on
        // top of the tier (TastyLife Plus package).
        $plus = app(PlusBenefits::class)->pointsMultiplierFor((int) $order->customer_id, $order->placed_at ?? $order->created_at ?? now());
        $points = intdiv(intdiv($base * $multiplier, 100) * $plus, 100);
        if ($rules['caps']['max_earned_per_order'] > 0) {
            $points = min($points, $rules['caps']['max_earned_per_order']);
        }

        if ($points <= 0) {
            return null;
        }

        try {
            /*
             * Wrapped so the insert has a savepoint of its own.
             *
             * This runs inside the delivery-completion transaction. A raw
             * failed insert would poison that whole transaction, and the
             * recovery read below would fail against an aborted connection -
             * so a duplicate award would take the delivery completion down
             * with it. Rolling back to a savepoint leaves the caller's
             * transaction usable.
             */
            return DB::transaction(fn (): LoyaltyEntry => LoyaltyEntry::create([
                'customer_id' => $order->customer_id,
                'reason' => 'earned',
                'points' => $points,
                'order_id' => $order->id,
                // No sentence stored: the ledger says why from the reason
                // and the order, in the reader's language (audit NF-054).
                'note' => null,
                'occurred_at' => now(),
            ]));
        } catch (QueryException $e) {
            /*
             * The unique index refused a second earning for this order.
             *
             * That is the guarantee working, not a failure: a retried
             * completion asked for something already true.
             */
            if (($e->errorInfo[0] ?? null) === '23505') {
                return LoyaltyEntry::where('order_id', $order->id)->where('reason', 'earned')->first();
            }

            throw $e;
        }
    }

    /**
     * Spend points as part of creating an order.
     *
     * Takes the points the customer chose; nothing here decides to spend on
     * their behalf. Points are never applied automatically - a balance is the
     * customer's to keep or use.
     */
    public function redeem(Customer $customer, int $points, ?Order $order = null, ?string $note = null): LoyaltyEntry
    {
        if (! app(LoyaltyProgramme::class)->rules()['enabled']) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'points' => [__('Points cannot be used right now.')],
            ]);
        }

        if ($points <= 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'points' => [__('Choose how many points to use.')],
            ]);
        }

        return DB::transaction(function () use ($customer, $points, $order, $note): LoyaltyEntry {
            /*
             * The customer row is locked, then the ledger re-summed.
             *
             * The lock is taken on the customer rather than on the ledger
             * because the rows that would need locking are the ones a
             * concurrent redemption has not written yet - and PostgreSQL
             * refuses FOR UPDATE alongside an aggregate in any case. Holding
             * the customer serialises redemptions per customer, which is the
             * actual contended resource, and leaves different customers
             * untouched.
             */
            DB::table('customers')->where('id', $customer->id)->lockForUpdate()->first();

            $balance = $this->balanceFor($customer);

            if ($points > $balance) {
                throw DomainException::of(ErrorCode::InsufficientLoyaltyPoints, [
                    'points' => [trans_choice('You have :count point available.|You have :count points available.', $balance)],
                    'available_points' => $balance,
                ]);
            }

            return LoyaltyEntry::create([
                'customer_id' => $customer->id,
                'reason' => 'redeemed',
                'points' => -$points,
                'order_id' => $order?->id,
                // A code worded when read (a voucher bought with points), never a sentence.
                'note' => $note,
                'occurred_at' => now(),
            ]);
        });
    }

    /**
     * Give back points spent on an order that did not happen.
     */
    public function reverse(Order $order, ?string $note = null): ?LoyaltyEntry
    {
        // Net of anything already given back for this order (an item taken
        // off, review F6), so a later cancellation never returns it twice.
        $spent = (int) LoyaltyEntry::where('order_id', $order->id)
            ->whereIn('reason', ['redeemed', 'reversed'])
            ->sum('points');

        if ($spent >= 0) {
            return null;
        }

        return LoyaltyEntry::create([
            'customer_id' => $order->customer_id,
            'reason' => 'reversed',
            // $spent is negative, so this returns them.
            'points' => abs($spent),
            'order_id' => $order->id,
            'note' => $note,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Give back part of the points spent on an order whose discount shrank
     * (an item was taken off, review F6). Never more than is still spent on
     * the order. Noted with the code PARTIAL_RETURN_NOTE, worded when read,
     * so the customer is not told the order was cancelled (PR #50 review).
     */
    public function returnPart(Order $order, int $points, ?string $note = self::PARTIAL_RETURN_NOTE): ?LoyaltyEntry
    {
        $stillSpent = -(int) LoyaltyEntry::where('order_id', $order->id)
            ->whereIn('reason', ['redeemed', 'reversed'])
            ->sum('points');
        $points = min($points, $stillSpent);

        if ($points <= 0) {
            return null;
        }

        return LoyaltyEntry::create([
            'customer_id' => $order->customer_id,
            'reason' => 'reversed',
            'points' => $points,
            'order_id' => $order->id,
            'note' => $note,
            'occurred_at' => now(),
        ]);
    }

    /** An administrator moving points, with a reason, on the record. */
    public function adjust(Customer $customer, int $points, User $actor, string $note): LoyaltyEntry
    {
        return LoyaltyEntry::create([
            'customer_id' => $customer->id,
            'reason' => 'adjustment',
            'points' => $points,
            'actor_id' => $actor->id,
            'note' => $note,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Points given by support to make up for something that went wrong
     * (tracker G-129).
     *
     * Capped three times: a single gift, everything one customer received
     * this way in the last thirty days, and everything one administrator
     * gave this way in the last 24 hours (NF-167). The customer row, and the
     * administrator's own lock, are held while the totals are read, so two
     * gifts at once cannot both slip under a cap. A gift refused by the
     * administrator's cap says so in the error (details.limit), for the
     * audit trail. Support's words are kept
     * on the entry for staff; the customer sees the reason code as a credit
     * ("Late order credit", plan S5; LoyaltyController), never the internal
     * note.
     *
     * Refused for a deleted account (ACCOUNT_DELETED, NF-166): nobody can
     * spend the points, so they would only inflate the ledger.
     */
    public function goodwill(Customer $customer, int $points, User $actor, string $reason, GoodwillReason $code): LoyaltyEntry
    {
        $login = $customer->getAttribute('user_id') === null ? null : User::query()->find($customer->getAttribute('user_id'));
        if (! $login instanceof User || $login->isDeleted()) {
            throw DomainException::of(ErrorCode::AccountDeleted);
        }

        $perGrant = (int) config('growth.goodwill.max_points_per_grant', 50000);
        $perMonth = (int) config('growth.goodwill.max_points_per_30_days', 100000);

        if ($points < 1 || $points > $perGrant) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'points' => [__('Give between 1 and :max points at a time.', ['max' => $perGrant])],
            ]);
        }

        $perAdmin = (int) config('growth.goodwill.max_points_per_admin_per_day', 300000);

        return DB::transaction(function () use ($customer, $points, $actor, $reason, $code, $perMonth, $perAdmin): LoyaltyEntry {
            DB::table('customers')->where('id', $customer->id)->lockForUpdate()->first();
            // Always after the customer's lock, so two gifts never wait on
            // each other in opposite orders.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['goodwill-admin:'.$actor->id]);

            $byAdmin = (int) LoyaltyEntry::where('actor_id', $actor->id)
                ->where('reason', 'goodwill')
                ->where('occurred_at', '>=', now()->subDay())
                ->sum('points');

            if ($byAdmin + $points > $perAdmin) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'points' => [__('You can give :left more goodwill points in the next 24 hours (at most :max a day for one administrator). Ask another administrator if more is needed.', [
                        'left' => max(0, $perAdmin - $byAdmin),
                        'max' => $perAdmin,
                    ])],
                    'limit' => 'per_administrator',
                    'given_last_24_hours' => $byAdmin,
                ]);
            }

            $given = (int) LoyaltyEntry::where('customer_id', $customer->id)
                ->where('reason', 'goodwill')
                ->where('occurred_at', '>=', now()->subDays(30))
                ->sum('points');

            if ($given + $points > $perMonth) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'points' => [__('This customer can receive :left more goodwill points in the next thirty days (at most :max in thirty days).', [
                        'left' => max(0, $perMonth - $given),
                        'max' => $perMonth,
                    ])],
                ]);
            }

            return LoyaltyEntry::create([
                'customer_id' => $customer->id,
                'reason' => 'goodwill',
                'goodwill_reason' => $code->value,
                'points' => $points,
                'actor_id' => $actor->id,
                'note' => mb_substr($reason, 0, 255),
                'occurred_at' => now(),
            ]);
        });
    }

    /**
     * What points are worth in an order's currency (audit G-122). A point
     * is worth a fixed amount of francs; in dollars it is converted at the
     * administrators' rate.
     */
    public function valueIn(int $points, Currency $currency): int
    {
        $francs = $this->centimesFor($points);

        return $currency === Currency::CDF
            ? $francs
            : app(ExchangeRates::class)->convert(Money::of($francs, Currency::CDF), $currency)->minor;
    }

    /**
     * What spending these points takes off an order, and how many it uses.
     *
     * The discount never goes past $ceilingMinor (the food left after any
     * discount code), and only the points that discount needs are spent:
     * asking for more than the food is worth does not take the rest (audit
     * G-142). Checkout shows this before the order is placed and placement
     * charges exactly the same, so the two can never disagree (tracker
     * CA-14).
     *
     * @return array{points: int, discount_minor: int}
     */
    public function discountFor(int $requestedPoints, int $ceilingMinor, Currency $currency): array
    {
        if ($requestedPoints <= 0 || $ceilingMinor <= 0) {
            return ['points' => 0, 'discount_minor' => 0];
        }

        // The administrators' limits (points rules): at most so many points
        // an order, and at most a share of the food.
        $caps = app(LoyaltyProgramme::class)->rules()['caps'];
        if ($caps['max_points_per_order'] > 0) {
            $requestedPoints = min($requestedPoints, $caps['max_points_per_order']);
        }
        $ceilingMinor = intdiv($ceilingMinor * $caps['max_share_of_food_percent'], 100);
        if ($ceilingMinor <= 0) {
            return ['points' => 0, 'discount_minor' => 0];
        }

        $discount = min($this->valueIn($requestedPoints, $currency), $ceilingMinor);
        $points = $this->pointsWorth($discount, $currency);

        return ['points' => $points, 'discount_minor' => $this->valueIn($points, $currency)];
    }

    /** The whole points a discount of this size, in this currency, uses. */
    public function pointsWorth(int $minor, Currency $currency): int
    {
        if ($currency === Currency::CDF) {
            return $this->pointsFor($minor);
        }

        $points = $this->pointsFor(
            app(ExchangeRates::class)->convert(Money::of(max(0, $minor), $currency), Currency::CDF)->minor,
        );

        // Rounding through the rate must never let the points buy more than
        // the discount they were asked for.
        while ($points > 0 && $this->valueIn($points, $currency) > $minor) {
            $points--;
        }

        return $points;
    }

    private function francValue(int $minor, string $currency, \DateTimeInterface $at): int
    {
        if ($currency === Currency::CDF->value) {
            return $minor;
        }

        $rates = app(ExchangeRates::class);
        $rate = $rates->rateFor(Currency::from($currency), Currency::CDF, CarbonImmutable::instance($at));

        // No rate entered: nothing is earned rather than a made-up amount.
        return $rate === null ? 0 : $rates->convert(Money::of($minor, $currency), Currency::CDF, CarbonImmutable::instance($at))->minor;
    }

    public function centimesFor(int $points): int
    {
        return $points * $this->centimesPerPoint();
    }

    /** What a point is worth when spent, in centimes of francs (points rules). */
    public function centimesPerPoint(): int
    {
        return app(LoyaltyProgramme::class)->rules()['point_value_centimes'];
    }

    /** The whole points a discount of this size uses (rounded down). */
    public function pointsFor(int $centimes): int
    {
        return intdiv(max(0, $centimes), $this->centimesPerPoint());
    }

    /** @return Collection<int, LoyaltyEntry> */
    public function historyFor(Customer $customer, int $limit = 50)
    {
        return LoyaltyEntry::where('customer_id', $customer->id)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /** The note on an on-time promise credit; one per order (unique index). */
    public const LATE_NOTE = 'on_time:late';

    /**
     * The on-time promise for this order as the customer sees it, or null
     * when it does not apply (off, collected at the counter, no arrival time
     * promised yet). `late_after` is the promised arrival plus the rule's
     * minutes; `on_time` is null until delivered.
     *
     * @return array{late_after: string, points: int, on_time: bool|null, credited: bool}|null
     */
    public function onTimePromise(Order $order): ?array
    {
        $rules = app(LoyaltyProgramme::class)->rules();
        $promised = $order->getAttribute('promised_arrival_at');
        if (! $rules['enabled'] || ! $rules['on_time']['enabled'] || ! $promised instanceof \DateTimeInterface
            || ($order->getAttribute('fulfilment') ?? 'delivery') === 'pickup') {
            return null;
        }
        $lateAfter = CarbonImmutable::instance($promised)->addMinutes($rules['on_time']['late_minutes']);
        $delivered = $order->delivered_at;

        return [
            'late_after' => $lateAfter->toIso8601String(),
            'points' => $rules['on_time']['points'],
            'on_time' => $delivered === null ? null : $delivered->lessThanOrEqualTo($lateAfter),
            'credited' => LoyaltyEntry::query()->where('order_id', $order->id)->where('reason', 'goodwill')->where('note', self::LATE_NOTE)->exists(),
        ];
    }

    /** Give the late credit once, when a delivered order came after its promise. */
    public function creditIfLate(Order $order): ?LoyaltyEntry
    {
        $promise = $this->onTimePromise($order);
        if ($promise === null || $promise['on_time'] !== false || $promise['credited']) {
            return null;
        }

        try {
            // A savepoint of its own: this runs inside the delivery
            // completion, which a refused insert must not abort.
            return DB::transaction(fn (): LoyaltyEntry => LoyaltyEntry::create([
                'customer_id' => $order->customer_id,
                'reason' => 'goodwill',
                'points' => $promise['points'],
                'order_id' => $order->id,
                'note' => self::LATE_NOTE,
                // Shown to the customer as "Late order credit".
                'goodwill_reason' => GoodwillReason::LateOrder->value,
                'occurred_at' => now(),
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                return null;
            }

            throw $e;
        }
    }
}
