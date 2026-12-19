<?php

declare(strict_types=1);

namespace App\Application\Promotions;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Application\Customers\CatalogueCache;
use App\Application\Customers\ServiceabilityService;
use App\Application\Restaurants\ImageVariants;
use App\Application\Restaurants\RestaurantImages;
use App\Domain\Promotions\AdPlacement;
use App\Domain\Promotions\AdTargetType;
use App\Models\AdBanner;
use App\Models\Branch;
use App\Models\Cuisine;
use App\Models\DeliveryZoneCell;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\Localized;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Promoted banners ("ads") in the customer app (owner request, like
 * HungerStation): the carousel at the top of Home and the "Picked for you"
 * row of restaurants, each marked "Ad".
 *
 * Administrators create them in the console (permission admin.ads.manage);
 * every change is audited. The app asks for the banners that apply where the
 * customer is: switched on, inside their dates, in the customer's city or
 * zone when the banner is limited to some, and - for a restaurant or a dish
 * - only when that restaurant actually delivers there, so a tap never opens
 * a shop that answers "we don't deliver to you".
 *
 * Seen and tapped are counted per banner per day, and nothing else is kept:
 * no customer, no phone, no address. The same viewer seeing the same banner
 * again that day is not counted twice, so a carousel going round does not
 * inflate the figure.
 */
final class AdBanners
{
    /** The screens of the app a banner may open (AdTargetType::AppLink). */
    public const APP_PATHS = ['/rewards', '/orders', '/favourites', '/search', '/explore', '/help'];

    /** Most banners shown per placement: more is noise, not reach. */
    public const MAX_PER_PLACEMENT = 10;

    /** Most events one request may carry. */
    public const MAX_EVENTS = 50;

    private const CACHE_SECONDS = 60;

