<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Audit\AuditLogger;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\City;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\SettlementAdjustment;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Periodic settlement statements (audit G-110).
 *
 * For a period, every restaurant gets a statement per currency: the food
 * subtotal of its delivered orders (gross), TastyLife's commission, any
 * adjustments recorded since the last statement, cash it already took at
 * the counter, and the net payable (negative: owed by the restaurant).
 * Every driver gets one for their earnings and adjustments, less the cash
 * they still hold from customers. No money moves: an
 * administrator pays outside the system and marks the statement paid.
 *
 * Safe to run again. An order or delivery can sit on one statement only (a
 * unique index, not just a check), and anything delivered late for an earlier
 * period is picked up by the next statement rather than lost.
 */
final class SettlementGenerator
{
    /** The reason code of a debt taken from a negative statement to the next. */
    public const CARRIED_FORWARD = 'carried_forward';

    public function __construct(
        private readonly Commission $commission,
        private readonly AuditLogger $audit,
        private readonly DriverCashLedger $cash,
        private readonly PayoutDestinations $destinations,
    ) {}

    /**
     * The last complete week (Monday to Monday) in a city's own time.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function lastWeek(City $city, ?CarbonImmutable $now = null): array
    {
        $tz = (string) $city->getAttribute('timezone');
        $end = ($now ?? CarbonImmutable::now())->setTimezone($tz)->startOfWeek(CarbonImmutable::MONDAY);

        return [$end->subWeek()->utc(), $end->utc()];
    }

    /**
     * @return array{restaurants: int, drivers: int}
     */
    public function generate(City $city, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($end->lte($start)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['period_end' => [__('The end must be after the start.')]]);
        }

