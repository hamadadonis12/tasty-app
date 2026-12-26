<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Cities\CashLimits;
use App\Application\Drivers\DriverAgreements;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Orders\OrderArrival;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\DriverShift;
use App\Models\DriverShiftRequest;
use App\Models\FleetCashEntry;
use App\Models\FleetDriverNote;
use App\Models\FleetPartner;
use App\Models\FleetShiftTarget;
use App\Models\Order;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The figures the redesigned logistics portal shows beside what FleetBoard,
 * FleetDriverReport and FleetMoney already give (portal redesign, Dec 2026):
 * the side bar's counts and "on shift now", the live board's cards with their
 * hour-by-hour lines, a driver's week, the weekly statements in detail, and
 * the search in the top bar. Read-only; only the company's own drivers.
 */
final class FleetPortalFigures
{
    public function __construct(
        private readonly DriverCash $cash,
        private readonly CashLimits $limits,
    ) {}

    /**
     * What the side bar shows on every page.
     *
     * @return array<string, mixed>
     */
    public function sidebar(FleetPartner $fleet): array
    {
        $tz = $this->timezone($fleet);
        $now = CarbonImmutable::now($tz);
        $drivers = Driver::query()->where('fleet_partner_id', $fleet->id)->with('user:id,name')->get();
        $ids = $drivers->pluck('id')->all();

        $onShift = $ids === [] ? collect() : DriverShift::query()->whereIn('driver_id', $ids)->where('status', 'booked')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->get(['driver_id']);
        $onlineOnShift = $drivers->filter(fn (Driver $d): bool => $d->isOnline() && $onShift->contains('driver_id', $d->id))->count();

        // The next hour today where fewer drivers are booked than asked for.
        $targets = FleetShiftTarget::query()->where('fleet_partner_id', $fleet->id)->where('weekday', $now->isoWeekday())
            ->where('hour', '>=', $now->hour)->orderBy('hour')->get();
        $askMore = null;
        foreach ($targets as $t) {
            $from = $now->startOfDay()->addHours((int) $t->hour);
            $booked = $ids === [] ? 0 : DriverShift::query()->whereIn('driver_id', $ids)->where('status', 'booked')
                ->where('starts_at', '<', $from->addHour()->utc())->where('ends_at', '>', $from->utc())->distinct()->count('driver_id');
            if ((int) $t->drivers_needed > $booked) {
                $askMore = ['drivers' => (int) $t->drivers_needed - $booked, 'by' => $from->toIso8601String()];
                break;
            }
        }

        // The live board's "Needs you", counted the same way.
        $alerts = count(app(FleetBoard::class)->snapshot((int) $fleet->id, $tz)['alerts']);
        $cashToHandIn = 0;
        foreach ($drivers as $driver) {
            if ($this->cash->heldBy((int) $driver->id) !== []) {
                $cashToHandIn++;
            }
        }

        $attention = 0;
        foreach (app(FleetDriverReport::class)->list((int) $fleet->id)['drivers'] as $row) {
            if ($row['status'] === 'not_approved' || in_array($row['papers'], ['expired', 'expiring', 'missing'], true)) {
                $attention++;
            }
        }

        return [
            'badges' => [
                'live' => $alerts,
                'drivers' => $attention,
                'money' => $cashToHandIn,
                'shifts' => DriverShiftRequest::query()->where('fleet_partner_id', $fleet->id)->where('status', DriverShiftRequest::PENDING)->count(),
            ],
            'on_shift' => [
                'now' => $onlineOnShift,
                'planned' => $onShift->pluck('driver_id')->unique()->count(),
                'ask_more' => $askMore,
            ],
        ];
    }

