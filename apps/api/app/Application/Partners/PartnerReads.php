<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\PartnerApp;
use App\Models\Restaurant;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * What the partner API reads, always limited to the app's restaurants
 * (tracker G-126). Read-only: nothing here changes an order or a menu.
 *
 * No customer phone numbers, addresses or names leave through it: a partner
 * system needs what was ordered and where it stands, not who ordered it.
 */
final class PartnerReads
{
    /** @return Builder<Restaurant> */
    public function restaurants(PartnerApp $app): Builder
    {
        return Restaurant::query()
            ->when(! $app->platform_wide, fn ($q) => $q->whereIn('id', PartnerApps::restaurantIdsOf($app)));
    }

    public function restaurant(PartnerApp $app, string $publicId): Restaurant
    {
        return $this->restaurants($app)->where('public_id', $publicId)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    /**
     * Orders of the app's restaurants, newest change first.
     *
     * @param  array{restaurant_id?: ?string, status?: ?string, updated_since?: ?string, per_page?: ?int}  $filters
     * @return CursorPaginator<int, Order>
     */
    public function orders(PartnerApp $app, array $filters): CursorPaginator
    {
        $restaurantIds = $this->restaurants($app)
            ->when(! empty($filters['restaurant_id']), fn ($q) => $q->where('public_id', $filters['restaurant_id']))
            ->pluck('id');

        return Order::query()
            ->whereIn('branch_id', Branch::withTrashed()->whereIn('restaurant_id', $restaurantIds)->select('id'))
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['updated_since']), fn ($q) => $q->where('updated_at', '>=', $filters['updated_since']))
            ->with(['items.modifiers', 'branch.restaurant', 'delivery'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->cursorPaginate(min(100, max(1, (int) ($filters['per_page'] ?? 25))));
    }

    public function order(PartnerApp $app, string $publicId): Order
    {
        $order = Order::query()->where('public_id', $publicId)->with(['items.modifiers', 'branch.restaurant', 'delivery'])->first();
        $restaurantId = $order?->branch?->getAttribute('restaurant_id');

        if ($order === null || $restaurantId === null || ! $this->restaurants($app)->whereKey($restaurantId)->exists()) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $order;
    }

    /** @return array<string, mixed> */
    public static function presentOrder(Order $order): array
    {
        $branch = $order->branch;
        $delivery = $order->getRelationValue('delivery');

        return [
            'id' => (string) $order->public_id,
            'reference' => (string) $order->reference,
            'status' => $order->status->value,
            'fulfilment' => (string) ($order->getAttribute('fulfilment') ?? 'delivery'),
            'restaurant_id' => (string) $branch?->getRelationValue('restaurant')?->getAttribute('public_id'),
            'branch_id' => (string) $branch?->getAttribute('public_id'),
            'branch_name' => (string) $order->getAttribute('branch_name'),
            'currency' => (string) ($order->getAttribute('currency') ?? 'CDF'),
            'items' => $order->items->map(fn (Model $item): array => [
                'name' => (string) $item->getAttribute('name'),
                'quantity' => (int) $item->getAttribute('quantity'),
                'unit_price_centimes' => (int) $item->getAttribute('unit_price_centimes'),
                'line_total_centimes' => (int) $item->getAttribute('line_total_centimes'),
                'notes' => $item->getAttribute('notes'),
                'modifiers' => collect($item->getRelationValue('modifiers') ?? [])->map(fn (Model $m): array => [
                    'name' => (string) $m->getAttribute('name'),
                    'price_delta_centimes' => (int) $m->getAttribute('price_delta_centimes'),
                ])->values()->all(),
            ])->values()->all(),
            'subtotal_centimes' => (int) $order->subtotal_centimes,
            'delivery_fee_centimes' => (int) $order->delivery_fee_centimes,
            'busy_fee_centimes' => (int) ($order->getAttribute('busy_fee_centimes') ?? 0),
            'small_order_fee_centimes' => (int) ($order->getAttribute('small_order_fee_centimes') ?? 0),
            'tax_centimes' => (int) ($order->getAttribute('tax_centimes') ?? 0),
            'discount_centimes' => (int) ($order->discount_centimes ?? 0),
            'total_centimes' => (int) $order->total_centimes,
            'payment_method' => $order->paymentMethod()->value,
            'delivery_stage' => $delivery === null ? null : $delivery->getAttribute('stage')?->value,
            'placed_at' => $order->getAttribute('placed_at')?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }

    /**
     * A restaurant's menu: categories, items, prices and options, and for
     * each branch whether the item can be ordered now.
     *
     * @return array<string, mixed>
     */
    public function menu(Restaurant $restaurant): array
    {
        $branches = Branch::query()->where('restaurant_id', $restaurant->id)->orderBy('name')->get(['id', 'public_id', 'name', 'status']);
        $categories = MenuCategory::query()->where('restaurant_id', $restaurant->id)->orderBy('position')->orderBy('id')
            ->with(['items' => fn ($q) => $q->orderBy('position')->orderBy('id'), 'items.modifierGroups.modifiers'])
            ->get();

        $itemIds = $categories->flatMap(fn (MenuCategory $c) => $c->items->modelKeys())->all();
        $settings = BranchMenuItem::query()->whereIn('menu_item_id', $itemIds)->get(['branch_id', 'menu_item_id', 'availability', 'price_centimes'])
            ->groupBy('menu_item_id');
        // Which branches sell which menu (restaurant ops, item 4): menu id => branch ids.
        $sellers = DB::table('branch_menus')->whereIn('branch_id', $branches->modelKeys())->get(['branch_id', 'menu_id'])
            ->groupBy('menu_id')->map(fn ($rows) => $rows->pluck('branch_id')->map(fn ($id): int => (int) $id)->all());
        $branchIds = $branches->mapWithKeys(fn (Branch $b): array => [(int) $b->getKey() => (string) $b->getAttribute('public_id')]);

        return [
            'restaurant' => [
                'id' => (string) $restaurant->getAttribute('public_id'),
                'name' => (string) $restaurant->getAttribute('name'),
                'currency' => (string) ($restaurant->getAttribute('currency') ?? 'CDF'),
            ],
            'branches' => $branches->map(fn (Branch $b): array => [
                'id' => (string) $b->getAttribute('public_id'),
                'name' => (string) $b->getAttribute('name'),
                'status' => (string) $b->getAttribute('status'),
            ])->values()->all(),
            'categories' => $categories->map(fn (MenuCategory $category): array => [
                'id' => (string) $category->getAttribute('public_id'),
                'name' => (string) $category->getAttribute('name'),
                'items' => $category->items->map(fn (Model $item): array => [
                    'id' => (string) $item->getAttribute('public_id'),
                    'name' => (string) $item->getAttribute('name'),
                    'description' => $item->getAttribute('description'),
                    'price_centimes' => (int) $item->getAttribute('price_centimes'),
                    'option_groups' => collect($item->getRelationValue('modifierGroups') ?? [])->map(fn (Model $group): array => [
                        'id' => (string) $group->getAttribute('public_id'),
                        'name' => (string) $group->getAttribute('name'),
                        'min_select' => (int) $group->getAttribute('min_select'),
                        'max_select' => (int) $group->getAttribute('max_select'),
                        'options' => collect($group->getRelationValue('modifiers') ?? [])->map(fn (Model $m): array => [
                            'id' => (string) $m->getAttribute('public_id'),
                            'name' => (string) $m->getAttribute('name'),
                            'price_delta_centimes' => (int) $m->getAttribute('price_delta_centimes'),
                        ])->values()->all(),
                    ])->values()->all(),
                    // Branch id => available | out_of_stock_until_open | hidden.
                    // A branch with no setting sells the item; a branch that
                    // does not sell this menu shows it as hidden.
                    'availability' => $branchIds->mapWithKeys(fn (string $public, int $id): array => [
                        $public => in_array($id, $sellers->get((int) $category->getAttribute('menu_id'), []), true)
                            ? self::availabilityCode($settings->get($item->getKey())?->firstWhere('branch_id', $id)?->getAttribute('availability'))
                            : 'hidden',
                    ])->all(),
                    // Branch id => that branch's own price, only where it has one.
                    'branch_prices' => (object) $branchIds->mapWithKeys(function (string $public, int $id) use ($settings, $item): array {
                        $own = $settings->get($item->getKey())?->firstWhere('branch_id', $id)?->getAttribute('price_centimes');

                        return $own === null ? [] : [$public => (int) $own];
                    })->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** The setting's code; the model casts it to the enum. */
    private static function availabilityCode(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : (string) ($value ?? 'available');
    }
}
