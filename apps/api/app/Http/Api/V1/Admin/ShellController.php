<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Customers\CustomerDirectory;
use App\Application\Drivers\AdminDriverSearch;
use App\Application\Monitoring\StatusPage;
use App\Application\Orders\AdminOrderSearch;
use App\Application\Reporting\LiveOperationsBoard;
use App\Application\Restaurants\AdminRestaurantSearch;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\RestaurantApplication;
use App\Models\SupportCase;
use App\Models\SupportChat;
use App\Models\User;
use App\Support\Security\ContactMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * What the admin console's frame shows on every page (portal redesign,
 * Dec 2026): the counts beside the menu entries, whether the platform is
 * running, the cities this person can pick, and the top bar's search.
 *
 * Each count is only for an administrator who may open the page it sits
 * beside, and only for their cities.
 */
final class ShellController extends Controller
{
    use LimitsToAdminCities;

    /** Counts are a glance, not a ledger: read again at most this often. */
    private const CACHE_SECONDS = 20;

    private const RESULTS = 5;

    public function __construct(
        private readonly LiveOperationsBoard $board,
        private readonly StatusPage $status,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $this->admin($request);
        $request->validate(['city_id' => ['nullable', 'uuid']]);

        $mine = $this->adminCityIds();
        $cities = $this->inAdminCities(City::query(), 'id')->orderByDesc('is_default')->orderBy('name')
            ->get(['id', 'public_id', 'name']);
        $chosen = $request->filled('city_id') ? $cities->firstWhere('public_id', (string) $request->query('city_id')) : null;
        // Limited to cities: always one of theirs.
        if ($chosen === null && $mine !== null) {
            $chosen = $cities->first();
        }

        $can = fn (Permission $p): bool => $user->hasPermissionTo($p->value);
        $key = 'admin-shell:'.($chosen?->getAttribute('public_id') ?? 'all').':'.implode(',', $mine ?? ['*']);

        $counts = Cache::remember($key, self::CACHE_SECONDS, function () use ($chosen, $mine): array {
            $cityId = $chosen?->getKey();
            $board = $this->board->snapshot(['city' => $chosen?->getAttribute('public_id')], false, $mine);

            return [
                'waiting_for_driver' => (int) $board['counts']['waiting_for_driver'],
                'late' => (int) $board['counts']['late'],
                'refunds_due' => $this->inAdminCities(Payment::query(), 'order.branch.city_id')
                    ->when($cityId !== null, fn ($q) => $q->whereHas('order.branch', fn ($b) => $b->where('city_id', $cityId)))
                    ->whereNotNull('refund_required_at')->whereNull('refunded_at')->count(),
                'support_waiting' => SupportChat::query()->where('status', 'waiting')->count()
                    + SupportCase::query()->where('status', 'open')
                        ->when($cityId !== null, fn ($q) => $q->where('city_id', $cityId))->count(),
                'applications' => RestaurantApplication::query()->where('status', 'submitted')->count(),
            ];
        });

        $status = Cache::remember('admin-shell:status', self::CACHE_SECONDS, fn (): array => [
            'overall' => (string) ($this->status->public()['overall'] ?? 'operational'),
        ]);

        return ApiResponse::data([
            'badges' => array_filter([
                '/orders' => $can(Permission::AdminOrderView) ? $counts['waiting_for_driver'] : null,
                '/refunds' => $can(Permission::AdminFinanceManage) ? $counts['refunds_due'] : null,
                '/support/chats' => $can(Permission::AdminSupportManage) ? $counts['support_waiting'] : null,
                '/live-map' => $can(Permission::AdminDeliveryView) ? $counts['late'] : null,
                '/restaurants' => $can(Permission::AdminRestaurantManage) ? $counts['applications'] : null,
            ], fn (?int $n): bool => $n !== null && $n > 0),
            'status' => $status['overall'],
            'cities' => $cities->map(fn (City $c): array => ['id' => (string) $c->getAttribute('public_id'), 'name' => (string) $c->getAttribute('name')])->values()->all(),
            'city' => $chosen?->getAttribute('public_id'),
            'all_cities_allowed' => $mine === null,
        ]);
    }

    /**
     * The top bar's search: orders by reference, people by name or whole
     * phone number, restaurants by name. Each group only for those who may
     * open it; phone numbers come back masked.
     */
    public function search(Request $request): JsonResponse
    {
        $user = $this->admin($request);
        $q = trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        $can = fn (Permission $p): bool => $user->hasPermissionTo($p->value);

        $orders = $can(Permission::AdminOrderView)
            ? $this->inAdminCities(app(AdminOrderSearch::class)->query(['q' => $q]), 'branch.city_id')
                ->with(['branch.restaurant:id,name', 'customer:id,name'])->orderByDesc('id')->limit(self::RESULTS)->get()
                ->map(fn (Order $o): array => [
                    'id' => (string) $o->getAttribute('public_id'),
                    'reference' => (string) $o->getAttribute('reference'),
                    'restaurant' => $o->branch?->restaurant?->name,
                    'customer' => $o->customer?->name,
                    'status' => $o->status->value,
                ])->values()->all()
            : [];

        // A customer search needs three characters (the customers page's rule).
        $customers = $can(Permission::AdminOrderView) && mb_strlen($q) >= 3
            ? app(CustomerDirectory::class)->query(['q' => $q])->orderByDesc('id')->limit(self::RESULTS)->get()
                ->map(fn (Customer $c): array => [
                    'id' => (string) $c->getAttribute('public_id'),
                    'name' => (string) $c->getAttribute('name'),
                    'phone' => ContactMask::phone($c->getAttribute('phone')),
                ])->values()->all()
            : [];

        $drivers = $can(Permission::AdminDriverView)
            ? $this->inAdminCities(app(AdminDriverSearch::class)->query(['search' => $q]), 'city_id')
                ->with('user:id,name,phone')->orderByDesc('id')->limit(self::RESULTS)->get()
                ->map(fn (Driver $d): array => [
                    'id' => (string) $d->getAttribute('public_id'),
                    'name' => (string) $d->user?->name,
                    'phone' => ContactMask::phone($d->user?->getAttribute('phone')),
                ])->values()->all()
            : [];

        $restaurants = $can(Permission::AdminRestaurantManage)
            ? $this->inAdminCities(app(AdminRestaurantSearch::class)->query(['search' => $q]), 'city_id')
                ->orderBy('name')->limit(self::RESULTS)->get(['id', 'public_id', 'name', 'status'])
                ->map(fn (Restaurant $r): array => [
                    'id' => (string) $r->getAttribute('public_id'),
                    'name' => (string) $r->getAttribute('name'),
                    'status' => $r->status->value,
                ])->values()->all()
            : [];

        return ApiResponse::data(compact('orders', 'customers', 'drivers', 'restaurants'));
    }

    /** Administrators only: the frame belongs to the admin console. */
    private function admin(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasRole(Role::TastyLifeAdmin->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $user;
    }
}