    /**
     * Extra figures for the live board's cards.
     *
     * @param  array<string, mixed>  $snapshot  FleetBoard::snapshot()
     * @return array<string, mixed>
     */
    public function live(FleetPartner $fleet, array $snapshot): array
    {
        $tz = $this->timezone($fleet);
        $now = CarbonImmutable::now($tz);
        $drivers = Driver::query()->where('fleet_partner_id', $fleet->id)->get(['id', 'city_id']);
        $ids = $drivers->pluck('id')->all();

        $planned = $ids === [] ? 0 : DriverShift::query()->whereIn('driver_id', $ids)->where('status', 'booked')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->distinct()->count('driver_id');

        $currency = $this->limits->forCity((int) ($fleet->getAttribute('city_id') ?? 0))['currency'];
        $cashTotal = 0;
        $over = 0;
        $holding = 0;
        foreach ($drivers as $driver) {
            $held = $this->cash->heldBy((int) $driver->id);
            if ($held === []) {
                continue;
            }
            $holding++;
            $assessed = $this->limits->assess((int) $driver->getAttribute('city_id'), $held);
            $cashTotal += $assessed['held_minor'];
            if ($assessed['level'] === CashLimits::OVER) {
                $over++;
            }
        }

        $today = $this->deliveredBetween($ids, $now->startOfDay(), $now);
        $lastWeek = $this->deliveredBetween($ids, $now->subDays(7)->startOfDay(), $now->subDays(7));

        $hourly = array_fill(0, $now->hour + 1, 0);
        $onTimeHourly = array_fill(0, $now->hour + 1, null);
        $byHour = $today->groupBy(fn (Delivery $d): int => (int) CarbonImmutable::instance($d->delivered_at)->setTimezone($tz)->hour);
        $running = 0;
        $runningOnTime = 0;
        for ($h = 0; $h <= $now->hour; $h++) {
            $group = $byHour->get($h, collect());
            $hourly[$h] = $group->count();
            $running += $group->count();
            $runningOnTime += $group->filter(fn (Delivery $d): bool => ! $this->late($d))->count();
            $onTimeHourly[$h] = $running === 0 ? null : (int) round($runningOnTime * 100 / $running);
        }

        return [
            'planned_now' => $planned,
            'short_now' => max(0, $planned - (int) ($snapshot['counts']['online'] ?? 0)),
            'delivered_last_week' => $lastWeek->count(),
            'cash' => ['held_minor' => $cashTotal, 'currency' => $currency, 'drivers' => $holding, 'over_limit' => $over],
            'hourly_delivered' => $hourly,
            'hourly_on_time' => $onTimeHourly,
        ];
    }

    /**
     * A driver's page beyond FleetDriverReport::profile(): their week, the
     * deliveries of a day, cash and shift, terms, and the company's notes.
     *
     * @return array<string, mixed>
     */
    public function driver(FleetPartner $fleet, Driver $driver): array
    {
        $tz = $this->timezone($fleet);
        $now = CarbonImmutable::now($tz);
        $weekStart = $now->startOfWeek(CarbonImmutable::MONDAY)->startOfDay();

        $thisWeek = $this->deliveredBetween([(int) $driver->id], $weekStart, $now);
        $lastWeek = $this->deliveredBetween([(int) $driver->id], $weekStart->subDays(7), $now->subDays(7));
        $earned = DriverEarning::query()->where('driver_id', $driver->id)->where('earned_at', '>=', $weekStart->utc())
            ->get(['amount_centimes', 'currency']);

        $recent = Delivery::query()->where('driver_id', $driver->id)
            ->where('created_at', '>=', $now->subDays(30)->utc())
            ->with('order.branch.restaurant')->orderByDesc('id')->limit(100)->get();

        $shiftNow = DriverShift::query()->where('driver_id', $driver->id)->where('status', 'booked')
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())->first();
        $nextShift = DriverShift::query()->where('driver_id', $driver->id)->where('status', 'booked')
            ->where('starts_at', '>', now())->orderBy('starts_at')->first();
        $lastHandIn = FleetCashEntry::query()->where('fleet_partner_id', $fleet->id)->where('driver_id', $driver->id)
            ->where('kind', 'received')->orderByDesc('occurred_at')->first();
        $agreement = app(DriverAgreements::class)->lastAccepted($driver);

