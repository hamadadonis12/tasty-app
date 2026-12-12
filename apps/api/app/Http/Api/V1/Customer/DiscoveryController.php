<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Cities\CityDirectory;
use App\Application\Customers\CatalogueCache;
use App\Application\Customers\ServiceabilityService;
use App\Application\Menus\MenuImages;
use App\Application\Menus\MenuSchedule;
use App\Application\Promotions\RestaurantOffers;
use App\Application\Ratings\RestaurantReviews;
use App\Application\Restaurants\BranchState;
use App\Application\Restaurants\StorefrontFees;
use App\Domain\Menus\Availability;
use App\Domain\Menus\PopularDishes;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Cuisine;
use App\Models\MenuCategory;
use App\Models\MenuCombo;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Support\SearchText;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Browsing, for guests and signed-in customers alike.
 *
 * Deliberately open: a guest must be able to reach Home, pick a temporary
 * location and see what can reach them without an account. Nothing here
 * returns anything private, and coverage is still decided server-side.
 */
final class DiscoveryController extends Controller
{
    /** Dishes in a menu's "Popular" section (plan R4). */
    private const POPULAR_COUNT = 6;

    /** How long a branch's order ranking is kept. */
    private const POPULAR_SECONDS = 3600;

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
     *
     * Each row carries what delivery to this point costs, priced as
     * `cart/validate` prices it for an address here (same fee rule, same
     * distance), so the fee on the row is the one checkout charges:
     * `delivery_fee_centimes` (the quote's delivery fee; a busy-time fee is
     * a separate checkout line while it applies), `free_delivery_over_centimes`
     * (null: no fee rule makes delivery free above an amount today) and
     * `small_order_threshold_centimes` (below this subtotal a small-order fee
     * is added; null when none applies). Each is null when it cannot be
     * priced. `logo_url` and `cover_url` are https links, or null.
     *
     * `offers` lists what the restaurant takes off (plan F4), best for
     * everyone first, at most five, empty when it has none: each
     * `{label, kind, conditions}`, with `label` short enough for the row
     * ("20% off"), `kind` `percent_off` or `amount_off`, and `conditions`
     * the sentences behind it (the code to type at checkout, the minimum
     * order, the cap, the end date). Worded in the request's language.
     */
    public function restaurants(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request);
        $cell = $this->serviceability->cellFor($validated['lat'], $validated['lng']);

        // Keyed on the cell, not the point: everything in this answer -
        // coverage, ranking, the grid ETA - is decided per cell, so every
        // customer in the same hexagon gets the same list.
        $payload = $this->cache->remember(
            "restaurants:{$cell}",
            CatalogueCache::LISTING_SECONDS,
            fn (): array => $this->restaurantsPayload($validated['lat'], $validated['lng'], $cell),
        );

