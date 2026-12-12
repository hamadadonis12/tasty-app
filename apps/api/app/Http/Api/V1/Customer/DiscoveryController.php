<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Cities\CityDirectory;
use App\Application\Customers\CatalogueCache;
use App\Application\Customers\ServiceabilityService;
use App\Application\Menus\BranchMenus;
use App\Application\Menus\MenuImages;
use App\Application\Menus\MenuSchedule;
use App\Application\Promotions\OfferPricing;
use App\Application\Restaurants\BranchState;
use App\Application\Restaurants\RestaurantImages;
use App\Application\Restaurants\StorefrontFees;
use App\Application\Restaurants\StorefrontOffers;
use App\Domain\Menus\Availability;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\BranchSpecialDay;
use App\Models\Cuisine;
use App\Models\Menu;
use App\Models\MenuCategory;
use App\Models\MenuCombo;
use App\Models\MenuItem;
use App\Models\Offer;
use App\Models\Restaurant;
use App\Support\SearchText;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Browsing, for guests and signed-in customers alike.
 *
 * Deliberately open: a guest must be able to reach Home, pick a temporary
 * location and see what can reach them without an account. Nothing here
 * returns anything private, and coverage is still decided server-side.
 */
final class DiscoveryController extends Controller
{
    public function __construct(
        private readonly ServiceabilityService $serviceability,
        private readonly CatalogueCache $cache,
    ) {}

    /**
     * Can we deliver here at all?
     */
    public function check(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request);

