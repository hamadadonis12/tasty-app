<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CashLimits;
use App\Application\Cities\CityDirectory;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\FleetPartner;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Drivers and delivery companies on one page, as the portal redesign draws
 * it (Dec 2026): a card for each company (and TastyLife's own drivers) with
 * its rating and share on time this month; the drivers with what each is
 * doing now, rating, earnings this month and cash in hand; views by what
 * they are doing, and filters by company and vehicle.
 */
final class DriversBoardController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    private const LIVE_STAGES = ['delivered', 'cancelled', 'reassigned'];

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);
        $f = $request->validate([
            'view' => ['nullable', 'in:online,delivering,cash,suspended'],
            'company' => ['nullable', 'string', 'max:40'],
            'vehicle' => ['nullable', 'in:moto,bicycle,car,foot'],
            'search' => ['nullable', 'string', 'max:120'],
            'kyc_status' => ['nullable', 'in:pending,approved,rejected,suspended'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $tz = app(CityDirectory::class)->timezone(null);
        $month = CarbonImmutable::now($tz)->startOfMonth()->utc();

        $base = fn (): Builder => $this->inAdminCities(Driver::query(), 'city_id')
            ->when(($f['company'] ?? null) === 'tastylife', fn ($q) => $q->where('managed_by', 'tastylife'))
            ->when(isset($f['company']) && $f['company'] !== 'tastylife', fn ($q) => $q->whereIn('fleet_partner_id', FleetPartner::query()->where('public_id', $f['company'])->select('id')))
            ->when(isset($f['kyc_status']), fn ($q) => $q->where('kyc_status', $f['kyc_status']))
            ->when(isset($f['vehicle']), fn ($q) => $q->whereHas('activeVehicle', fn ($v) => $v->where('type', $f['vehicle'])))
            ->when(isset($f['search']) && trim((string) $f['search']) !== '', fn ($q) => $q->whereHas('user', fn ($u) => $u->where('name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $f['search'])).'%')));
        $busy = fn ($q) => $q->whereIn('id', DB::table('deliveries')->whereNotNull('driver_id')->whereNotIn('stage', self::LIVE_STAGES)->select('driver_id'));
        $holding = DB::table('driver_cash_entries')->groupBy('driver_id')->havingRaw('sum(amount_minor) > 0')->select('driver_id');
        // Suspended: by a KYC decision, or the whole account.
        $suspended = fn ($q) => $q->where(fn ($w) => $w->where('kyc_status', 'suspended')->orWhereHas('user', fn ($u) => $u->whereNotNull('suspended_at')));
        $view = fn (Builder $q, ?string $v): Builder => match ($v) {
            'online' => $q->where('availability', 'online'),
            'delivering' => $busy($q),
            'cash' => $q->whereIn('id', $holding),
            'suspended' => $suspended($q),
            default => $q,
        };

        $counts = ['all' => $base()->count()];
        foreach (['online', 'delivering', 'cash', 'suspended'] as $v) {
            $counts[$v] = $view($base(), $v)->count();
        }

        $page = $view($base(), $f['view'] ?? null)
            ->with(['user:id,name,suspended_at', 'activeVehicle', 'fleetPartner:id,name'])
            ->orderByDesc('availability')->orderBy('id')
            ->paginate(50);
        $ids = $page->getCollection()->pluck('id');

        $live = DB::table('deliveries')->whereIn('driver_id', $ids)->whereNotIn('stage', self::LIVE_STAGES)->pluck('stage', 'driver_id');
        $earned = DB::table('driver_earnings')->whereIn('driver_id', $ids)->where('earned_at', '>=', $month)
            ->groupBy('driver_id')->selectRaw('driver_id, sum(amount_centimes) as total')->pluck('total', 'driver_id');
        $cash = DB::table('driver_cash_entries')->whereIn('driver_id', $ids)->groupBy('driver_id')
            ->selectRaw('driver_id, sum(amount_minor) as held')->pluck('held', 'driver_id');
        // The cash limit of each driver's city (CashLimits), looked up once per city.
        $limits = [];
        $limitOf = function (?int $cityId) use (&$limits): int {
            return $limits[$cityId ?? 0] ??= (int) (app(CashLimits::class)->forCity($cityId)['limit_minor'] ?? 0);
        };

        $page->setCollection($page->getCollection()->map(function (Driver $d) use ($live, $earned, $cash, $limitOf): array {
            $stage = $live[$d->id] ?? null;
            $held = (int) ($cash[$d->id] ?? 0);
            $limit = $limitOf($d->city_id === null ? null : (int) $d->city_id);

            return [
                'id' => (string) $d->public_id,
                'name' => (string) $d->user?->name,
                'company' => $d->fleetPartner?->name,
                'vehicle' => $d->activeVehicle?->type?->value,
                'now' => $d->user?->suspended_at !== null || $d->kyc_status->value === 'suspended' ? 'suspended'
                    : ($stage !== null ? (in_array($stage, ['offerPending', 'assigned', 'toRestaurant', 'atRestaurant'], true) ? 'at_restaurant' : 'delivering')
                        : ($d->availability === 'online' ? 'free' : 'offline')),
                'rating' => (int) $d->rating_count > 0 ? round((int) $d->rating_total / (int) $d->rating_count, 1) : null,
                'earned_month_minor' => (int) ($earned[$d->id] ?? 0),
                'cash_minor' => max(0, $held),
                'cash_over_limit' => $limit > 0 && $held > $limit,
                'kyc_status' => $d->kyc_status->value,
            ];
        }));

        return ApiResponse::paginated($page, meta: [
            'counts' => $counts,
            'companies' => $this->companies($month),
            // Drivers waiting for their papers to be checked.
            'documents_to_check' => $this->inAdminCities(Driver::query(), 'city_id')->where('kyc_status', 'pending')->count(),
            'currency' => 'CDF',
        ]);
    }

    /**
     * One card per delivery company, then TastyLife's own drivers.
     *
     * @return list<array<string, mixed>>
     */
    private function companies(CarbonImmutable $month): array
    {
        $card = function (Builder $drivers, ?FleetPartner $f) use ($month): array {
            $ids = (clone $drivers)->pluck('id');
            $rating = (clone $drivers)->where('rating_count', '>', 0)->selectRaw('sum(rating_total)::float / nullif(sum(rating_count), 0) as r')->toBase()->value('r');
            $done = DB::table('deliveries')->join('orders', 'orders.id', '=', 'deliveries.order_id')
                ->whereIn('deliveries.driver_id', $ids)->where('deliveries.stage', 'delivered')->where('deliveries.delivered_at', '>=', $month)
                ->whereNotNull('orders.promised_arrival_at')
                ->selectRaw('count(*) as n, count(*) filter (where deliveries.delivered_at <= orders.promised_arrival_at) as on_time')->first();

            return [
                'id' => $f?->public_id,
                'name' => $f?->name,
                'status' => $f === null ? 'active' : (string) $f->status,
                'drivers' => $ids->count(),
                'online' => (clone $drivers)->where('availability', 'online')->count(),
                'rating' => $rating === null ? null : round((float) $rating, 1),
                'on_time_percent' => (int) ($done->n ?? 0) > 0 ? (int) round(100 * (int) $done->on_time / (int) $done->n) : null,
            ];
        };

        $cards = $this->inAdminCities(FleetPartner::query(), 'city_id')->whereIn('status', ['active', 'pending', 'suspended'])->where('is_tastylife', false)->orderBy('name')->get()
            ->map(fn (FleetPartner $f): array => $card($this->inAdminCities(Driver::query(), 'city_id')->where('fleet_partner_id', $f->id), $f))->all();
        $cards[] = $card($this->inAdminCities(Driver::query(), 'city_id')->where('managed_by', 'tastylife'), null);

        return $cards;
    }
}
