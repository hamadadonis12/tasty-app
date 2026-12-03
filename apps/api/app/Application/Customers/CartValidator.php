<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Menus\ComboPricer;
use App\Application\Menus\MenuSchedule;
use App\Application\Money\ExchangeRates;
use App\Application\Restaurants\BranchSchedule;
use App\Domain\Menus\Availability;
use App\Domain\Providers\H3Index;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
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
     * @param  array<int, array<string, mixed>>  $lines  each {item_id, quantity, modifier_ids?, notes?} or {combo_id, quantity, notes?}
     * @return array{
     *     branch: Branch,
     *     currency: string,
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
        ?int $clientTotalCentimes = null,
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
            ], __('This restaurant does not deliver to the selected address.'));
        }

        if (! $branch->restaurant->status->isOrderable() || $branch->status !== 'active') {
            throw DomainException::of(ErrorCode::RestaurantSuspended, [], __('This restaurant is not taking orders.'));
        }

        if (! app(BranchSchedule::class)->isOpen($branch)) {
            $changes[] = [
                'type' => 'branch_closed',
                'item' => $branch->name,
                'detail' => __('This branch is closed right now.'),
            ];
        }

        if ($lines === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'lines' => [__('Your cart is empty.')],
            ]);
        }

        // Combos are priced as bundles, apart from single dishes (audit G-125).
        $comboLines = array_values(array_filter($lines, fn (array $l): bool => ! empty($l['combo_id'])));
        $lines = array_values(array_filter($lines, fn (array $l): bool => empty($l['combo_id'])));
        $currency = $this->currencyFor($branch);

        $priced = [];
        $subtotal = 0;

        /*
         * Every item and its branch setting in two queries, not two per line
         * (audit G-159): a 20-line basket ran 40 lookups at every checkout.
         */
        $items = MenuItem::whereIn('public_id', collect($lines)->pluck('item_id')->filter()->unique()->values())
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
            ->with(['modifierGroups.modifiers', 'windows', 'category.windows'])
            ->get()
            ->keyBy('public_id');

        $settings = BranchMenuItem::where('branch_id', $branch->id)
            ->whereIn('menu_item_id', $items->pluck('id'))
            ->get()
            ->keyBy('menu_item_id');

        foreach ($lines as $line) {
            $item = $items->get($line['item_id']);

            if ($item === null) {
                // An item that is not on this restaurant's menu at all - a
                // stale cart, or a cart from a different restaurant.
                $changes[] = [
                    'type' => 'removed',
                    'item' => $line['item_id'],
                    'detail' => __('This item is no longer on the menu.'),
                ];

                continue;
            }

            $setting = $settings->get($item->id);

            if ($setting !== null && ! $setting->isOrderable()) {
                $changes[] = [
                    'type' => $setting->availability === Availability::Hidden ? 'removed' : 'unavailable',
                    'item' => $item->name,
                    'detail' => $setting->availability === Availability::OutOfStockUntilOpen
                        ? __('Sold out until the restaurant next opens.')
                        : __('This item is not available right now.'),
                ];

                continue;
            }

            // Served at set times only, such as breakfast (audit G-125).
            if (! app(MenuSchedule::class)->isServedNow($item, $branch)) {
                $changes[] = [
                    'type' => 'unavailable',
                    'item' => $item->name,
                    'detail' => __('This item is not served at this time.'),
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
                        ? __('Sold out.')
                        : __('Only :count left.', ['count' => $setting->stock_count]),
                    'available' => $setting->stock_count,
                ];

                if ($setting->stock_count === 0) {
                    continue;
                }

                $quantity = $setting->stock_count;
            }

            [$modifiers, $problems] = $this->resolveModifiers($item, $line['modifier_ids'] ?? []);

            // Reported, not repaired. A selection the customer did not make is
            // not one they agreed to pay for.
            foreach ($problems as $problem) {
                $changes[] = $problem;
            }

            $modifierTotal = array_sum(array_map(
                fn (MenuItemModifier $m): int => $m->price_delta_centimes,
                $modifiers,
            ));

            // Priced from the current menu row, never from what the app sent.
            // Never below zero: a large negative option used to make the
            // whole order negative, then a server error (audit G-173).
            $unit = max(0, $item->price_centimes + $modifierTotal);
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

        foreach ($comboLines as $comboLine) {
            $result = app(ComboPricer::class)->price($branch, $comboLine);

            if ($result['change'] !== null) {
                $changes[] = $result['change'];
            }

            if ($result['line'] !== null) {
                $priced[] = $result['line'];
                $subtotal += $result['line']['line_total_centimes'];
            }
        }

        if ($priced === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'lines' => [__('None of the items in your cart are available.')],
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
                'item' => __('Order total'),
                'detail' => __('Prices have changed since you added these items.'),
            ];
        }

        $deliveryFee = $this->deliveryFeeFor($branch, $lat, $lng);

        /*
         * The fee is configured in francs. An order in another currency gets
         * it converted explicitly at the administrators' rate, never added as
         * if it were the same money (audit G-122).
         */
        $deliveryFee = app(ExchangeRates::class)
            ->convert(Money::of($deliveryFee, (string) config('orders.fee_currency', 'CDF')), $currency)
            ->minor;

        /*
         * The whole bill the customer saw, delivery fee included (audit G-155).
         *
         * Checking only the food total let the delivery fee - which moves
         * with the address - change between the quote and the order without
         * anyone being told.
         */
        if ($clientTotalCentimes !== null && $clientTotalCentimes !== $subtotal + $deliveryFee) {
            $changes[] = [
                'type' => 'price_changed',
                'item' => __('Delivery fee'),
                'detail' => __('The total has changed since you last saw it.'),
            ];
        }

        return [
            'branch' => $branch,
            'currency' => $currency->value,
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
     * Resolve the chosen modifiers and check the group rules.
     *
     * Nothing here quietly corrects a selection. An unknown id, a modifier
     * belonging to a different item, the same one sent twice, a required
     * choice that was never made, too few or too many from one group - each
     * comes back as a described change naming the item and the group, and any
     * change makes the cart non-orderable. Silently repairing the selection
     * and charging for the result is the failure mode worth avoiding: the
     * customer would receive food they did not choose, at a price they were
     * never shown, and the kitchen would have no idea anything was wrong.
     *
     * The valid, de-duplicated modifiers are still returned so the cart
     * endpoint can show a coherent total alongside the explanation. Placement
     * refuses regardless.
     *
     * @param  array<int, mixed>  $chosenIds
     * @return array{0: array<int, MenuItemModifier>, 1: array<int, array<string, mixed>>}
     */
    private function resolveModifiers(MenuItem $item, array $chosenIds): array
    {
        $groups = $item->modifierGroups;

        if ($groups->isEmpty() && $chosenIds === []) {
            return [[], []];
        }

        $problems = [];
        $allowed = $groups->flatMap(fn ($group) => $group->modifiers)->keyBy('public_id');

        $resolved = [];
        $seen = [];

        foreach ($chosenIds as $chosen) {
            $id = (string) $chosen;
            $modifier = $allowed->get($id);

            if ($modifier === null) {
                /*
                 * Unknown, deleted, or belonging to another item.
                 *
                 * The last is what a tampered cart looks like: a cheap item
                 * wearing an expensive item's discount. It used to be dropped
                 * without comment, which priced the order correctly but left
                 * the customer looking at a total they could not explain.
                 */
                $problems[] = [
                    'type' => 'modifier_unknown',
                    'item' => $item->name,
                    'item_id' => $item->public_id,
                    'modifier_id' => $id,
                    'detail' => __('One of the options chosen is not available for this item.'),
                ];

                continue;
            }

            if (isset($seen[$id])) {
                $problems[] = [
                    'type' => 'modifier_duplicated',
                    'item' => $item->name,
                    'item_id' => $item->public_id,
                    'modifier_id' => $id,
                    'group' => $modifier->group?->name,
                    'detail' => __(':option was chosen more than once.', ['option' => $modifier->name]),
                ];

                // Counted once whatever happens, so a repeated id can never
                // be charged twice even if this were somehow reached.
                continue;
            }

            $seen[$id] = true;
            $resolved[] = $modifier;
        }

        foreach ($groups as $group) {
            $chosenInGroup = $group->modifiers
                ->filter(fn (MenuItemModifier $m): bool => isset($seen[$m->public_id]))
                ->count();

            // A group marked required needs at least one choice even if its
            // stated minimum is zero.
            $minimum = $group->required ? max(1, (int) $group->min_select) : (int) $group->min_select;

            if ($chosenInGroup < $minimum) {
                $problems[] = [
                    'type' => $chosenInGroup === 0 && $group->required ? 'modifier_required' : 'modifier_below_minimum',
                    'item' => $item->name,
                    'item_id' => $item->public_id,
                    'group' => $group->name,
                    'group_id' => $group->public_id,
                    'required_min' => $minimum,
                    'chosen' => $chosenInGroup,
                    'detail' => $minimum === 1
                        ? __('Choose an option from :group.', ['group' => $group->name])
                        : __('Choose at least :count options from :group.', ['count' => $minimum, 'group' => $group->name]),
                ];
            }

            // max_select 0 means no ceiling.
            $maximum = (int) $group->max_select;

            if ($maximum > 0 && $chosenInGroup > $maximum) {
                $problems[] = [
                    'type' => 'modifier_above_maximum',
                    'item' => $item->name,
                    'item_id' => $item->public_id,
                    'group' => $group->name,
                    'group_id' => $group->public_id,
                    'allowed_max' => $maximum,
                    'chosen' => $chosenInGroup,
                    'detail' => __('Choose at most :count options from :group.', ['count' => $maximum, 'group' => $group->name]),
                ];
            }
        }

        return [$resolved, $problems];
    }

    /**
     * The currency this branch sells in (audit G-40).
     *
     * The menu is priced in the restaurant's currency. A branch set to sell
     * in another one cannot be quoted: its prices would be read as the wrong
     * money, so the cart is refused rather than relabelled.
     */
    private function currencyFor(Branch $branch): Currency
    {
        $menu = (string) ($branch->restaurant->getAttribute('currency') ?? 'CDF');
        $sells = (string) ($branch->getAttribute('currency') ?? $menu);

        if ($menu !== $sells) {
            throw DomainException::of(ErrorCode::CurrencyMismatch, [
                'menu_currency' => $menu,
                'branch_currency' => $sells,
            ]);
        }

        return Currency::from($menu);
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

        // Capped (audit NF-025): a fee that grows without limit is never
        // what a customer agreed to.
        return min($base + ($rings * $perRing), (int) config('orders.delivery_fee_max_centimes'));
    }
}