        return ApiResponse::data($this->withOffers($payload));
    }

    /**
     * The offers of each row (plan F4), outside the cache: a discount code
     * switched off or used up writes nothing that would empty it, and must
     * stop being offered at once.
     */
    private function withOffers(mixed $payload): mixed
    {
        if (! is_array($payload) || ! is_array($payload['restaurants'] ?? null) || $payload['restaurants'] === []) {
            return $payload;
        }

        $branches = Branch::query()
            ->whereIn('public_id', array_column($payload['restaurants'], 'branch_id'))
            ->get(['id', 'public_id', 'restaurant_id', 'city_id', 'currency', 'timezone']);
        $offers = app(RestaurantOffers::class)->forBranches($branches);
        $byPublicId = $branches->mapWithKeys(fn (Branch $b): array => [(string) $b->public_id => $offers[(int) $b->getKey()] ?? []])->all();

        foreach ($payload['restaurants'] as $i => $row) {
            $payload['restaurants'][$i]['offers'] = $byPublicId[(string) ($row['branch_id'] ?? '')] ?? [];
        }

        return $payload;
    }

    /**
     * A restaurant's ratings, for its Reviews tab (plan R6).
     *
     * `average` (null when nobody has rated) and `count` are the same
     * figures as the restaurant row. `comments` are the 20 newest written
     * ones, newest first: `author` is a first name and an initial, as
     * "Amani K.", or null when the customer gave no usable name; `score`
     * is 1 to 5; `created_at` is when it was written. Ratings hidden by
     * moderation neither count nor show. No ids, phone numbers or full
     * names.
     */
    public function ratings(string $restaurant, RestaurantReviews $reviews): JsonResponse
    {
        $model = Restaurant::query()
            ->where('public_id', $restaurant)
            ->where('status', RestaurantStatus::Active->value)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data($reviews->for($model));
    }

    /**
     * Search restaurants and dishes that can reach this point (audit CA-32).
     *
     * The app only searched what it had already downloaded, so a dish in a
     * menu the customer had not opened was never found.
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $this->coordinates($request) + $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:60'],
        ]);

        // Accents, apostrophes, plurals and spaces forgiven (QA TL-045).
        $words = SearchText::words((string) $validated['q']);

        /*
         * The branches that reach this point, as plain values: restaurant id
         * => [branch id, branch public id, restaurant public id, name,
         * orderable, words it is known by].
         *
         * @var array<int, array{branch_id: int, branch: string, restaurant: string, name: string, orderable: bool, known_as: string}> $reach
         */
        $reach = [];
        // Only punctuation typed: nothing to look for, so nothing is in reach.
        $branches = $words === [] ? [] : $this->serviceability->serviceableBranches($validated['lat'], $validated['lng']);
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
        if ($reach !== []) {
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
            if (count($restaurants) < 20 && SearchText::matches($r['name'].' '.$r['known_as'], $words)) {
                $restaurants[] = ['id' => $r['restaurant'], 'branch_id' => $r['branch'], 'name' => $r['name'], 'orderable' => $r['orderable']];
            }
        }

        $dishes = [];
        if ($reach !== []) {
            $items = MenuItem::query()
                ->join('menu_categories', 'menu_categories.id', '=', 'menu_items.menu_category_id')
                ->whereIn('menu_categories.restaurant_id', array_keys($reach))
                // The dish's name, description, section ("Crepes") and
                // marks ("spicy", "vegetarian"), compared in plain form.
                ->where(function ($q) use ($words): void {
                    $text = SearchText::compactSql("menu_items.name || ' ' || coalesce(menu_items.description, '') || ' ' || menu_categories.name || ' ' || coalesce(menu_items.dietary::text, '')");
                    foreach ($words as $word) {
                        // Letters and digits only, by construction.
                        $q->whereRaw("{$text} like ?", ['%'.$word.'%']);
                    }
                })
                ->orderBy('menu_items.name')
                ->limit(40)
                ->get(['menu_items.id', 'menu_items.public_id', 'menu_items.name', 'menu_items.price_centimes', 'menu_categories.restaurant_id']);

            // Not where the branch has hidden it - one query for all of them.
            $hidden = BranchMenuItem::whereIn('branch_id', array_column($reach, 'branch_id'))
                ->whereIn('menu_item_id', $items->pluck('id'))
                ->where('availability', Availability::Hidden->value)
                ->get(['branch_id', 'menu_item_id'])
                ->map(fn ($s): string => $s->getAttribute('branch_id').'|'.$s->getAttribute('menu_item_id'))
                ->flip()
                ->all();

            foreach ($items as $item) {
                $r = $reach[(int) $item->getAttribute('restaurant_id')] ?? null;
                if ($r === null || isset($hidden[$r['branch_id'].'|'.$item->getKey()]) || count($dishes) >= 20) {
                    continue;
                }
                $dishes[] = [
                    'id' => (string) $item->getAttribute('public_id'),
                    'name' => (string) $item->getAttribute('name'),
                    'price_centimes' => (int) $item->getAttribute('price_centimes'),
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

        // What delivery here costs from each branch, as checkout prices it
        // (plan F3). Cached with the list: a fee rule change empties it.
        $fees = app(StorefrontFees::class)->toCell($results->pluck('branch')->all(), $cell);

        return [
            'h3_cell' => $cell,
            'city' => CataloguePresenter::city($city),
            'restaurants' => $results->map(fn (array $row): array => CataloguePresenter::storefront($this->restaurantOf($row['branch']), $row['branch']) + ($fees[(int) $row['branch']->getKey()] ?? [
                'delivery_fee_centimes' => null,
                'free_delivery_over_centimes' => null,
                'small_order_threshold_centimes' => null,
            ]) + [
                'logo_url' => CataloguePresenter::pictureUrl($row['branch']->restaurant->getAttribute('logo_path')),
                'cover_url' => CataloguePresenter::pictureUrl($row['branch']->restaurant->getAttribute('cover_path')),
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
            ])->values()->all(),
        ];
    }

    /**
     * The menu for one branch, as it stands for this customer's location.
     *
     * `branch` carries what delivery to this point costs, priced as the
     * restaurant list and `cart/validate` price it: `delivery_fee_centimes`,
     * `free_delivery_over_centimes` and `small_order_threshold_centimes`
     * (see the restaurant list). `popular_item_ids` lists up to six dishes of
     * this menu, most ordered here over the last 30 days first, that can be
     * ordered now; empty with no history. `restaurant.offers` lists what
     * the restaurant takes off, as on the restaurant list (plan F4).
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
        $this->addBranchState($payload, $model, $this->serviceability->cellFor($validated['lat'], $validated['lng']));

        return ApiResponse::data($payload);
    }

    private function addBranchState(mixed &$payload, Branch $model, string $cell): void
    {
        if (is_array($payload) && is_array($payload['branch'] ?? null)) {
            $payload['branch']['state'] = app(BranchState::class)->describe($model);
            // What the restaurant page shows before checkout (QA TL-029).
            // Outside the cache too: an owner changing the hours or a fee
            // rule writes nothing that would empty it.
            $payload['branch'] += $this->storefrontInfo($model);
            // Delivery to this customer's point, as the restaurant list and
            // checkout price it (plan F3, R2, R5).
            $payload['branch'] += app(StorefrontFees::class)->toCell([$model], $cell)[(int) $model->getKey()];
        }

        if (is_array($payload) && is_array($payload['restaurant'] ?? null)) {
            $model->restaurant->loadMissing('cuisines');
            $payload['restaurant']['cuisines'] = $model->restaurant->cuisines->where('active', true)
                ->map(fn (Cuisine $c): array => CataloguePresenter::listEntry($c))->values()->all();
            // What the restaurant takes off (plan F4), as on its row: live,
            // so outside the cache too.
            $payload['restaurant']['offers'] = app(RestaurantOffers::class)->forBranches([$model])[(int) $model->getKey()] ?? [];
        }
    }

    /**
     * Phone, opening hours, time zone, minimum order and the lowest delivery
     * fee of a branch (QA TL-029).
     *
     * @return array{phone: ?string, opening_hours: list<array{day: int, opens: string, closes: string}>, timezone: string, minimum_order_centimes: ?int, delivery_fee_from_centimes: ?int}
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
            'opening_hours' => $model->hours()->orderBy('weekday')->orderBy('opens_at')->get()
                ->map(fn (BranchHour $h): array => [
                    'day' => (int) $h->weekday + 1,
                    'opens' => substr((string) $h->opens_at, 0, 5),
                    'closes' => substr((string) $h->closes_at, 0, 5),
                ])->values()->all(),
            'timezone' => $timezone,
            'minimum_order_centimes' => $fees['minimum_order_centimes'],
            'delivery_fee_from_centimes' => $fees['delivery_fee_from_centimes'],
        ];
    }

    private function menuPayload(Branch $model): array
    {
        $categories = MenuCategory::where('restaurant_id', $model->restaurant_id)
            ->with([
                'windows',
                'items.windows',
                'items.photos',
                'items.modifierGroups.modifiers',
                'items.branchSettings' => fn ($q) => $q->where('branch_id', $model->id),
            ])
            ->orderBy('position')
            ->get();

        $payload = [
            'restaurant' => [
                'id' => $model->restaurant->public_id,
                'name' => $model->restaurant->name,
                'description' => $model->restaurant->description,
                // https links, or null (plan §6).
                'logo_url' => CataloguePresenter::pictureUrl($model->restaurant->getAttribute('logo_path')),
                'cover_url' => CataloguePresenter::pictureUrl($model->restaurant->getAttribute('cover_path')),
            ],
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
                ->with('components.item')
                ->orderBy('position')
                ->get()
                ->map(fn (MenuCombo $c): array => CataloguePresenter::combo($c))
                ->values()->all(),
            'categories' => $categories->map(fn (MenuCategory $c): array => [
                'id' => $c->public_id,
                'name' => $c->name,
                'serving_times' => MenuSchedule::present($c->getRelationValue('windows')),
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
                            'price_centimes' => $item->price_centimes,
                            'image_url' => MenuImages::url($item->image_path),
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

        $payload['popular_item_ids'] = $this->popularItemIds($model, $categories, $payload['categories']);

        return $payload;
    }

    /**
     * The "Popular" section (plan R4): up to six of the branch's most
     * ordered dishes over the last 30 days that are on this menu and can be
     * ordered now, most ordered first, as menu item ids. Empty with no
     * order history.
     *
     * The ranking comes from the orders (Ordering's data, asked through
     * PopularDishes) and is kept for an hour; which of those dishes are
     * available is read from this menu, so a sold-out dish drops out with
     * the menu's own cache.
     *
     * @param  EloquentCollection<int, MenuCategory>  $categories
     * @param  list<array<string, mixed>>  $shown  the categories as this menu shows them
     * @return list<string>
     */
    private function popularItemIds(Branch $model, EloquentCollection $categories, array $shown): array
    {
        $ranked = Cache::remember(
            "menu:popular:{$model->id}",
            self::POPULAR_SECONDS,
            fn (): array => app(PopularDishes::class)->mostOrdered((int) $model->id, now()->subDays(30), 30),
        );

        $publicIds = [];
        foreach ($categories as $category) {
            foreach ($category->items as $item) {
                $publicIds[(int) $item->getKey()] = (string) $item->public_id;
            }
        }

        $available = [];
        foreach ($shown as $category) {
            foreach ($category['items'] as $item) {
                if ($item['available'] === true) {
                    $available[(string) $item['id']] = true;
                }
            }
        }

        $popular = [];
        foreach ($ranked as $id) {
            $publicId = $publicIds[(int) $id] ?? null;

            if ($publicId !== null && isset($available[$publicId]) && ! in_array($publicId, $popular, true)) {
                $popular[] = $publicId;
            }

            if (count($popular) === self::POPULAR_COUNT) {
                break;
            }
        }

        return $popular;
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