        return [
            'week' => [
                'deliveries' => $thisWeek->count(),
                'deliveries_last_week' => $lastWeek->count(),
                'on_time_percent' => $thisWeek->isEmpty() ? null : (int) round($thisWeek->filter(fn (Delivery $d): bool => ! $this->late($d))->count() * 100 / $thisWeek->count()),
                'on_time_last_week' => $lastWeek->isEmpty() ? null : (int) round($lastWeek->filter(fn (Delivery $d): bool => ! $this->late($d))->count() * 100 / $lastWeek->count()),
                'earned_minor' => (int) $earned->sum('amount_centimes'),
                'currency' => (string) ($earned->first()?->getAttribute('currency') ?? $this->limits->forCity((int) $driver->getAttribute('city_id'))['currency']),
                'daily' => collect(range(0, 6))->map(fn (int $d): int => $thisWeek->filter(fn (Delivery $x): bool => CarbonImmutable::instance($x->delivered_at)->setTimezone($tz)->isSameDay($weekStart->addDays($d)))->count())->all(),
            ],
            'deliveries' => $recent->map(function (Delivery $d) use ($tz): array {
                $order = $d->order;

                return [
                    'delivery_id' => $d->public_id,
                    'order_reference' => $order?->reference,
                    'restaurant' => $order?->getRelationValue('branch')?->restaurant?->name,
                    'area' => $order?->dropoffArea(),
                    'stage' => $d->stage->value,
                    'picked_up_at' => $d->getAttribute('picked_up_at')?->toIso8601String(),
                    'delivered_at' => $d->delivered_at?->toIso8601String(),
                    'minutes' => $d->delivered_at !== null && $d->getAttribute('picked_up_at') !== null
                        ? (int) round($d->getAttribute('picked_up_at')->diffInMinutes($d->delivered_at)) : null,
                    'late' => $d->delivered_at !== null && $this->late($d),
                    'local_date' => CarbonImmutable::instance($d->created_at)->setTimezone($tz)->toDateString(),
                ];
            })->values()->all(),
            'shift_now' => $shiftNow === null ? null : [
                'starts_at' => $shiftNow->starts_at->toIso8601String(),
                'ends_at' => $shiftNow->ends_at->toIso8601String(),
                'checked_in_at' => $shiftNow->checked_in_at?->toIso8601String(),
            ],
            'next_shift' => $nextShift === null ? null : ['starts_at' => $nextShift->starts_at->toIso8601String(), 'ends_at' => $nextShift->ends_at->toIso8601String()],
            'last_hand_in' => $lastHandIn === null ? null : [
                'amount_minor' => (int) $lastHandIn->amount_minor,
                'currency' => (string) $lastHandIn->currency,
                'at' => $lastHandIn->occurred_at?->toIso8601String(),
            ],
            'terms' => $agreement === null ? null : [
                'version' => (string) $agreement->agreement?->getAttribute('version'),
                'accepted_at' => $agreement->getAttribute('accepted_at')?->toIso8601String(),
            ],
            'notes' => $this->notes($fleet, $driver),
        ];
    }

    /** @return list<array{id: string, body: string, by: ?string, at: ?string}> */
    public function notes(FleetPartner $fleet, Driver $driver): array
    {
        $notes = FleetDriverNote::query()->where('fleet_partner_id', $fleet->id)->where('driver_id', $driver->id)
            ->orderByDesc('id')->limit(50)->get();
        $names = User::query()->whereIn('id', $notes->pluck('written_by')->filter()->all())->pluck('name', 'id');

        return $notes->map(fn (FleetDriverNote $n): array => [
            'id' => (string) $n->public_id,
            'body' => (string) $n->getAttribute('body'),
            'by' => $names->get($n->getAttribute('written_by')),
            'at' => $n->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * The company's weekly statements in detail: deliveries, fees, refunds
     * charged (negative adjustments), what it got, and when it is paid.
     *
     * @return list<array<string, mixed>>
     */
    public function statements(FleetPartner $fleet): array
    {
        $ids = Driver::query()->where('fleet_partner_id', $fleet->id)->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $statements = SettlementStatement::query()->where('party_type', 'driver')->whereIn('driver_id', $ids)
            ->where('period_start', '>=', now()->subWeeks(12))->get();

        return $statements->groupBy(fn (SettlementStatement $s): string => $s->getAttribute('period_start')->toDateString().'|'.$s->getAttribute('currency'))
            ->map(function (Collection $group): array {
                /** @var SettlementStatement $first */
                $first = $group->first();
                $lines = SettlementLine::query()->whereIn('settlement_statement_id', $group->pluck('id')->all());
                $paid = $group->filter(fn (SettlementStatement $s): bool => $s->getAttribute('status') === 'paid');

                return [
                    'week' => $first->getAttribute('period_start')->toDateString(),
                    'period_start' => $first->getAttribute('period_start')->toIso8601String(),
                    'period_end' => $first->getAttribute('period_end')->toIso8601String(),
                    'currency' => (string) $first->getAttribute('currency'),
                    'drivers' => $group->count(),
                    'deliveries' => (clone $lines)->where('kind', 'delivery')->count(),
                    'fees_minor' => (int) $group->sum('gross_minor'),
                    'refunds_minor' => (int) $group->sum(fn (SettlementStatement $s): int => min(0, (int) $s->getAttribute('adjustments_minor'))),
                    'net_minor' => (int) $group->sum('net_minor'),
                    'status' => $paid->count() === $group->count() ? 'paid' : ($paid->isEmpty() ? 'issued' : 'part_paid'),
                    'paid_at' => $paid->count() === $group->count() ? $paid->max('paid_at')?->toIso8601String() : null,
                ];
            })->sortByDesc('week')->values()->all();
    }

    /**
     * One week's statement for the company's own page: the totals, the lines
     * day by day (delivery fees per day, each refund or bonus on its own),
     * and the drivers with what each brought in.
     *
     * @return array<string, mixed>|null
     */
    public function week(FleetPartner $fleet, string $week): ?array
    {
        $statements = collect($this->weekStatements($fleet, $week));
        if ($statements->isEmpty()) {
            return null;
        }
        $tz = $this->timezone($fleet);
        /** @var SettlementStatement $first */
        $first = $statements->first();
        $lines = SettlementLine::query()->whereIn('settlement_statement_id', $statements->pluck('id')->all())
            ->whereIn('kind', ['delivery', 'adjustment'])->orderBy('occurred_at')->get();
        $orders = Order::query()->whereIn('id', $lines->pluck('order_id')->filter()->unique()->all())->pluck('reference', 'id');

        $days = $lines->where('kind', 'delivery')
            ->groupBy(fn (SettlementLine $l): string => CarbonImmutable::instance($l->getAttribute('occurred_at'))->setTimezone($tz)->toDateString())
            ->map(fn (Collection $group, string $day): array => [
                'kind' => 'fees',
                'day' => $day,
                'count' => $group->count(),
                'amount_minor' => (int) $group->sum('net_minor'),
                'reason' => null,
                'order_reference' => null,
            ])->values();
        $adjustments = $lines->where('kind', 'adjustment')->map(fn (SettlementLine $l): array => [
            'kind' => (int) $l->getAttribute('adjustment_minor') < 0 ? 'refund' : 'bonus',
            'day' => CarbonImmutable::instance($l->getAttribute('occurred_at'))->setTimezone($tz)->toDateString(),
            'count' => 1,
            'amount_minor' => (int) $l->getAttribute('adjustment_minor'),
            'reason' => (string) $l->getAttribute('reference'),
            'order_reference' => $orders->get($l->getAttribute('order_id')),
        ])->values();

        $byDriver = $statements->map(fn (SettlementStatement $s): array => [
            'driver_id' => $s->driver?->public_id,
            'name' => $s->driver?->user?->name,
            'deliveries' => $lines->where('settlement_statement_id', $s->id)->where('kind', 'delivery')->count(),
            'net_minor' => (int) $s->getAttribute('net_minor'),
        ])->sortByDesc('net_minor')->values()->all();
        $paid = $statements->filter(fn (SettlementStatement $s): bool => $s->getAttribute('status') === 'paid');
        $refunds = $adjustments->where('kind', 'refund');

        return [
            'week' => $week,
            'period_start' => $first->getAttribute('period_start')->toIso8601String(),
            'period_end' => $first->getAttribute('period_end')->toIso8601String(),
            'currency' => (string) $first->getAttribute('currency'),
            'status' => $paid->count() === $statements->count() ? 'paid' : ($paid->isEmpty() ? 'issued' : 'part_paid'),
            'paid_at' => $paid->count() === $statements->count() ? $paid->max('paid_at')?->toIso8601String() : null,
            'payment_reference' => $paid->first()?->getAttribute('payment_reference'),
            'deliveries' => $lines->where('kind', 'delivery')->count(),
            'fees_minor' => (int) $statements->sum('gross_minor'),
            'refunds_minor' => (int) $statements->sum(fn (SettlementStatement $s): int => min(0, (int) $s->getAttribute('adjustments_minor'))),
            'refunds_count' => $refunds->count(),
            'net_minor' => (int) $statements->sum('net_minor'),
            'lines' => $days->concat($adjustments)->sortBy('day')->values()->all(),
            'by_driver' => $byDriver,
        ];
    }

    /** @return list<SettlementStatement> the drivers' statements of one week */
    public function weekStatements(FleetPartner $fleet, string $week): array
    {
        $ids = Driver::query()->where('fleet_partner_id', $fleet->id)->pluck('id')->all();

        return SettlementStatement::query()->where('party_type', 'driver')->whereIn('driver_id', $ids)
            ->whereDate('period_start', $week)->with('driver.user:id,name')->orderBy('id')->get()->all();
    }

    /**
     * The top bar's search: the company's drivers by name, phone or plate,
     * and its deliveries by order reference.
     *
     * @return array{drivers: list<array<string, mixed>>, deliveries: list<array<string, mixed>>}
     */
    public function search(FleetPartner $fleet, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return ['drivers' => [], 'deliveries' => []];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
        $digits = preg_replace('/\D+/', '', $q) ?? '';

        $drivers = Driver::query()->where('fleet_partner_id', $fleet->id)
            ->where(function ($w) use ($like, $digits): void {
                $w->whereHas('user', fn ($u) => $u->where('name', 'ilike', $like)
                    ->when(mb_strlen($digits) >= 4, fn ($u2) => $u2->orWhere('phone', 'like', '%'.$digits.'%')))
                    ->orWhereHas('activeVehicle', fn ($v) => $v->where('plate', 'ilike', $like));
            })
            ->with(['user:id,name', 'activeVehicle'])->limit(8)->get();

        $deliveries = Delivery::query()->whereHas('driver', fn ($d) => $d->where('fleet_partner_id', $fleet->id))
            ->whereHas('order', fn ($o) => $o->where('reference', 'ilike', $like))
            ->with(['order:id,reference', 'driver.user:id,name'])->orderByDesc('id')->limit(8)->get();

        return [
            'drivers' => $drivers->map(fn (Driver $d): array => [
                'driver_id' => $d->public_id,
                'name' => $d->user?->name,
                'plate' => $d->activeVehicle?->getAttribute('plate'),
            ])->values()->all(),
            'deliveries' => $deliveries->map(fn (Delivery $d): array => [
                'delivery_id' => $d->public_id,
                'order_reference' => $d->order?->reference,
                'driver_id' => $d->driver?->public_id,
                'driver' => $d->driver?->user?->name,
                'stage' => $d->stage->value,
            ])->values()->all(),
        ];
    }

    /**
     * @param  list<int>  $driverIds
     * @return Collection<int, Delivery>
     */
    private function deliveredBetween(array $driverIds, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        if ($driverIds === []) {
            return collect();
        }

        return Delivery::query()->whereIn('driver_id', $driverIds)->where('stage', DeliveryStage::Delivered->value)
            ->where('delivered_at', '>=', $from->utc())->where('delivered_at', '<', $to->utc())
            ->get(['id', 'driver_id', 'delivered_at', 'dropoff_eta_at']);
    }

    private function late(Delivery $d): bool
    {
        return (bool) (OrderArrival::bounds($d->dropoff_eta_at, $d->delivered_at)['late'] ?? false);
    }

    private function timezone(FleetPartner $fleet): string
    {
        return (string) ($fleet->city?->getAttribute('timezone') ?? config('app.timezone'));
    }
}
