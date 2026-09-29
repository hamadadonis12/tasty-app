<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Restaurants\BranchSchedule;
use App\Domain\Menus\Availability;
use App\Domain\Providers\H3Index;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;

/**
 * Checks a cart the app sends and prices it from the database.
 *
 * The app's totals are a display convenience and nothing more. Everything that
 * decides what a customer is charged is computed here, from current menu rows,
 * because the alternative is trusting a number that travelled through a device
 * somebody else controls.
 *
 * It reports rather than repairs. A price that moved, an item that sold out, a
 * branch that closed - each comes back as a described change for the customer
 * to accept, because silently adjusting someone's order and then charging them
 * for it is how you lose them.
 */
final class CartValidator
{
    public function __construct(private readonly ServiceabilityService $serviceability) {}

    /**
     * @param  array<int, array{item_id: string, quantity: int, modifier_ids?: array<int, string>, notes?: ?string}>  $lines
     * @return array{
     *     branch: Branch,
     *     lines: array<int, array<string, mixed>>,
     *     subtotal_centimes: int,
     *     delivery_fee_centimes: int,
     *     total_centimes: int,
     *     changes: array<int, array{type: string, item: string, detail: string}>,
     *     delivery_fee_basis: string,
     *     orderable: bool
     * }
     */
    public function validate(
        Branch $branch,
        array $lines,
        float $lat,
        float $lng,
        ?int $clientSubtotalCentimes = null,
    ): array {
        $changes = [];

        /*
         * Coverage first.
         *
         * A cart is built over minutes, and a customer can change address
         * halfway through. If the branch can no longer reach them, nothing
         * else about the cart matters - and checkout must be blocked rather
         * than the cart silently emptied.
         */
        if (! $this->serviceability->branchCovers($branch, $lat, $lng)) {
            throw DomainException::of(ErrorCode::OutsideDeliveryArea, [
                'hint' => 'out_of_coverage',
                'branch' => $branch->public_id,
            ], 'This restaurant does not deliver to the selected address.');
        }

        if (! $branch->restaurant->status->isOrderable() || $branch->status !== 'active') {
            throw DomainException::of(ErrorCode::RestaurantSuspended, [], 'This restaurant is not taking orders.');
        }

        if (! app(BranchSchedule::class)->isOpen($branch)) {
            $changes[] = [
                'type' => 'branch_closed',
                'item' => $branch->name,
                'detail' => 'This branch is closed right now.',
            ];
        }

        if ($lines === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'lines' => ['Your cart is empty.'],
            ]);
        }

        $priced = [];
        $subtotal = 0;

        foreach ($lines as $line) {
            $item = MenuItem::where('public_id', $line['item_id'])
                ->whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
                ->with('modifierGroups.modifiers')
                ->first();

            if ($item === null) {
                // An item that is not on this restaurant's menu at all - a
                // stale cart, or a cart from a different restaurant.
                $changes[] = [
                    'type' => 'removed',
                    'item' => $line['item_id'],
                    'detail' => 'This item is no longer on the menu.',
                ];

                continue;
            }

            $setting = BranchMenuItem::where('branch_id', $branch->id)
                ->where('menu_item_id', $item->id)
                ->first();

            if ($setting !== null && ! $setting->isOrderable()) {
                $changes[] = [
                    'type' => $setting->availability === Availability::Hidden ? 'removed' : 'unavailable',
                    'item' => $item->name,
                    'detail' => $setting->availability === Availability::OutOfStockUntilOpen
                        ? 'Sold out until the restaurant next opens.'
                        : 'This item is not available right now.',
                ];

                continue;
            }

            $quantity = max(1, min(50, (int) ($line['quantity'] ?? 1)));

            /*
             * More than the branch has left.
             *
             * Reported here so the customer sees it while they can still
             * change it. The binding check is the conditional decrement in
             * OrderPlacement, which runs inside the order transaction - this
             * read is a courtesy and is already stale by the time it returns.
             */
            if ($setting !== null && $setting->stock_count !== null && $setting->stock_count < $quantity) {
                $changes[] = [
                    'type' => 'quantity_reduced',
                    'item' => $item->name,
                    'detail' => $setting->stock_count === 0
                        ? 'Sold out.'
                        : 'Only '.$setting->stock_count.' left.',
                    'available' => $setting->stock_count,
                ];

                if ($setting->stock_count === 0) {
                    continue;
                }

                $quantity = $setting->stock_count;
            }

            $modifiers = $this->resolveModifiers($item, $line['modifier_ids'] ?? []);

            $modifierTotal = array_sum(array_map(
                fn (MenuItemModifier $m): int => $m->price_delta_centimes,
                $modifiers,
            ));

            // Priced from the current menu row, never from what the app sent.
            $unit = $item->price_centimes + $modifierTotal;
            $lineTotal = $unit * $quantity;
            $subtotal += $lineTotal;

            $priced[] = [
                'item_id' => $item->public_id,
                'name' => $item->name,
                'quantity' => $quantity,
                'unit_price_centimes' => $unit,
                'line_total_centimes' => $lineTotal,
                'notes' => isset($line['notes']) ? mb_substr((string) $line['notes'], 0, 255) : null,
                'modifiers' => array_map(fn (MenuItemModifier $m): array => [
                    'id' => $m->public_id,
                    'name' => $m->name,
                    'price_delta_centimes' => $m->price_delta_centimes,
                ], $modifiers),
                '_model_id' => $item->id,
                '_tracks_stock' => $setting !== null && $setting->stock_count !== null,
                '_modifier_models' => $modifiers,
            ];
        }

        if ($priced === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'lines' => ['None of the items in your cart are available.'],
                'changes' => $changes,
            ]);
        }

        /*
         * A price the customer was not shown.
         *
         * Reported rather than absorbed: the customer agreed to a number, and
         * charging a different one without saying so is the thing that makes
         * people stop trusting an app.
         */
        if ($clientSubtotalCentimes !== null && $clientSubtotalCentimes !== $subtotal) {
            $changes[] = [
                'type' => 'price_changed',
                'item' => 'Order total',
                'detail' => 'Prices have changed since you added these items.',
            ];
        }

        $deliveryFee = $this->deliveryFeeFor($branch, $lat, $lng);

        return [
            'branch' => $branch,
            'lines' => $priced,
            'subtotal_centimes' => $subtotal,
            'delivery_fee_centimes' => $deliveryFee,
            // Named so nothing downstream can present this as a road-distance
            // fare. It is hexagon rings, and it is a demo placeholder.
            'delivery_fee_basis' => 'h3_grid_rings_demo_placeholder',
            'total_centimes' => $subtotal + $deliveryFee,
            'changes' => $changes,
            // Anything that changed needs the customer to look before they pay.
            'orderable' => $changes === [],
        ];
    }

    /**
     * Resolve the chosen modifiers, keeping only ones that belong to the item.
     *
     * @return array<int, MenuItemModifier>
     */
    private function resolveModifiers(MenuItem $item, array $chosenIds): array
    {
        if ($chosenIds === []) {
            return [];
        }

        $allowed = $item->modifierGroups
            ->flatMap(fn ($group) => $group->modifiers)
            ->keyBy('public_id');

        $resolved = [];

        foreach ($chosenIds as $id) {
            $modifier = $allowed->get($id);

            // A modifier from another item is dropped rather than priced. It
            // is the shape a tampered cart takes: a cheap item with an
            // expensive item's discount attached.
            if ($modifier !== null) {
                $resolved[] = $modifier;
            }
        }

        return $resolved;
    }

    /**
     * Delivery fee, as a demo placeholder.
     *
     * This is hexagon ring distance - how many H3 cells lie between the branch
     * and the customer - multiplied by a configured rate. It is not road
     * distance, not travel time, and not a quote from a routing provider. It
     * ignores the river, one-way streets and traffic, so a branch across the
     * water can price identically to one down the road.
     *
     * Good enough to demonstrate that fees vary with distance and are computed
     * server-side. It must be replaced with a real routing or pricing provider
     * before anyone is charged one of these numbers.
     */
    private function deliveryFeeFor(Branch $branch, float $lat, float $lng): int
    {
        $h3 = app(H3Index::class);

        $rings = $h3->gridDistance(
            $branch->h3_cell,
            $this->serviceability->cellFor($lat, $lng),
        );

        $base = (int) config('orders.delivery_fee_base_centimes');
        $perRing = (int) config('orders.delivery_fee_per_ring_centimes');

        return $base + ($rings * $perRing);
    }
}
