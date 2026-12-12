<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Promotions\AdBanners;
use App\Application\Restaurants\ImageVariants;
use App\Domain\Accounts\Permission;
use App\Domain\Promotions\AdPlacement;
use App\Domain\Promotions\AdTargetType;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AdBanner;
use App\Models\City;
use App\Models\Cuisine;
use App\Models\DeliveryZone;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Support\Localized;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Promoted banners in the customer app, managed from the console (owner
 * request, like HungerStation). See AdBanners for the rules.
 *
 * Creating one is a multipart form (the picture travels with it); changing
 * one afterwards is plain JSON, and a new picture has its own endpoint.
 */
final class AdBannerController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly AdBanners $banners) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdManage);

        $validated = $request->validate([
            'placement' => ['nullable', Rule::enum(AdPlacement::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = AdBanner::query()
            ->when(isset($validated['placement']), fn ($q) => $q->where('placement', $validated['placement']))
            ->with(['targetRestaurant', 'targetItem', 'targetCuisine', 'cities', 'zones'])
            ->orderBy('placement')
            ->orderBy('position')
            ->orderByDesc('id')
            ->paginate(min((int) ($validated['per_page'] ?? 50), 100));

        $totals = $this->banners->totals($page->getCollection()->map(fn (AdBanner $b): int => (int) $b->getKey())->all());
        $page->setCollection($page->getCollection()->map(fn (AdBanner $b): array => $this->payload($b, $totals[(int) $b->getKey()] ?? null)));

        return ApiResponse::paginated($page, meta: [
            'placements' => array_map(fn (AdPlacement $p): array => ['value' => $p->value, 'label' => $p->label()], AdPlacement::cases()),
            'target_types' => array_map(fn (AdTargetType $t): array => ['value' => $t->value, 'label' => $t->label()], AdTargetType::cases()),
            'app_paths' => AdBanners::APP_PATHS,
            'image' => ImageVariants::SHAPES['banner'],
            // What the form chooses from, so managing banners needs only
            // this permission, not the city or catalogue ones.
            'cities' => City::where('active', true)->orderBy('name')->get()->map(fn (City $c): array => [
                'id' => $c->getAttribute('public_id'),
                'name' => $c->getAttribute('name'),
                'zones' => DeliveryZone::where('city_id', $c->getKey())->where('active', true)->orderBy('name')->get()
                    ->map(fn (DeliveryZone $z): array => ['id' => $z->public_id, 'name' => $z->name])->values()->all(),
            ])->values()->all(),
            'cuisines' => Cuisine::where('active', true)->orderBy('position')->get()
                ->map(fn (Cuisine $c): array => ['code' => (string) $c->getAttribute('code'), 'name' => Localized::pick($c, 'name')])->values()->all(),
            'restaurants' => Restaurant::where('status', RestaurantStatus::Active)->orderBy('name')->get(['public_id', 'name'])
                ->map(fn (Restaurant $r): array => ['id' => $r->public_id, 'name' => $r->name])->values()->all(),
        ]);
    }

    /**
     * A restaurant's dishes, for a banner that opens one.
     */
    public function dishes(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdManage);
        $validated = $request->validate(['restaurant_id' => ['required', 'uuid']]);

        $restaurant = Restaurant::where('public_id', $validated['restaurant_id'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data(MenuItem::query()
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurant->getKey()))
            ->orderBy('name')
            ->limit(500)
            ->get(['public_id', 'name'])
            ->map(fn (MenuItem $i): array => ['id' => $i->public_id, 'name' => $i->name])
            ->values()->all());
    }

    public function show(Request $request, string $banner): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdManage);
        $model = $this->find($banner);

        $totals = $this->banners->totals([(int) $model->getKey()]);

        return ApiResponse::data($this->payload($model, $totals[(int) $model->getKey()] ?? null) + [
            'daily' => $this->banners->daily($model),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdManage);

        $validated = $request->validate($this->rules(creating: true));
        [$attributes, $cityIds, $zoneIds] = $this->resolve($validated, null);

        if ($attributes['placement'] === AdPlacement::HomeCarousel->value && ! $request->hasFile('image')) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('A carousel banner needs a picture.')],
            ]);
        }

        $model = $this->banners->create($attributes, $cityIds ?? [], $zoneIds ?? [], $request->file('image'), $request->user());

        return ApiResponse::data($this->payload($model->load(['targetRestaurant', 'targetItem', 'targetCuisine', 'cities', 'zones']), null), status: 201);
    }

    public function update(Request $request, string $banner): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdManage);
        $model = $this->find($banner);

        $validated = $request->validate($this->rules(creating: false));
        [$attributes, $cityIds, $zoneIds] = $this->resolve($validated, $model);

        $placement = $attributes['placement'] ?? $model->placement->value;
        if ($placement === AdPlacement::HomeCarousel->value && $model->getAttribute('image_path') === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('A carousel banner needs a picture.')],
            ]);
        }

        $this->banners->update($model, $attributes, $cityIds, $zoneIds, $request->user());
        $totals = $this->banners->totals([(int) $model->getKey()]);

        return ApiResponse::data($this->payload($model->load(['targetRestaurant', 'targetItem', 'targetCuisine', 'cities', 'zones']), $totals[(int) $model->getKey()] ?? null));
    }

    public function replaceImage(Request $request, string $banner): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminAdManage);
        $request->validate(['image' => ImageVariants::UPLOAD_RULES]);
        $model = $this->find($banner);

        $this->banners->replaceImage($model, $request->file('image'), $request->user());
        $totals = $this->banners->totals([(int) $model->getKey()]);

        return ApiResponse::data($this->payload($model->load(['targetRestaurant', 'targetItem', 'targetCuisine', 'cities', 'zones']), $totals[(int) $model->getKey()] ?? null));
    }

    public function destroy(Request $request, string $banner): Response
    {
        $this->requirePermission($request, Permission::AdminAdManage);
        $this->banners->delete($this->find($banner), $request->user());

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'min:2', 'max:120'],
            'placement' => [$required, Rule::enum(AdPlacement::class)],
            'target_type' => [$required, Rule::enum(AdTargetType::class)],
            'target_restaurant_id' => ['nullable', 'uuid'],
            'target_item_id' => ['nullable', 'uuid'],
            'target_cuisine' => ['nullable', 'string', 'max:60'],
            // Letters, digits and dashes, as discount codes are written.
            'target_promo_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]{3,40}$/'],
            'target_app_path' => ['nullable', 'string', Rule::in(AdBanners::APP_PATHS)],
            'starts_at' => [$required, 'date'],
            'ends_at' => ['nullable', 'date'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
            'city_ids' => ['sometimes', 'array', 'max:50'],
            'city_ids.*' => ['uuid', 'distinct'],
            'zone_ids' => ['sometimes', 'array', 'max:200'],
            'zone_ids.*' => ['uuid', 'distinct'],
            'image' => $creating ? ['nullable', ...array_slice(ImageVariants::UPLOAD_RULES, 1)] : ['prohibited'],
        ];
    }

    /**
     * Turn the form into columns, checking that the target exists and fits
     * the placement.
     *
     * @param  array<string, mixed>  $v
     * @return array{0: array<string, mixed>, 1: list<int>|null, 2: list<int>|null}
     */
    private function resolve(array $v, ?AdBanner $current): array
    {
        $attributes = [];
        foreach (['title', 'placement', 'position'] as $field) {
            if (array_key_exists($field, $v)) {
                $attributes[$field] = $v[$field];
            }
        }
        if (array_key_exists('active', $v)) {
            $attributes['active'] = (bool) $v['active'];
        }

        // Dates: both checked together, against what is stored.
        if (array_key_exists('starts_at', $v)) {
            $attributes['starts_at'] = Carbon::parse((string) $v['starts_at']);
        }
        if (array_key_exists('ends_at', $v)) {
            $attributes['ends_at'] = $v['ends_at'] === null ? null : Carbon::parse((string) $v['ends_at']);
        }
        $starts = $attributes['starts_at'] ?? $current?->starts_at;
        $ends = array_key_exists('ends_at', $attributes) ? $attributes['ends_at'] : $current?->ends_at;
        if ($starts !== null && $ends !== null && ! $ends->gt($starts)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['ends_at' => [__('The end must be after the start.')]]);
        }

        // The target: re-checked whenever the type or any target field is sent.
        $targetFields = ['target_type', 'target_restaurant_id', 'target_item_id', 'target_cuisine', 'target_promo_code', 'target_app_path'];
        if ($current === null || array_intersect($targetFields, array_keys($v)) !== []) {
            $attributes += $this->target($v, $current);
        }

        $placement = $attributes['placement'] ?? $current?->placement->value;
        $type = $attributes['target_type'] ?? $current?->target_type->value;
        if ($placement === AdPlacement::PickedForYou->value && $type !== AdTargetType::Restaurant->value) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'target_type' => [__('"Picked for you" shows restaurants: choose a restaurant as the target.')],
            ]);
        }

        $cityIds = null;
        if (array_key_exists('city_ids', $v)) {
            $ids = array_values(array_unique((array) $v['city_ids']));
            $cityIds = City::whereIn('public_id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if (count($cityIds) !== count($ids)) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['city_ids' => [__('One of these cities does not exist.')]]);
            }
        }

        $zoneIds = null;
        if (array_key_exists('zone_ids', $v)) {
            $ids = array_values(array_unique((array) $v['zone_ids']));
            $zoneIds = DeliveryZone::whereIn('public_id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            if (count($zoneIds) !== count($ids)) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['zone_ids' => [__('One of these zones does not exist.')]]);
            }
        }

        return [$attributes, $cityIds, $zoneIds];
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array<string, mixed>
     */
    private function target(array $v, ?AdBanner $current): array
    {
        $type = AdTargetType::from((string) ($v['target_type'] ?? $current?->target_type->value));
        $cleared = [
            'target_type' => $type->value,
            'target_restaurant_id' => null,
            'target_menu_item_id' => null,
            'target_cuisine_id' => null,
            'target_promo_code' => null,
            'target_app_path' => null,
        ];
        $missing = fn (string $field, string $message) => DomainException::of(ErrorCode::ValidationFailed, [$field => [$message]]);

        switch ($type) {
            case AdTargetType::Restaurant:
            case AdTargetType::Dish:
                $restaurant = empty($v['target_restaurant_id']) ? null : Restaurant::where('public_id', $v['target_restaurant_id'])->first();
                if ($restaurant === null) {
                    throw $missing('target_restaurant_id', __('Choose the restaurant this banner opens.'));
                }
                $cleared['target_restaurant_id'] = $restaurant->getKey();
                if ($type === AdTargetType::Dish) {
                    $item = empty($v['target_item_id']) ? null : MenuItem::where('public_id', $v['target_item_id'])
                        ->whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurant->getKey()))
                        ->first();
                    if ($item === null) {
                        throw $missing('target_item_id', __('Choose a dish from that restaurant\'s menu.'));
                    }
                    $cleared['target_menu_item_id'] = $item->getKey();
                }
                break;
            case AdTargetType::Cuisine:
                $cuisine = empty($v['target_cuisine']) ? null : Cuisine::where('code', $v['target_cuisine'])->first();
                if ($cuisine === null) {
                    throw $missing('target_cuisine', __('Choose a cuisine from the list.'));
                }
                $cleared['target_cuisine_id'] = $cuisine->getKey();
                break;
            case AdTargetType::PromoCode:
                if (empty($v['target_promo_code'])) {
                    throw $missing('target_promo_code', __('Type the promo code this banner shows.'));
                }
                $cleared['target_promo_code'] = mb_strtoupper((string) $v['target_promo_code']);
                break;
            case AdTargetType::AppLink:
                if (empty($v['target_app_path'])) {
                    throw $missing('target_app_path', __('Choose the screen this banner opens.'));
                }
                $cleared['target_app_path'] = (string) $v['target_app_path'];
                break;
        }

        return $cleared;
    }

    private function find(string $publicId): AdBanner
    {
        return AdBanner::where('public_id', $publicId)
            ->with(['targetRestaurant', 'targetItem', 'targetCuisine', 'cities', 'zones'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /**
     * @param  array{impressions: int, taps: int}|null  $totals
     * @return array<string, mixed>
     */
    private function payload(AdBanner $banner, ?array $totals): array
    {
        $image = ImageVariants::present(is_array($banner->getAttribute('image_variants')) ? $banner->getAttribute('image_variants') : null);
        $impressions = $totals['impressions'] ?? 0;
        $taps = $totals['taps'] ?? 0;
        $restaurant = $banner->getRelationValue('targetRestaurant');
        $item = $banner->getRelationValue('targetItem');
        $cuisine = $banner->getRelationValue('targetCuisine');

        return [
            'id' => $banner->public_id,
            'title' => $banner->title,
            'placement' => $banner->placement->value,
            'placement_label' => $banner->placement->label(),
            'image_url' => $image['url'],
            'image_sizes' => $image['sizes'],
            'target' => [
                'type' => $banner->target_type->value,
                'label' => $banner->target_type->label(),
                'restaurant_id' => $restaurant?->getAttribute('public_id'),
                'restaurant_name' => $restaurant?->getAttribute('name'),
                'item_id' => $item?->getAttribute('public_id'),
                'item_name' => $item?->getAttribute('name'),
                'cuisine' => $cuisine?->getAttribute('code'),
                'promo_code' => $banner->getAttribute('target_promo_code'),
                'app_path' => $banner->getAttribute('target_app_path'),
            ],
            'cities' => $banner->getRelationValue('cities')
                ->map(fn (City $c): array => ['id' => $c->getAttribute('public_id'), 'name' => $c->getAttribute('name')])->values()->all(),
            'zones' => $banner->getRelationValue('zones')
                ->map(fn (DeliveryZone $z): array => ['id' => $z->getAttribute('public_id'), 'name' => $z->getAttribute('name')])->values()->all(),
            'starts_at' => $banner->starts_at->toIso8601String(),
            'ends_at' => $banner->ends_at?->toIso8601String(),
            'position' => $banner->position,
            'active' => $banner->active,
            // Switched on and inside its dates right now.
            'running' => $banner->isRunning(),
            'stats' => [
                'impressions' => $impressions,
                'taps' => $taps,
                // Taps per hundred views, to one decimal; null before any view.
                'tap_rate_percent' => $impressions > 0 ? round($taps * 100 / $impressions, 1) : null,
            ],
            'created_at' => $banner->getAttribute('created_at')?->toIso8601String(),
            'updated_at' => $banner->getAttribute('updated_at')?->toIso8601String(),
        ];
    }
}
