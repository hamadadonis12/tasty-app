<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Menus\BranchMenus;
use App\Application\Menus\ComboPricer;
use App\Application\Menus\MenuSchedule;
use App\Application\Pricing\BusyTimePricing;
use App\Application\Pricing\DeliveryPricing;
use App\Application\Restaurants\BranchSchedule;
use App\Domain\Menus\Availability;
use App\Domain\Providers\H3Index;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use Carbon\CarbonImmutable;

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
    public const DELIVERY = 'delivery';

    /** The customer collects the order themselves: no driver, no delivery fee (audit G-131). */
    public const PICKUP = 'pickup';

    public function __construct(
        private readonly ServiceabilityService $serviceability,
        private readonly DeliveryPricing $pricing,
        private readonly BusyTimePricing $busy,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $lines  each {item_id, quantity, modifier_ids?, notes?} or {combo_id, quantity, notes?}
     * @return array{
     *     branch: Branch,
     *     currency: string,
     *     lines: array<int, array<string, mixed>>,
     *     subtotal_centimes: int,
     *     delivery_fee_centimes: int,
     *     small_order_fee_centimes: int,
     *     busy_fee_centimes: int,
     *     busy_fee_driver_share_centimes: int,
     *     busy_fee_rule_id: ?string,
     *     busy_fee_reason: ?string,
     *     minimum_order_centimes: ?int,
     *     tax: array{tax_centimes: int, rate_basis_points: ?int, inclusive: bool, label: ?string},
     *     tax_centimes: int,
     *     total_centimes: int,
     *     changes: array<int, array<string, mixed>>,
     *     delivery_fee_basis: string,
     *     fulfilment: string,
     *     menu_hash: string,
     *     dropoff_cell: ?string,
     *     orderable: bool
     * }
     */
    public function validate(
        Branch $branch,
        array $lines,
        ?float $lat,
        ?float $lng,
        ?int $clientSubtotalCentimes = null,
        ?int $clientTotalCentimes = null,
        string $fulfilment = self::DELIVERY,
        ?CarbonImmutable $kitchenAt = null,
    ): array {
        $changes = [];
        $pickup = $fulfilment === self::PICKUP;

        /*
         * A restaurant that is not trading is said to be not trading.
         *
         * Checked before coverage: a suspended restaurant used to be
         * reported as "does not deliver to your address", which sent the
         * customer off to change an address that was never the problem
         * (audit G-174).
         */
        if (! $branch->restaurant->status->isOrderable() || $branch->status !== 'active') {
            throw DomainException::of(ErrorCode::RestaurantSuspended, [], __('This restaurant is not taking orders.'));
        }

        /*
         * Coverage next, for a delivery.
         *
         * A cart is built over minutes, and a customer can change address
         * halfway through. If the branch can no longer reach them, nothing
         * else about the cart matters - and checkout must be blocked rather
         * than the cart silently emptied. A pickup goes nowhere, so it has
         * no area to be outside of.
         */
        if (! $pickup && ($lat === null || $lng === null || ! $this->serviceability->branchCovers($branch, $lat, $lng))) {
            throw DomainException::of(ErrorCode::OutsideDeliveryArea, [
                'hint' => 'out_of_coverage',
                'branch' => $branch->public_id,
            ], __('This restaurant does not deliver to the selected address.'));
        }

        /*
         * Open when the kitchen gets the order: now, or for an order for
         * later the moment it is released to the restaurant (G-124), when
         * dishes served at set times are checked too.
         */
        // The hours of this order's channel (restaurant ops, item 1).
        if (! app(BranchSchedule::class)->isOpen($branch, $kitchenAt, $pickup ? self::PICKUP : self::DELIVERY)) {
            $changes[] = [
                'type' => 'branch_closed',
                'item' => $branch->name,
                'detail' => $kitchenAt === null
                    ? __('This branch is closed right now.')
                    : __('This branch is closed at the time you chose.'),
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

        // Priced, so the customer can see it, but not orderable: orders are
        // taken in francs only until currency rules exist (tracker RM-22).
        if (! in_array($currency->value, (array) config('orders.accepted_currencies', ['CDF']), true)) {
            $changes[] = [
                'type' => 'currency_not_accepted',
                'item' => (string) $branch->restaurant->getAttribute('name'),
                'detail' => __('This restaurant prices in :currency. TastyLife takes orders in Congolese francs only for now.', ['currency' => $currency->value]),
            ];
        }

        $priced = [];
        $subtotal = 0;

        // Portions already counted against a branch's stock by earlier lines:
        // the same burger on two lines (one with cheese, one without) used to
        // be checked against the shelf one line at a time (audit G-174).
        $claimed = [];

        // What priced this cart, so a locked quote can tell later whether the
        // menu changed underneath it (audit G-119).
        $fingerprint = [];

        /*
         * Every item and its branch setting in two queries, not two per line
         * (audit G-159): a 20-line basket ran 40 lookups at every checkout.
         */
        /*
         * Only dishes on a menu this branch sells (restaurant ops, item 4):
         * a dish on another branch's own menu is "no longer on the menu"
         * here, exactly like a deleted one.
         */
        $items = app(BranchMenus::class)->onBranch(
            MenuItem::whereIn('public_id', collect($lines)->pluck('item_id')->filter()->unique()->values()),
            $branch,
        )
            ->with(['modifierGroups.modifiers', 'windows', 'category.windows', 'category.menu.windows'])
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
            if (! app(MenuSchedule::class)->isServedNow($item, $branch, $kitchenAt)) {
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
            $left = $setting?->stock_count === null ? null : max(0, $setting->stock_count - ($claimed[$item->id] ?? 0));

            if ($left !== null && $left < $quantity) {
                $changes[] = [
                    'type' => 'quantity_reduced',
                    'item' => $item->name,
                    'detail' => $left === 0
                        ? __('Sold out.')
                        : __('Only :count left.', ['count' => $left]),
                    'available' => $left,
                ];

                if ($left === 0) {
                    continue;
                }

                $quantity = $left;
            }

            $claimed[$item->id] = ($claimed[$item->id] ?? 0) + $quantity;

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

            // Priced from the current menu row, never from what the app sent,
            // at this branch's own price when it has one (restaurant ops,
            // item 4). Never below zero: a large negative option used to make
            // the whole order negative, then a server error (audit G-173).
            $price = BranchMenus::price($item, $setting);
            $unit = max(0, $price + $modifierTotal);
            $lineTotal = $unit * $quantity;
            $subtotal += $lineTotal;

            $fingerprint[] = [
                $item->public_id,
                $price,
                array_map(fn (MenuItemModifier $m): array => [$m->public_id, $m->price_delta_centimes], $modifiers),
            ];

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
            $result = app(ComboPricer::class)->price($branch, $comboLine, $kitchenAt);

            if ($result['change'] !== null) {
                $changes[] = $result['change'];
            }

            if ($result['line'] !== null) {
                $priced[] = $result['line'];
                $subtotal += $result['line']['line_total_centimes'];

                // A combo whose price or contents change also breaks a
                // locked quote (audit G-119).
                $fingerprint[] = [
                    'combo',
                    $result['line']['combo_id'] ?? null,
                    $result['line']['unit_price_centimes'],
                    $result['line']['components'] ?? null,
                ];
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

        $dropoffCell = $pickup ? null : $this->serviceability->cellFor((float) $lat, (float) $lng);

        /*
         * Fees and tax from the rules administrators set (audit G-115). A
         * pickup has no delivery, so no delivery fee and no small-order fee.
         *
         * Every amount comes back in this order's currency (audit G-122): a
         * rule set in francs is converted at the administrators' rate, and
         * with no rate the cart is refused rather than priced in the wrong
         * money. Tax is then worked out on amounts that are all the same
         * money.
         */
        $fees = $pickup
            ? ['delivery_fee_centimes' => 0, 'small_order_fee_centimes' => 0, 'minimum_order_centimes' => null, 'rule_id' => null]
            : $this->pricing->fees($branch, $this->ringsTo($branch, (string) $dropoffCell), $subtotal, $currency);

        $deliveryFee = $fees['delivery_fee_centimes'];
        $smallOrderFee = $fees['small_order_fee_centimes'];

        /*
         * The busy-time delivery fee (tracker G-124, #59): its own line, on
         * top of the delivery fee, at peak hours or when drivers are short.
         * Priced here, so the cart, the locked quote and the order all carry
         * the amount the customer was shown.
         */
        $busy = $pickup
            ? ['busy_fee_centimes' => 0, 'driver_share_centimes' => 0, 'rule_id' => null, 'reason' => null]
            : $this->busy->surcharge($branch, $deliveryFee, $currency);
        $busyFee = $busy['busy_fee_centimes'];

        $tax = $this->pricing->tax($branch, $subtotal, $deliveryFee + $smallOrderFee + $busyFee);
        $total = $subtotal + $deliveryFee + $smallOrderFee + $busyFee + ($tax['inclusive'] ? 0 : $tax['tax_centimes']);

        if ($fees['minimum_order_centimes'] !== null && $subtotal < $fees['minimum_order_centimes']) {
            $changes[] = [
                'type' => 'below_minimum',
                'item' => __('Order total'),
                'detail' => __('This restaurant delivers orders of :amount or more.', [
                    'amount' => number_format(intdiv($fees['minimum_order_centimes'], 100), 0, ',', ' ')
                        .' '.($currency === Currency::CDF ? 'FC' : $currency->value),
                ]),
                'minimum_order_centimes' => $fees['minimum_order_centimes'],
            ];
        }

        /*
         * The whole bill the customer saw, delivery fee included (audit G-155).
         *
         * Checking only the food total let the delivery fee - which moves
         * with the address - change between the quote and the order without
         * anyone being told.
         */
        if ($clientTotalCentimes !== null && $clientTotalCentimes !== $total) {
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
            'small_order_fee_centimes' => $smallOrderFee,
            'busy_fee_centimes' => $busyFee,
            'busy_fee_driver_share_centimes' => $busy['driver_share_centimes'],
            'busy_fee_rule_id' => $busy['rule_id'],
            'busy_fee_reason' => $busy['reason'],
            'minimum_order_centimes' => $fees['minimum_order_centimes'],
            'tax' => $tax,
            'tax_centimes' => $tax['tax_centimes'],
            // Named so nothing downstream can present this as a road-distance
            // fare. It is hexagon rings, and it is a demo placeholder.
            'delivery_fee_basis' => 'h3_grid_rings_demo_placeholder',
            'total_centimes' => $total,
            'changes' => $changes,
            'fulfilment' => $pickup ? self::PICKUP : self::DELIVERY,
            'menu_hash' => hash('sha256', (string) json_encode([$branch->id, $fingerprint])),
            'dropoff_cell' => $dropoffCell,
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
     * How far the customer is from the branch, in hexagon rings.
     *
     * This is H3 ring distance - how many cells lie between the branch and
     * the customer. It is not road distance, not travel time, and not a quote
     * from a routing provider: it ignores the river, one-way streets and
     * traffic. Fee rules price by it until a routing provider is connected.
     */
    private function ringsTo(Branch $branch, string $dropoffCell): int
    {
        return app(H3Index::class)->gridDistance($branch->h3_cell, $dropoffCell);
    }
}