        return ApiResponse::data(
            $this->serviceability->check($validated['lat'], $validated['lng'])
        );
    }

    /**
     * Restaurants that can reach this point.
     */
    public function restaurants(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request);
        $cell = $this->serviceability->cellFor($validated['lat'], $validated['lng']);

        // Keyed on the cell, not the point: everything in this answer -
        // coverage, ranking, the grid ETA - is decided per cell, so every
        // customer in the same hexagon gets the same list.
        return ApiResponse::data($this->cache->remember(
            "restaurants:{$cell}",
            CatalogueCache::LISTING_SECONDS,
            fn (): array => $this->restaurantsPayload($validated['lat'], $validated['lng'], $cell),
        ));
    }

    /**
     * Search restaurants and dishes that can reach this point (audit CA-32).
     *
     * The app only searched what it had already downloaded, so a dish in a
     * menu the customer had not opened was never found.
     *
     * With `item` (a dish id) instead of `q`, it answers where that one dish
     * is sold within reach: a marketing message that links to a dish opens
     * it at a branch that can deliver it (close-out, marketing inbox).
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request) + $request->validate([
            'q' => ['required_without:item', 'nullable', 'string', 'min:2', 'max:60'],
            'item' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $item = isset($validated['item']) ? (string) $validated['item'] : null;
        // Accents, apostrophes, plurals and spaces forgiven (QA TL-045).
        $words = $item === null ? SearchText::words((string) $validated['q']) : [];

        /*
         * The branches that reach this point, as plain values: restaurant id
         * => [branch id, branch public id, restaurant public id, name,
         * orderable, words it is known by].
         *
         * @var array<int, array{branch_id: int, branch: string, restaurant: string, name: string, orderable: bool, known_as: string}> $reach
         */
        $reach = [];
        // Only punctuation typed: nothing to look for, so nothing is in reach.
        $branches = $words === [] && $item === null ? [] : $this->serviceability->serviceableBranches($validated['lat'], $validated['lng']);
        foreach ($branches as $row) {
            $branch = $row['branch'];
            $restaurant = $branch->getRelationValue('restaurant');
            if (! $restaurant instanceof Restaurant) {
                continue;
            }
            $reach[(int) $restaurant->getKey()] = [
                'branch_id' => (int) $branch->getKey(),
                'branch' => (string) $branch->getAttribute('public_id'),
                'restaurant' => (string) $restaurant->getAttribute('public_id'),
                'name' => (string) $restaurant->getAttribute('name'),
                'orderable' => (bool) data_get($row, 'orderable', false),
                'known_as' => '',
            ];
        }

        // A restaurant is found by its name and by its cuisines and tags, in
        // both languages and by code: "shawarma", "desserts", "late night"
        // (QA TL-024, TL-044).
        if ($reach !== [] && $item === null) {
            Restaurant::query()->whereIn('id', array_keys($reach))->with(['cuisines', 'tags'])->get()
                ->each(function (Restaurant $restaurant) use (&$reach): void {
                    $labels = [];
                    foreach ([...$restaurant->cuisines->where('active', true), ...$restaurant->tags->where('active', true)] as $entry) {
                        $labels[] = $entry->getAttribute('code').' '.$entry->getAttribute('name_en').' '.$entry->getAttribute('name_fr');
                    }
                    $reach[(int) $restaurant->getKey()]['known_as'] = implode(' ', $labels);
                });
        }

        $restaurants = [];
        foreach ($reach as $r) {
            if ($item === null && count($restaurants) < 20 && SearchText::matches($r['name'].' '.$r['known_as'], $words)) {
                $restaurants[] = ['id' => $r['restaurant'], 'branch_id' => $r['branch'], 'name' => $r['name'], 'orderable' => $r['orderable']];
            }
        }

        $dishes = [];
        if ($reach !== []) {
            $items = MenuItem::query()
                ->join('menu_categories', 'menu_categories.id', '=', 'menu_items.menu_category_id')
                ->whereIn('menu_categories.restaurant_id', array_keys($reach))
                // On a menu the branch in reach sells (restaurant ops, item 4).
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('branch_menus')
                    ->join('menus', 'menus.id', '=', 'branch_menus.menu_id')
                    ->whereColumn('branch_menus.menu_id', 'menu_categories.menu_id')
                    ->whereNull('menus.deleted_at')
                    ->whereIn('branch_menus.branch_id', array_column($reach, 'branch_id')))
                // The dish's name, description, section ("Crepes") and
                // marks ("spicy", "vegetarian"), compared in plain form.
                ->when($item !== null, fn ($q) => $q->where('menu_items.public_id', $item))
                ->when($item === null, fn ($q) => $q->where(function ($q) use ($words): void {
                    $text = SearchText::compactSql("menu_items.name || ' ' || coalesce(menu_items.description, '') || ' ' || menu_categories.name || ' ' || coalesce(menu_items.dietary::text, '')");
                    foreach ($words as $word) {
                        // Letters and digits only, by construction.
                        $q->whereRaw("{$text} like ?", ['%'.$word.'%']);
                    }
                }))
                ->orderBy('menu_items.name')
                ->limit(40)
                ->get(['menu_items.id', 'menu_items.public_id', 'menu_items.name', 'menu_items.price_centimes', 'menu_categories.restaurant_id']);

            // Not where the branch has hidden it, and at the branch's own
            // price where it has one - one query for all of them.
            $settings = BranchMenuItem::whereIn('branch_id', array_column($reach, 'branch_id'))
                ->whereIn('menu_item_id', $items->pluck('id'))
                ->where(fn ($q) => $q->where('availability', Availability::Hidden->value)->orWhereNotNull('price_centimes'))
                ->get(['branch_id', 'menu_item_id', 'availability', 'price_centimes'])
                ->keyBy(fn ($s): string => $s->getAttribute('branch_id').'|'.$s->getAttribute('menu_item_id'));
            $hidden = $settings->filter(fn (BranchMenuItem $s): bool => $s->availability === Availability::Hidden)->all();

            foreach ($items as $item) {
                $r = $reach[(int) $item->getAttribute('restaurant_id')] ?? null;
                if ($r === null || isset($hidden[$r['branch_id'].'|'.$item->getKey()]) || count($dishes) >= 20) {
                    continue;
                }
                $dishes[] = [
                    'id' => (string) $item->getAttribute('public_id'),
                    'name' => (string) $item->getAttribute('name'),
                    'price_centimes' => BranchMenus::price($item, $settings->get($r['branch_id'].'|'.$item->getKey())),
                    'restaurant_id' => $r['restaurant'],
                    'branch_id' => $r['branch'],
                    'restaurant' => $r['name'],
                ];
            }
        }

        return ApiResponse::data(['restaurants' => $restaurants, 'dishes' => $dishes]);
    }

    private function restaurantsPayload(float $lat, float $lng, string $cell): array
    {
        $results = $this->serviceability->serviceableBranches($lat, $lng);

        // Cuisines, tags, district and ratings from the database, not the
        // app's demo catalogue (audit G-111). One query each for the page.
        (new EloquentCollection($results->pluck('branch')->all()))->load(['restaurant.cuisines', 'restaurant.tags', 'district']);
        $city = app(CityDirectory::class)->forCell($cell);
        // One query for every branch's advertised codes (Deals).
        $offers = app(StorefrontOffers::class)->forBranches($results->pluck('branch')->all());

        return [
            'h3_cell' => $cell,
            'city' => CataloguePresenter::city($city),
            'restaurants' => $results->map(fn (array $row): array => CataloguePresenter::storefront($this->restaurantOf($row['branch']), $row['branch']) + [
                'id' => $row['branch']->restaurant->public_id,
                'branch_id' => $row['branch']->public_id,
                'name' => $row['branch']->restaurant->name,
                'branch' => $row['branch']->name,
                'slug' => $row['branch']->restaurant->slug,
                'description' => $row['branch']->restaurant->description,
                'address' => $row['branch']->address,
                'is_open' => $row['is_open'],
                'next_opening_at' => $row['next_opening_at'],
                // One state for the labels on cards, the restaurant page and
                // dish pages: open, busy, paused, closed, closed_today or
                // unavailable, with when it reopens and the extra wait.
                'state' => $row['state'],
                // Coverage, opening hours and restaurant status, already
                // combined - the app renders this rather than deciding it.
                'orderable' => $row['orderable'],
                'promoted' => $row['promoted'],
                'eta' => $row['eta'],
            ] + $this->deliveryAndOffers($row['branch'], $cell, $offers))->values()->all(),
        ];
    }

    /**
     * Restaurants with something on: an advertised discount code, free
     * delivery to this point, or an Explore promotion (customer app "Deals").
     *
     * The same storefronts as `restaurants`, from the same cached answer,
     * best deal first: the biggest saving, then free delivery, then the
     * promoted ones, then those that can take an order now.
     */
    public function offers(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request);
        $cell = $this->serviceability->cellFor($validated['lat'], $validated['lng']);

        $payload = $this->cache->remember(
            "restaurants:{$cell}",
            CatalogueCache::LISTING_SECONDS,
            fn (): array => $this->restaurantsPayload($validated['lat'], $validated['lng'], $cell),
        );

        $deals = array_values(array_filter(
            (array) ($payload['restaurants'] ?? []),
            fn (array $r): bool => ($r['offers'] ?? []) !== [] || ($r['free_delivery'] ?? false) || ($r['promoted'] ?? false),
        ));

        usort($deals, fn (array $a, array $b): int => [
            (int) ($b['offers'][0]['saving_bps'] ?? 0),
            (bool) ($b['free_delivery'] ?? false),
            (bool) ($b['promoted'] ?? false),
            (bool) ($b['orderable'] ?? false),
            (string) $a['name'],
        ] <=> [
            (int) ($a['offers'][0]['saving_bps'] ?? 0),
            (bool) ($a['free_delivery'] ?? false),
            (bool) ($a['promoted'] ?? false),
            (bool) ($a['orderable'] ?? false),
            (string) $b['name'],
        ]);

        return ApiResponse::data([
            'h3_cell' => $cell,
            'restaurants' => $deals,
        ]);
    }

    /**
     * The delivery fee to this cell, the minimum order and the small-order
     * threshold (plan F3, R2), and the advertised codes (Deals), for one
     * restaurant row.
     *
     * @param  array<int, list<array<string, mixed>>>  $offers
     * @return array{delivery_fee_centimes: ?int, free_delivery: bool, minimum_order_centimes: ?int, small_order_threshold_centimes: ?int, small_order_fee_centimes: ?int, offers: list<array<string, mixed>>}
     */
    private function deliveryAndOffers(Branch $branch, string $cell, array $offers): array
    {
        $fees = app(StorefrontFees::class)->forDropoff($branch, $cell);

        return [
            'delivery_fee_centimes' => $fees['delivery_fee_centimes'],
            'free_delivery' => $fees['delivery_fee_centimes'] === 0,
            'minimum_order_centimes' => $fees['minimum_order_centimes'],
            'small_order_threshold_centimes' => $fees['small_order_threshold_centimes'],
            'small_order_fee_centimes' => $fees['small_order_fee_centimes'],
            'offers' => $offers[(int) $branch->getKey()] ?? [],
        ];
    }

    /**
     * The menu for one branch, as it stands for this customer's location.
     */
    public function menu(Request $request, string $branch): JsonResponse
    {
        $validated = $this->coordinates($request);

        $model = Branch::where('public_id', $branch)
            ->with(['restaurant', 'deliveryZone'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        /*
         * Coverage is re-checked here, not assumed from the listing.
         *
         * A customer can hold a link, change location, and come back - and the
         * menu must not quietly become orderable from an address the branch
         * cannot reach.
         */
        if (! $this->serviceability->branchCovers($model, $validated['lat'], $validated['lng'])) {
            throw DomainException::of(ErrorCode::BranchNotAccessible, [
                'hint' => 'out_of_coverage',
            ], __('This restaurant does not deliver to the selected address.'));
        }

        // Coverage above is per customer and never cached; the menu below is
        // per branch and is.
        $payload = $this->cache->remember(
            "menu:{$model->id}",
            CatalogueCache::MENU_SECONDS,
            fn (): array => $this->menuPayload($model),
        );

        // The branch's state is worked out on every request, outside the
        // cache: opening time and the end of a pause change it with no
        // write to bump the cache (customer app audit P0 item 1).
        $this->addBranchState($payload, $model);

        // The restaurant's offers usable now (restaurant portal, "Offers"),
        // outside the cache: happy hours start and end with no write.
        $timezone = (string) ($model->getAttribute('timezone') ?: 'Africa/Kinshasa');
        $payload['offers'] = app(OfferPricing::class)->visibleAt($model)
            ->map(fn (Offer $o): array => DealsController::deal($o, $model, $timezone))->values()->all();

        return ApiResponse::data($payload);
    }

    private function addBranchState(mixed &$payload, Branch $model): void
    {
        if (is_array($payload) && is_array($payload['branch'] ?? null)) {
            $payload['branch']['state'] = app(BranchState::class)->describe($model);
            // The same for collecting it yourself, which may keep other
            // hours (restaurant ops, item 1).
            $payload['branch']['pickup_state'] = app(BranchState::class)->describe($model, channel: 'pickup');
            // What the restaurant page shows before checkout (QA TL-029).
            // Outside the cache too: an owner changing the hours or a fee
            // rule writes nothing that would empty it.
            $payload['branch'] += $this->storefrontInfo($model);
        }

        if (is_array($payload) && is_array($payload['restaurant'] ?? null)) {
            $model->restaurant->loadMissing('cuisines');
            $payload['restaurant']['cuisines'] = $model->restaurant->cuisines->where('active', true)
                ->map(fn (Cuisine $c): array => CataloguePresenter::listEntry($c))->values()->all();
        }
    }

    /**
     * Phone, opening hours, time zone, minimum order and the lowest delivery
     * fee of a branch (QA TL-029).
     *
     * @return array<string, mixed>
     */
    private function storefrontInfo(Branch $model): array
    {
        $timezone = (string) ($model->getAttribute('timezone') ?: app(CityDirectory::class)->timezone((int) $model->getAttribute('city_id')));
        $fees = app(StorefrontFees::class)->for($model);

        $phone = trim((string) $model->getAttribute('public_phone'));

        return [
            // Only the number the restaurant chose to show customers.
            'phone' => $phone === '' ? null : $phone,
            // ISO days (Monday = 1), on the branch's own clock; a day may
            // have several services.
            'opening_hours' => $this->hoursFor($model, BranchHour::ALL),
            // Hours of their own for delivery or pickup; empty means the
            // same as opening_hours (restaurant ops, item 1).
            'delivery_hours' => $this->hoursFor($model, BranchHour::DELIVERY),
            'pickup_hours' => $this->hoursFor($model, BranchHour::PICKUP),
            // Dates in the next two weeks with other hours, or closed.
            'special_days' => $model->specialDays()
                ->whereBetween('date', [now()->setTimezone($timezone)->toDateString(), now()->setTimezone($timezone)->addDays(14)->toDateString()])
                ->orderBy('date')->orderBy('opens_at')->get()
                ->map(fn (BranchSpecialDay $d): array => [
                    'date' => $d->date->toDateString(),
                    'channel' => (string) $d->getAttribute('channel'),
                    'closed' => (bool) $d->getAttribute('closed'),
                    'opens' => $d->getAttribute('opens_at') === null ? null : substr((string) $d->getAttribute('opens_at'), 0, 5),
                    'closes' => $d->getAttribute('closes_at') === null ? null : substr((string) $d->getAttribute('closes_at'), 0, 5),
                    'note' => $d->getAttribute('note'),
                ])->values()->all(),
            'timezone' => $timezone,
            'minimum_order_centimes' => $fees['minimum_order_centimes'],
            'delivery_fee_from_centimes' => $fees['delivery_fee_from_centimes'],
        ];
    }

    /** @return list<array{day: int, opens: string, closes: string}> */
    private function hoursFor(Branch $model, string $channel): array
    {
        return $model->hours()->where('channel', $channel)->orderBy('weekday')->orderBy('opens_at')->get()
            ->map(fn (BranchHour $h): array => [
                'day' => (int) $h->weekday + 1,
                'opens' => substr((string) $h->opens_at, 0, 5),
                'closes' => substr((string) $h->closes_at, 0, 5),
            ])->values()->all();
    }

    private function menuPayload(Branch $model): array
    {
        // The menus this branch sells, in its order (restaurant ops, item 4).
        $menus = app(BranchMenus::class);
        $menuIds = $menus->menuIds($model);
        $categories = $menus->categories($model)
            ->with([
                'windows',
                'menu.windows',
                'items.windows',
                'items.photos',
                'items.modifierGroups.modifiers',
                'items.branchSettings' => fn ($q) => $q->where('branch_id', $model->id),
            ])
            ->get();

        return [
            'restaurant' => [
                'id' => $model->restaurant->public_id,
                'name' => $model->restaurant->name,
                'description' => $model->restaurant->description,
                // Cover photo (the branch's own when it has one) and logo,
                // for the restaurant page header.
            ] + RestaurantImages::present($model->restaurant, $model),
            'branch' => [
                'id' => $model->public_id,
                'name' => $model->name,
                'address' => $model->address,
                // Busy mode adds to it (audit G-131).
                'preparation_minutes' => $model->effectivePreparationMinutes(),
                'busy' => $model->isBusy(),
                // Every price on this menu is in this currency (audit G-40).
                'currency' => (string) ($model->getAttribute('currency') ?? 'CDF'),
            ],
            // Meal deals at one bundle price (audit G-125).
            'combos' => MenuCombo::where('restaurant_id', $model->restaurant_id)
                ->where('active', true)
                ->with('components.item.category')
                ->orderBy('position')
                ->get()
                // Only where every dish in it is on this branch's menus.
                ->filter(fn (MenuCombo $c): bool => $c->components->every(
                    fn ($component): bool => in_array((int) $component->item?->category?->getAttribute('menu_id'), $menuIds, true),
                ))
                ->map(fn (MenuCombo $c): array => CataloguePresenter::combo($c))
                ->values()->all(),
            'categories' => $categories->map(fn (MenuCategory $c): array => [
                'id' => $c->public_id,
                'name' => $c->name,
                // Its own serving times, or its menu's (a breakfast menu).
                'serving_times' => MenuSchedule::present($c->getRelationValue('windows')->isNotEmpty()
                    ? $c->getRelationValue('windows')
                    : ($c->getRelationValue('menu') instanceof Menu ? $c->getRelationValue('menu')->windows : collect())),
                'menu_id' => $c->getRelationValue('menu') instanceof Menu ? $c->getRelationValue('menu')->public_id : null,
                'items' => $c->items
                    // Hidden items are absent entirely; an out-of-stock item is
                    // shown and marked, because a regular who came for it
                    // should learn it is sold out rather than that it never
                    // existed.
                    ->filter(function ($item) use ($model): bool {
                        $setting = $item->branchSettings->firstWhere('branch_id', $model->id);

                        return $setting === null
                            || $setting->availability->isVisibleToCustomers();
                    })
                    ->map(function ($item) use ($model, $c): array {
                        $setting = $item->branchSettings->firstWhere('branch_id', $model->id);
                        $item->setRelation('category', $c);

                        return CataloguePresenter::itemDetails($item, $model) + [
                            'id' => $item->public_id,
                            'name' => $item->name,
                            // The handle the app hangs bundled artwork on. A
                            // stable identifier, because a display name gets
                            // edited and translated and the picture would
                            // silently disappear with it.
                            'asset_key' => $item->asset_key,
                            'description' => $item->description,
                            // This branch's price (restaurant ops, item 4).
                            'price_centimes' => BranchMenus::price($item, $setting),
                            'image_url' => MenuImages::url($item->image_path),
                            // Smaller copies: a square for lists, a medium one for the dish page (null before they existed).
                            'image_variants' => MenuImages::variantUrls($item),
                            // Not served at this hour counts as unavailable
                            // (audit G-125); serving_times says when it is.
                            'available' => ($setting === null ? true : $setting->isOrderable())
                                && app(MenuSchedule::class)->isServedNow($item, $model),
                            'availability' => ($setting->availability ?? Availability::Available)->value,
                            'out_of_stock_until' => $setting?->out_of_stock_until?->toIso8601String(),
                            // In stock but not served at this hour: when it
                            // next is, so the app says "Available from 07:00"
                            // rather than "Sold out" (customer app audit P0
                            // item 3). Null when it is served now, or sold out.
                            'available_from' => ($setting === null || $setting->isOrderable())
                                ? app(MenuSchedule::class)->nextServedAt($item, $model)?->toIso8601String()
                                : null,
                            'modifier_groups' => $item->modifierGroups->map(fn ($g): array => [
                                'id' => $g->public_id,
                                'name' => $g->name,
                                'required' => $g->required,
                                'min_select' => $g->min_select,
                                'max_select' => $g->max_select,
                                'modifiers' => $g->modifiers->map(fn ($m): array => [
                                    'id' => $m->public_id,
                                    'name' => $m->name,
                                    'price_delta_centimes' => $m->price_delta_centimes,
                                ])->values()->all(),
                            ])->values()->all(),
                        ];
                    })->values()->all(),
            ])->values()->all(),
        ];
    }

    private function restaurantOf(Branch $branch): Restaurant
    {
        $restaurant = $branch->getRelationValue('restaurant');

        return $restaurant instanceof Restaurant ? $restaurant : Restaurant::withTrashed()->findOrFail($branch->restaurant_id);
    }

    /**
     * @return array{lat: float, lng: float}
     *
     * Cast at the boundary. Query-string values arrive as strings, and under
     * strict_types every service below would reject them - as a 500 rather
     * than as the validation error it looks like.
     */
    private function coordinates(Request $request): array
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return ['lat' => (float) $validated['lat'], 'lng' => (float) $validated['lng']];
    }
}