    public function __construct(
        private readonly ImageVariants $images,
        private readonly AuditLogger $audit,
        private readonly CatalogueCache $cache,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  columns of ad_banners
     * @param  list<int>  $cityIds
     * @param  list<int>  $zoneIds
     */
    public function create(array $attributes, array $cityIds, array $zoneIds, ?UploadedFile $image, User $actor): AdBanner
    {
        $variants = $image === null ? null : $this->images->store($image, 'banner', 'banners');

        try {
            $banner = DB::transaction(function () use ($attributes, $cityIds, $zoneIds, $variants, $actor): AdBanner {
                $banner = AdBanner::create($attributes + [
                    'image_path' => $variants[0]['path'] ?? null,
                    'image_variants' => $variants,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
                $banner->cities()->sync($cityIds);
                $banner->zones()->sync($zoneIds);

                $this->audit->record('ad_banner.created', $banner, $actor, null, null, $this->snapshot($banner));

                return $banner;
            });
        } catch (\Throwable $e) {
            // Nothing points at the files any more.
            $this->images->delete($variants);
            throw $e;
        }

        $this->cache->bump();

        return $banner;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>|null  $cityIds  null: unchanged
     * @param  list<int>|null  $zoneIds  null: unchanged
     */
    public function update(AdBanner $banner, array $attributes, ?array $cityIds, ?array $zoneIds, User $actor): AdBanner
    {
        DB::transaction(function () use ($banner, $attributes, $cityIds, $zoneIds, $actor): void {
            $before = $this->snapshot($banner);
            $banner->fill($attributes + ['updated_by' => $actor->id])->save();
            if ($cityIds !== null) {
                $banner->cities()->sync($cityIds);
            }
            if ($zoneIds !== null) {
                $banner->zones()->sync($zoneIds);
            }
            $banner->unsetRelation('cities')->unsetRelation('zones');

            $action = array_keys($attributes) === ['active']
                ? ($attributes['active'] ? 'ad_banner.resumed' : 'ad_banner.paused')
                : 'ad_banner.updated';
            $this->audit->record($action, $banner, $actor, null, $before, $this->snapshot($banner));
        });

        $this->cache->bump();

        return $banner;
    }

    public function replaceImage(AdBanner $banner, UploadedFile $image, User $actor): AdBanner
    {
        $variants = $this->images->store($image, 'banner', 'banners');
        $previous = $banner->getAttribute('image_variants');

        $banner->forceFill([
            'image_path' => $variants[0]['path'] ?? null,
            'image_variants' => $variants,
            'updated_by' => $actor->id,
        ])->save();
        $this->images->delete(is_array($previous) ? $previous : null);

        $this->audit->record('ad_banner.image_replaced', $banner, $actor, null, ['had_image' => $previous !== null], ['had_image' => true]);
        $this->cache->bump();

        return $banner;
    }

    public function delete(AdBanner $banner, User $actor): void
    {
        $snapshot = $this->snapshot($banner);
        $variants = $banner->getAttribute('image_variants');

        // The audit entry outlives the row: it names the banner by id and title.
        $this->audit->record('ad_banner.deleted', $banner, $actor, null, $snapshot, null);
        $banner->delete();
        $this->images->delete(is_array($variants) ? $variants : null);
        $this->cache->bump();
    }

    /**
     * The banners for a point, by placement, in display order.
     *
     * Cached per H3 cell for a minute (everything here is decided per cell),
     * and emptied by any change to a banner or to the catalogue.
     *
     * @return array{home_carousel: list<array<string, mixed>>, picked_for_you: list<array<string, mixed>>, order_tracking: list<array<string, mixed>>}
     */
    public function forPoint(float $lat, float $lng): array
    {
        $serviceability = app(ServiceabilityService::class);
        $cell = $serviceability->cellFor($lat, $lng);

        return $this->cache->remember("ads:{$cell}", self::CACHE_SECONDS, function () use ($serviceability, $lat, $lng, $cell): array {
            $cityId = (int) app(CityDirectory::class)->forCell($cell)->getKey();
            $zoneIds = DeliveryZoneCell::where('h3_cell', $cell)->pluck('delivery_zone_id')->map(fn ($id): int => (int) $id)->all();

            $banners = AdBanner::query()
                ->where('active', true)
                ->where('starts_at', '<=', now())
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                // Everywhere, or this city.
                ->where(fn ($q) => $q->whereDoesntHave('cities')->orWhereHas('cities', fn ($c) => $c->whereKey($cityId)))
                // Everywhere in the city, or one of the zones this point is in.
                ->where(fn ($q) => $q->whereDoesntHave('zones')->orWhereHas('zones', fn ($z) => $z->whereIn('delivery_zones.id', $zoneIds)))
                ->with(['targetRestaurant.cuisines', 'targetItem', 'targetCuisine'])
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            // Restaurant and dish banners only where that restaurant delivers.
            $reach = [];
            if ($banners->contains(fn (AdBanner $b): bool => $b->getAttribute('target_restaurant_id') !== null)) {
                foreach ($serviceability->serviceableBranches($lat, $lng) as $row) {
                    $reach[(int) $row['branch']->restaurant_id] ??= ['branch' => $row['branch'], 'orderable' => $row['orderable']];
                }
            }

            $out = ['home_carousel' => [], 'picked_for_you' => [], 'order_tracking' => []];
            foreach ($banners as $banner) {
                $payload = $this->publicPayload($banner, $reach);
                $key = $banner->placement->value;
                if ($payload !== null && count($out[$key]) < self::MAX_PER_PLACEMENT) {
                    $out[$key][] = $payload;
                }
            }

            return $out;
        });
    }

    /**
     * Count what the app saw and tapped.
     *
     * @param  list<array{banner_id: string, kind: string}>  $events
     * @param  string  $viewer  who is looking, for "not twice the same day": the account, or the address for a guest; kept only as a short-lived cache key
     * @return int how many were counted
     */
    public function record(array $events, string $viewer): int
    {
        $ids = AdBanner::whereIn('public_id', array_values(array_unique(array_column($events, 'banner_id'))))
            ->pluck('id', 'public_id');

        $today = now()->toDateString();
        $viewerKey = substr(hash('sha256', $viewer), 0, 24);
        $counts = [];

        foreach ($events as $event) {
            $id = $ids[$event['banner_id']] ?? null;
            if ($id === null) {
                continue;
            }

            // Seen: once per viewer per banner per day. Tapped: a second tap
            // within ten seconds is the same tap.
            $fresh = $event['kind'] === 'impression'
                ? Cache::add("ad-seen:{$id}:{$viewerKey}:{$today}", 1, now()->endOfDay())
                : Cache::add("ad-tap:{$id}:{$viewerKey}", 1, 10);
            if (! $fresh) {
                continue;
            }

            $counts[$id] ??= ['impressions' => 0, 'taps' => 0];
            $counts[$id][$event['kind'] === 'impression' ? 'impressions' : 'taps']++;
        }

        if ($counts === []) {
            return 0;
        }

        $rows = [];
        foreach ($counts as $id => $c) {
            $rows[] = ['ad_banner_id' => $id, 'day' => $today, 'impressions' => $c['impressions'], 'taps' => $c['taps']];
        }

        DB::table('ad_banner_daily_stats')->upsert($rows, ['ad_banner_id', 'day'], [
            'impressions' => DB::raw('ad_banner_daily_stats.impressions + excluded.impressions'),
            'taps' => DB::raw('ad_banner_daily_stats.taps + excluded.taps'),
        ]);

        return array_sum(array_map(fn (array $c): int => $c['impressions'] + $c['taps'], $counts));
    }

    /**
     * Seen and tapped, in total and per day.
     *
     * @param  list<int>  $bannerIds
     * @return array<int, array{impressions: int, taps: int}>
     */
    public function totals(array $bannerIds): array
    {
        if ($bannerIds === []) {
            return [];
        }

        return DB::table('ad_banner_daily_stats')
            ->whereIn('ad_banner_id', $bannerIds)
            ->groupBy('ad_banner_id')
            ->get(['ad_banner_id', DB::raw('sum(impressions) as impressions'), DB::raw('sum(taps) as taps')])
            ->mapWithKeys(fn ($r): array => [(int) $r->ad_banner_id => ['impressions' => (int) $r->impressions, 'taps' => (int) $r->taps]])
            ->all();
    }

    /** @return list<array{day: string, impressions: int, taps: int}> */
    public function daily(AdBanner $banner, int $days = 30): array
    {
        return DB::table('ad_banner_daily_stats')
            ->where('ad_banner_id', $banner->getKey())
            ->where('day', '>=', now()->subDays($days - 1)->toDateString())
            ->orderBy('day')
            ->get(['day', 'impressions', 'taps'])
            ->map(fn ($r): array => ['day' => substr((string) $r->day, 0, 10), 'impressions' => (int) $r->impressions, 'taps' => (int) $r->taps])
            ->values()->all();
    }

    /**
     * One banner as the app gets it, or null when it cannot be shown here.
     *
     * @param  array<int, array{branch: Branch, orderable: bool}>  $reach
     * @return array<string, mixed>|null
     */
    private function publicPayload(AdBanner $banner, array $reach): ?array
    {
        $image = ImageVariants::present(is_array($banner->getAttribute('image_variants')) ? $banner->getAttribute('image_variants') : null);
        $target = ['type' => $banner->target_type->value];
        $restaurant = null;

        switch ($banner->target_type) {
            case AdTargetType::Restaurant:
            case AdTargetType::Dish:
                $model = $banner->getRelationValue('targetRestaurant');
                $where = $reach[(int) $banner->getAttribute('target_restaurant_id')] ?? null;
                if (! $model instanceof Restaurant || $where === null) {
                    return null;
                }
                $branch = $where['branch'];
                $target['restaurant_id'] = $model->public_id;
                $target['branch_id'] = $branch->public_id;
                if ($banner->target_type === AdTargetType::Dish) {
                    $item = $banner->getRelationValue('targetItem');
                    if ($item === null) {
                        return null;
                    }
                    $target['item_id'] = $item->getAttribute('public_id');
                    $target['item_name'] = $item->getAttribute('name');
                }
                $restaurant = [
                    'id' => $model->public_id,
                    'branch_id' => $branch->public_id,
                    'name' => $model->name,
                    'orderable' => $where['orderable'],
                    'cuisines' => $model->getRelationValue('cuisines')->where('active', true)
                        ->map(fn (Cuisine $c): array => ['code' => (string) $c->getAttribute('code'), 'name' => Localized::pick($c, 'name')])->values()->all(),
                ] + RestaurantImages::present($model, $branch);
                break;
            case AdTargetType::Cuisine:
                $cuisine = $banner->getRelationValue('targetCuisine');
                if (! $cuisine instanceof Cuisine || ! $cuisine->getAttribute('active')) {
                    return null;
                }
                $target['cuisine_code'] = (string) $cuisine->getAttribute('code');
                $target['cuisine_name'] = Localized::pick($cuisine, 'name');
                break;
            case AdTargetType::PromoCode:
                $target['promo_code'] = (string) $banner->getAttribute('target_promo_code');
                break;
            case AdTargetType::AppLink:
                $target['app_path'] = (string) $banner->getAttribute('target_app_path');
                break;
        }

        // A carousel banner needs a picture; a "Picked for you" card falls
        // back to the restaurant's cover.
        if ($image['url'] === null && $banner->placement === AdPlacement::HomeCarousel) {
            return null;
        }

        return [
            'id' => $banner->public_id,
            'title' => $banner->title,
            'placement' => $banner->placement->value,
            'position' => $banner->position,
            'image_url' => $image['url'],
            'image_sizes' => $image['sizes'],
            'target' => $target,
            'restaurant' => $restaurant,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(AdBanner $banner): array
    {
        return [
            'title' => $banner->title,
            'placement' => $banner->placement->value,
            'target_type' => $banner->target_type->value,
            'target_restaurant_id' => $banner->getAttribute('target_restaurant_id'),
            'target_menu_item_id' => $banner->getAttribute('target_menu_item_id'),
            'target_cuisine_id' => $banner->getAttribute('target_cuisine_id'),
            'target_promo_code' => $banner->getAttribute('target_promo_code'),
            'target_app_path' => $banner->getAttribute('target_app_path'),
            'starts_at' => $banner->starts_at->toIso8601String(),
            'ends_at' => $banner->ends_at?->toIso8601String(),
            'position' => $banner->position,
            'active' => $banner->active,
            'city_ids' => $banner->cities()->pluck('cities.id')->all(),
            'zone_ids' => $banner->zones()->pluck('delivery_zones.id')->all(),
        ];
    }
}
