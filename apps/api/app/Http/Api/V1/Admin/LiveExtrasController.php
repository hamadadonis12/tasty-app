<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Domain\Accounts\Permission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\H3Index;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\BusyFeeRule;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverLocation;
use App\Models\FleetPartner;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What the live map of the portal redesign shows beside the map (Dec 2026):
 * the nearest free drivers for each order waiting for one, each delivery
 * company's drivers online against what it planned for this hour, the
 * average wait at the restaurant today, orders per driver, and the busy
 * fee in force.
 */
final class LiveExtrasController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    /** Driver positions older than this are not offered as "nearest". */
    private const FRESH_MINUTES = 3;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);
        $request->validate(['city' => ['nullable', 'uuid']]);
        $cityId = $request->filled('city') ? (int) (City::query()->where('public_id', (string) $request->query('city'))->value('id') ?? -1) : null;
        $mine = $this->adminCityIds();
        $inCity = fn ($q, string $column = 'city_id') => $q->when($cityId !== null, fn ($w) => $w->where($column, $cityId))
            ->when($mine !== null, fn ($w) => $w->whereIn($column, $mine));
        $tz = app(CityDirectory::class)->timezone($cityId);
        $now = CarbonImmutable::now($tz);
        $live = [DeliveryStage::Delivered->value, DeliveryStage::Cancelled->value, DeliveryStage::Reassigned->value];

        $online = $inCity(Driver::query())->where('availability', 'online');
        $busyIds = Delivery::query()->whereNotNull('driver_id')->whereNotIn('stage', $live)->pluck('driver_id')->unique();
        $free = (clone $online)->whereNotIn('id', $busyIds)->with('user:id,name')->get(['id', 'public_id', 'user_id', 'current_location_id']);
        $positions = DriverLocation::query()->whereIn('id', $free->pluck('current_location_id')->filter())
            ->where('recorded_at', '>=', $now->subMinutes(self::FRESH_MINUTES)->utc())->get()->keyBy('id');

        // The two nearest free drivers to each restaurant with an order waiting.
        $waiting = Delivery::query()->where('stage', DeliveryStage::OfferPending->value)
            ->whereHas('order.branch', fn ($b) => $inCity($b))
            ->with('order.branch:id,lat,lng')->limit(30)->get();
        $nearest = $waiting->mapWithKeys(function (Delivery $d) use ($free, $positions): array {
            $branch = $d->order?->branch;
            if ($branch === null || $branch->lat === null) {
                return [(string) $d->public_id => []];
            }
            $list = $free->map(function (Driver $driver) use ($positions, $branch): ?array {
                $at = $positions->get($driver->current_location_id);

                return $at === null ? null : [
                    'driver_id' => (string) $driver->public_id,
                    'name' => self::short((string) $driver->user?->name),
                    'km' => round(self::km((float) $at->lat, (float) $at->lng, (float) $branch->lat, (float) $branch->lng), 1),
                ];
            })->filter()->sortBy('km')->take(2)->values()->all();

            return [(string) $d->public_id => $list];
        });

        // What TastyLife does next by itself for each waiting order: the
        // driver it is offered to now and until when, or when it offers it
        // again after a miss (dispatch.expired_retry_after_seconds), or
        // nothing once the turns are used up and operations must choose.
        $offers = DB::table('dispatch_offers')->whereIn('delivery_id', $waiting->pluck('id'))
            ->orderBy('id')->get(['delivery_id', 'driver_id', 'status', 'expires_at', 'responded_at'])->groupBy('delivery_id');
        $offeredTo = Driver::query()->whereIn('id', $offers->flatten(1)->where('status', 'offered')->pluck('driver_id'))->with('user:id,name')->get()->keyBy('id');
        $retry = max(30, (int) config('dispatch.expired_retry_after_seconds', 120));
        $turns = max(1, (int) config('dispatch.expired_retry_max_turns', 3));
        $auto = $waiting->mapWithKeys(function (Delivery $d) use ($offers, $offeredTo, $retry, $turns): array {
            $list = $offers->get($d->id, collect());
            $open = $list->first(fn ($o) => $o->status === 'offered' && $o->expires_at !== null && CarbonImmutable::parse($o->expires_at)->isFuture());
            if ($open !== null) {
                return [(string) $d->public_id => ['state' => 'offered', 'driver' => self::short((string) $offeredTo->get($open->driver_id)?->user?->name), 'until' => CarbonImmutable::parse($open->expires_at)->toIso8601String()]];
            }
            $missed = $list->whereIn('status', ['expired', 'declined']);
            if ($missed->count() >= $turns) {
                return [(string) $d->public_id => ['state' => 'yours', 'driver' => null, 'until' => null]];
            }
            $last = $missed->last();
            $from = $last === null ? CarbonImmutable::parse($d->created_at) : CarbonImmutable::parse($last->responded_at ?? $last->expires_at);

            return [(string) $d->public_id => ['state' => 'retry', 'driver' => null, 'until' => $from->addSeconds($retry)->toIso8601String()]];
        });

        // Where orders came from in the last two hours, for the heat view:
        // the delivery cells, counted.
        $heat = Delivery::query()->where('deliveries.created_at', '>=', $now->subHours(2)->utc())->whereNotNull('customer_h3')
            ->whereHas('order.branch', fn ($b) => $inCity($b))
            ->groupBy('customer_h3')->selectRaw('customer_h3, count(*) as n')->orderByDesc('n')->limit(200)->toBase()->get()
            ->map(function ($row): ?array {
                try {
                    [$lat, $lng] = app(H3Index::class)->cellToLatLng((string) $row->customer_h3);
                } catch (\Throwable) {
                    return null;
                }

                return ['lat' => round((float) $lat, 5), 'lng' => round((float) $lng, 5), 'orders' => (int) $row->n];
            })->filter()->values()->all();

        // Each delivery company: online, all its drivers, and what it planned for this hour.
        $weekday = (int) $now->dayOfWeekIso;
        $companies = $inCity(FleetPartner::query())->where('status', 'active')->where('is_tastylife', false)->orderBy('name')->get(['id', 'name'])
            ->map(function (FleetPartner $f) use ($weekday, $now): array {
                $drivers = Driver::query()->where('fleet_partner_id', $f->id);
                $onlineNow = (clone $drivers)->where('availability', 'online')->count();
                $needed = (int) DB::table('fleet_shift_targets')->where('fleet_partner_id', $f->id)
                    ->where('weekday', $weekday)->where('hour', $now->hour)->value('drivers_needed');

                return ['name' => (string) $f->name, 'online' => $onlineNow, 'drivers' => (clone $drivers)->count(),
                    'needed' => $needed, 'short' => max(0, $needed - $onlineNow)];
            })->values()->all();
        $own = $inCity(Driver::query())->where('managed_by', 'tastylife');
        $companies[] = ['name' => null, 'online' => (clone $own)->where('availability', 'online')->count(), 'drivers' => (clone $own)->count(), 'needed' => 0, 'short' => 0];

        // The wait at the restaurant today: from ready to picked up.
        $pickup = Delivery::query()->whereNotNull('picked_up_at')->where('picked_up_at', '>=', $now->startOfDay()->utc())
            ->whereHas('order', fn ($o) => $o->whereNotNull('ready_at')->whereHas('branch', fn ($b) => $inCity($b)))
            ->join('orders', 'orders.id', '=', 'deliveries.order_id')
            ->selectRaw('avg(extract(epoch from (deliveries.picked_up_at - orders.ready_at))) as seconds')->toBase()->value('seconds');

        $activeOrders = Delivery::query()->whereNotIn('stage', $live)->whereHas('order.branch', fn ($b) => $inCity($b))->count();
        $onlineCount = (clone $online)->count();

        // The busy fee in force now, if any.
        $minutes = $now->hour * 60 + $now->minute;
        $busy = $inCity(BusyFeeRule::query())->where('active', true)->get()->first(function (BusyFeeRule $r) use ($weekday, $minutes): bool {
            $days = (array) ($r->days ?? []);
            [$sh, $sm] = array_map('intval', explode(':', substr((string) $r->starts_at, 0, 5)) + [0, 0]);
            [$eh, $em] = array_map('intval', explode(':', substr((string) $r->ends_at, 0, 5)) + [0, 0]);

            return ($days === [] || in_array($weekday, array_map('intval', $days), true))
                && $minutes >= $sh * 60 + $sm && $minutes < $eh * 60 + $em;
        });

        return ApiResponse::data([
            'nearest' => $nearest,
            'auto' => $auto,
            'heat' => $heat,
            'companies' => $companies,
            'pickup_wait_minutes' => $pickup === null ? null : (int) round(((float) $pickup) / 60),
            'orders_per_driver' => $onlineCount === 0 ? null : round($activeOrders / $onlineCount, 1),
            'busy_fee' => $busy === null ? null : [
                'name' => (string) $busy->name,
                'type' => (string) $busy->surcharge_type,
                'value' => (int) $busy->surcharge_value,
                'currency' => (string) $busy->currency,
            ],
        ]);
    }

    /** "Jean M.": a first name and an initial. */
    private static function short(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        return ($parts[0] ?? '').(isset($parts[1]) ? ' '.mb_substr($parts[1], 0, 1).'.' : '');
    }

    private static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * 6371.0 * asin(min(1.0, sqrt($a)));
    }
}