        if ($end->isFuture()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['period_end' => [__('A period can only be settled once it has ended.')]]);
        }

        return [
            'restaurants' => $this->restaurants($city, $start, $end),
            'drivers' => $this->drivers($city, $start, $end),
        ];
    }

    private function restaurants(City $city, CarbonImmutable $start, CarbonImmutable $end): int
    {
        // Restaurant-funded vouchers become adjustments first (close-out).
        app(VoucherFunding::class)->chargeDue($city, $end);

        $orders = Order::query()
            ->join('branches', 'branches.id', '=', 'orders.branch_id')
            ->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
            ->where('restaurants.city_id', $city->getKey())
            ->where('orders.status', OrderStatus::Delivered->value)
            ->where('orders.delivered_at', '<', $end)
            ->whereNotExists(fn ($q) => $q->from('settlement_lines')->whereColumn('settlement_lines.order_id', 'orders.id')->where('settlement_lines.kind', 'order'))
            ->select('orders.*', 'branches.restaurant_id as settle_restaurant_id')
            // Cash held at the counter reads them (Order::cashToCollect).
            ->with('payments')
            ->orderBy('orders.delivered_at')
            ->get();

        $adjustments = SettlementAdjustment::where('party_type', 'restaurant')
            ->whereNull('settlement_statement_id')
            ->where('created_at', '<', $end)
            ->whereHas('restaurant', fn ($q) => $q->where('city_id', $city->getKey()))
            ->get();

        $groups = [];
        foreach ($orders as $order) {
            $groups[$order->getAttribute('settle_restaurant_id').'|'.($order->currency ?? 'CDF')]['orders'][] = $order;
        }
        foreach ($adjustments as $adjustment) {
            $groups[$adjustment->getAttribute('restaurant_id').'|'.$adjustment->getAttribute('currency')]['adjustments'][] = $adjustment;
        }
        $groups = array_filter($groups, fn (array $group): bool => self::hasNewActivity($group, 'orders'));

        $made = 0;
        foreach ($groups as $key => $group) {
            [$restaurantId, $currency] = explode('|', (string) $key);
            $made += $this->write('restaurant', (int) $restaurantId, $city, $currency, $start, $end, function (SettlementStatement $statement) use ($group, $restaurantId): array {
                $totals = ['gross' => 0, 'commission' => 0, 'lines' => 0, 'cash_held' => 0, 'offers' => 0];

                foreach ($group['orders'] ?? [] as $order) {
                    $gross = (int) $order->subtotal_centimes;
                    // The restaurant's own offer (restaurant portal, "Offers")
                    // is paid by the restaurant: it comes off what it is owed.
                    // Commission is on the full food price, as before.
                    $offer = (int) $order->getAttribute('offer_discount_centimes');
                    $commission = $this->commission->forOrder($order, (int) $restaurantId);
                    // A cash pickup: the customer paid the restaurant at the
                    // counter, so the restaurant already has the money and
                    // owes TastyLife the commission (review F1).
                    $held = $order->cashHeldByRestaurant();

                    SettlementLine::create([
                        'settlement_statement_id' => $statement->getKey(),
                        'order_id' => $order->id,
                        'kind' => 'order',
                        'reference' => (string) $order->reference,
                        'occurred_at' => $order->delivered_at,
                        'gross_minor' => $gross,
                        'commission_minor' => $commission,
                        'cash_held_minor' => $held,
                        'offer_minor' => $offer,
                        'net_minor' => $gross - $commission - $held - $offer,
                        'created_at' => now(),
                    ]);

                    $totals['gross'] += $gross;
                    $totals['commission'] += $commission;
                    $totals['cash_held'] += $held;
                    $totals['offers'] += $offer;
                    $totals['lines']++;
                }

                return $totals + ['adjustments' => $this->applyAdjustments($statement, $group['adjustments'] ?? [])];
            });
        }

        return $made;
    }

    private function drivers(City $city, CarbonImmutable $start, CarbonImmutable $end): int
    {
        $earnings = DriverEarning::query()
            ->join('drivers', 'drivers.id', '=', 'driver_earnings.driver_id')
            ->where('drivers.city_id', $city->getKey())
            ->where('driver_earnings.earned_at', '<', $end)
            // A line per earning: the trip ("delivery") and a tip ("tip",
            // tracker #54), each settled once.
            ->whereNotExists(fn ($q) => $q->from('settlement_lines')->whereColumn('settlement_lines.delivery_id', 'driver_earnings.delivery_id')->whereColumn('settlement_lines.kind', 'driver_earnings.kind'))
            // A tip the driver collected in cash at the door is already in
            // their hand: never paid by a statement, so never read by one
            // (it would otherwise be fetched again by every run, for ever).
            ->where(fn ($q) => $q->where('driver_earnings.kind', '<>', DriverEarning::TIP)
                ->orWhereRaw("coalesce((driver_earnings.breakdown->>'collected_in_cash')::boolean, false) = false"))
            ->select('driver_earnings.*')
            ->with('delivery.order:id,reference')
            ->orderBy('driver_earnings.earned_at')
            ->get();

        $adjustments = SettlementAdjustment::where('party_type', 'driver')
            ->whereNull('settlement_statement_id')
            ->where('created_at', '<', $end)
            ->whereHas('driver', fn ($q) => $q->where('city_id', $city->getKey()))
            ->get();

        $groups = [];
        foreach ($earnings as $earning) {
            $groups[$earning->getAttribute('driver_id').'|'.($earning->getAttribute('currency') ?? 'CDF')]['earnings'][] = $earning;
        }
        foreach ($adjustments as $adjustment) {
            $groups[$adjustment->getAttribute('driver_id').'|'.$adjustment->getAttribute('currency')]['adjustments'][] = $adjustment;
        }
        $groups = array_filter($groups, fn (array $group): bool => self::hasNewActivity($group, 'earnings'));

        $made = 0;
        foreach ($groups as $key => $group) {
            [$driverId, $currency] = explode('|', (string) $key);
            $made += $this->write('driver', (int) $driverId, $city, $currency, $start, $end, function (SettlementStatement $statement) use ($group, $driverId, $currency): array {
                $totals = ['gross' => 0, 'commission' => 0, 'lines' => 0, 'cash_held' => 0];

                foreach ($group['earnings'] ?? [] as $earning) {
                    $amount = (int) $earning->getAttribute('amount_centimes');
                    $delivery = $earning->getRelationValue('delivery');

                    SettlementLine::create([
                        'settlement_statement_id' => $statement->getKey(),
                        'delivery_id' => $earning->getAttribute('delivery_id'),
                        'kind' => $earning->getAttribute('kind') === DriverEarning::TIP ? 'tip' : 'delivery',
                        'reference' => (string) ($delivery?->getRelationValue('order')?->getAttribute('reference') ?? '—'),
                        'occurred_at' => $earning->getAttribute('earned_at'),
                        'gross_minor' => $amount,
                        'net_minor' => $amount,
                        'created_at' => now(),
                    ]);

                    $totals['gross'] += $amount;
                    $totals['lines']++;
                }

                $adjustments = $this->applyAdjustments($statement, $group['adjustments'] ?? []);

                /*
                 * Cash the driver took at the door and still holds is taken
                 * off what they are paid, up to the payout (review F4). What
                 * is left over stays on their cash balance until handed in.
                 */
                $deductions = $this->cash->deductFrom((int) $driverId, $currency, $totals['gross'] + $adjustments, (int) $statement->getKey());
                foreach ($deductions as $deduction) {
                    SettlementLine::create([
                        'settlement_statement_id' => $statement->getKey(),
                        'kind' => 'cash',
                        // Says which cash, and at what rate when converted.
                        'reference' => $deduction['rate'] === null ? 'cash_held' : mb_substr("cash_held {$deduction['rate']}", 0, 40),
                        'occurred_at' => now(),
                        'cash_held_minor' => $deduction['statement_minor'],
                        'net_minor' => -$deduction['statement_minor'],
                        'created_at' => now(),
                    ]);
                    $totals['cash_held'] += $deduction['statement_minor'];
                    $totals['lines']++;
                }

                return $totals + ['adjustments' => $adjustments];
            });
        }

        return $made;
    }

    /**
     * @param  callable(SettlementStatement): array{gross: int, commission: int, lines: int, adjustments: int, cash_held: int, offers?: int}  $fill
     */
    private function write(string $party, int $partyId, City $city, string $currency, CarbonImmutable $start, CarbonImmutable $end, callable $fill): int
    {
        try {
            return DB::transaction(function () use ($party, $partyId, $city, $currency, $start, $end, $fill): int {
                $statement = SettlementStatement::create([
                    'number' => $this->number($party, $start),
                    'party_type' => $party,
                    'restaurant_id' => $party === 'restaurant' ? $partyId : null,
                    'driver_id' => $party === 'driver' ? $partyId : null,
                    'city_id' => $city->getKey(),
                    'currency' => $currency,
                    'period_start' => $start,
                    'period_end' => $end,
                    'status' => 'issued',
                    // Where a driver's pay goes, masked, as it stands today
                    // (tracker G-121); written again when it is paid.
                    'payout_destination' => $party === 'driver' ? $this->destinations->forDriver($partyId) : null,
                ]);

                $t = $fill($statement);

                $statement->forceFill([
                    'line_count' => $t['lines'],
                    'gross_minor' => $t['gross'],
                    'commission_minor' => $t['commission'],
                    'adjustments_minor' => $t['adjustments'],
                    'cash_held_minor' => $t['cash_held'],
                    'offers_minor' => $t['offers'] ?? 0,
                    // Negative when the party holds more than it is owed:
                    // it then owes TastyLife the difference (review F1, F4).
                    'net_minor' => $t['gross'] - $t['commission'] + $t['adjustments'] - $t['cash_held'] - ($t['offers'] ?? 0),
                ])->save();

                $this->carryForward($statement);

                return 1;
            });
        } catch (QueryException $e) {
            // Another run made this statement, or settled these lines,
            // first. Nothing is written twice.
            if (($e->errorInfo[0] ?? null) === '23505') {
                return 0;
            }

            throw $e;
        }
    }

    /**
     * A party with nothing new this period - no order or earning, and no
     * adjustment except a debt carried from an earlier statement - gets no
     * statement. Otherwise a restaurant or driver who stopped working would
     * get a new statement every week holding only the old debt, carried
     * again each time, with nobody prompted to collect it. The debt waits,
     * unattached, for their next activity, and is counted in the admin's
     * receivable total meanwhile (FinanceController::statements).
     *
     * @param  array{orders?: list<mixed>, earnings?: list<mixed>, adjustments?: list<SettlementAdjustment>}  $group
     */
    private static function hasNewActivity(array $group, string $items): bool
    {
        if (($group[$items] ?? []) !== []) {
            return true;
        }

        foreach ($group['adjustments'] ?? [] as $adjustment) {
            if ($adjustment->getAttribute('reason_code') !== self::CARRIED_FORWARD) {
                return true;
            }
        }

        return false;
    }

    /**
     * A statement that comes out negative - a restaurant whose cash pickups
     * left it owing TastyLife its commission, a driver whose penalties
     * exceed the period's earnings - is not left for someone to collect by
     * hand while the next week is paid in full (PR #50 review 4). The amount
     * becomes an adjustment taken off that party's next statement, and this
     * one is marked carried forward. Both statements show it.
     */
    private function carryForward(SettlementStatement $statement): void
    {
        $net = (int) $statement->getAttribute('net_minor');

        if ($net >= 0) {
            return;
        }

        SettlementAdjustment::create([
            'party_type' => $statement->getAttribute('party_type'),
            'restaurant_id' => $statement->getAttribute('restaurant_id'),
            'driver_id' => $statement->getAttribute('driver_id'),
            'currency' => $statement->getAttribute('currency'),
            'amount_minor' => $net,
            'reason_code' => self::CARRIED_FORWARD,
            // The statement it comes from; shown on the next one's line.
            'note' => (string) $statement->getAttribute('number'),
        ]);

        $statement->forceFill(['status' => 'carried_forward'])->save();
    }

    /**
     * @param  list<SettlementAdjustment>|array<int, SettlementAdjustment>  $adjustments
     */
    private function applyAdjustments(SettlementStatement $statement, array $adjustments): int
    {
        $sum = 0;

        foreach ($adjustments as $adjustment) {
            $amount = (int) $adjustment->getAttribute('amount_minor');

            $claimed = SettlementAdjustment::whereKey($adjustment->getKey())
                ->whereNull('settlement_statement_id')
                ->update(['settlement_statement_id' => $statement->getKey(), 'updated_at' => now()]);

            if ($claimed === 0) {
                continue;
            }

            SettlementLine::create([
                'settlement_statement_id' => $statement->getKey(),
                'settlement_adjustment_id' => $adjustment->getKey(),
                'order_id' => $adjustment->getAttribute('order_id'),
                'kind' => 'adjustment',
                // A balance carried from an earlier statement names it.
                'reference' => $adjustment->getAttribute('reason_code') === 'carried_forward'
                    ? mb_substr('carried_forward '.$adjustment->getAttribute('note'), 0, 40)
                    : (string) $adjustment->getAttribute('reason_code'),
                'occurred_at' => $adjustment->getAttribute('created_at'),
                'adjustment_minor' => $amount,
                'net_minor' => $amount,
                'created_at' => now(),
            ]);

            $sum += $amount;
        }

        return $sum;
    }

    /**
     * Record that a statement was paid, outside the system.
     */
    public function markPaid(SettlementStatement $statement, User $actor, ?string $reference, ?string $note): SettlementStatement
    {
        return DB::transaction(function () use ($statement, $actor, $reference, $note): SettlementStatement {
            $locked = SettlementStatement::whereKey($statement->getKey())->lockForUpdate()->firstOrFail();

            // Paid already, or carried forward to the next statement: nothing
            // is paid on it (PR #50 review 4).
            if ($locked->getAttribute('status') !== 'issued') {
                throw DomainException::of(ErrorCode::StatementAlreadyPaid);
            }

            $destination = $locked->getAttribute('party_type') === 'driver'
                ? $this->destinations->forDriver((int) $locked->getAttribute('driver_id'))
                : $locked->getAttribute('payout_destination');

            $locked->forceFill([
                'status' => 'paid',
                'paid_at' => now(),
                'paid_by' => $actor->id,
                'payment_reference' => $reference,
                'payment_note' => $note,
                // The account it was actually paid to (tracker G-121).
                'payout_destination' => $destination,
            ])->save();

            $this->audit->record('settlement.marked_paid', $locked, $actor, $note, ['status' => 'issued'], [
                'status' => 'paid', 'payment_reference' => $reference, 'payout_destination' => $destination,
                'net_minor' => $locked->getAttribute('net_minor'), 'currency' => $locked->getAttribute('currency'),
            ]);

            return $locked;
        });
    }

    private function number(string $party, CarbonImmutable $start): string
    {
        return strtoupper(($party === 'restaurant' ? 'SR' : 'SD').'-'.$start->format('Ymd').'-'.bin2hex(random_bytes(3)));
    }

    /**
     * @return Collection<int, City>
     */
    public static function activeCities(): Collection
    {
        return City::where('active', true)->orderBy('id')->get();
    }
}
