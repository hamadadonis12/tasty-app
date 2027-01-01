<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Application\Ratings\OrderRatings;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\City;
use App\Models\Cuisine;
use App\Models\District;
use App\Models\OrderRating;
use App\Models\Restaurant;
use App\Models\Tag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A restaurant's storefront details: the cuisines and tags it is listed
 * under, each branch's district, and what customers said (audit G-111).
 *
 * The lists themselves belong to administrators; an owner chooses from them.
 */
final class ProfileController extends Controller
{
    use ResolvesOwnerBranch;

    public const MAX_CUISINES = 3;

    public const MAX_TAGS = 6;

    public function show(Request $request, string $restaurant): JsonResponse
    {
        $model = $this->restaurantFor($request, $restaurant)->load(['cuisines', 'tags', 'city']);

        return ApiResponse::data($this->payload($model, $this->visibleBranchIds($request, $model)));
    }

    public function update(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate([
            'cuisines' => ['present', 'array', 'max:'.self::MAX_CUISINES],
            'cuisines.*' => ['string', 'distinct', Rule::exists('cuisines', 'code')->where('active', true)],
            'tags' => ['present', 'array', 'max:'.self::MAX_TAGS],
            'tags.*' => ['string', 'distinct', Rule::exists('tags', 'code')->where('active', true)],
        ], [
            // Plain sentences (staging report, S14).
            'cuisines.max' => __('Choose at most :max cuisines.'),
            'tags.max' => __('Choose at most :max tags.'),
            'cuisines.*.exists' => __('One of the cuisines chosen is no longer offered. Reload the page and choose again.'),
            'tags.*.exists' => __('One of the tags chosen is no longer offered. Reload the page and choose again.'),
        ]);

        $model = $this->restaurantFor($request, $restaurant);
        $this->requireMenuPermission($request);

        $before = ['cuisines' => $model->cuisines()->pluck('code')->all(), 'tags' => $model->tags()->pluck('code')->all()];
        $model->cuisines()->sync(Cuisine::whereIn('code', $validated['cuisines'])->pluck('id')->all());
        $model->tags()->sync(Tag::whereIn('code', $validated['tags'])->pluck('id')->all());

        app(AuditLogger::class)->record('restaurant.listing_updated', $model, $request->user(), null, $before, [
            'cuisines' => $validated['cuisines'], 'tags' => $validated['tags'],
        ]);
        app(CatalogueCache::class)->bump();

        return ApiResponse::data($this->payload($model->load(['cuisines', 'tags', 'city']), $this->visibleBranchIds($request, $model)));
    }

    /**
     * How the customer app shows the restaurant while closed or busy (owner
     * request): `closed` is `banner` (a message at the top) or `greyed` (the
     * page greyed with a message); `busy` is `banner` or `badge` (a small
     * badge by the name).
     */
    public function setStatusLook(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate([
            'closed' => ['required', 'string', Rule::in(Restaurant::CLOSED_LOOKS)],
            'busy' => ['required', 'string', Rule::in(Restaurant::BUSY_LOOKS)],
        ]);

        $model = $this->restaurantFor($request, $restaurant);
        $this->requireMenuPermission($request);

        $before = $model->statusLook();
        $model->forceFill(['closed_look' => $validated['closed'], 'busy_look' => $validated['busy']])->save();
        app(AuditLogger::class)->record('restaurant.status_look_set', $model, $request->user(), null, $before, $model->statusLook());
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(['id' => $model->getAttribute('public_id'), 'status_look' => $model->statusLook()]);
    }

    public function setDistrict(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate(['district_id' => ['present', 'nullable', 'uuid']]);

        $model = $this->writableBranchFor($request, $branch);
        $this->requireMenuPermission($request);

        $districtId = null;
        if ($validated['district_id'] !== null) {
            $districtId = District::where('public_id', $validated['district_id'])
                ->where('city_id', $model->getAttribute('city_id'))
                ->where('active', true)
                ->value('id') ?? throw DomainException::of(ErrorCode::ValidationFailed, [
                    'district_id' => [__("Choose a district in this branch's city.")],
                ]);
        }

        $before = $model->getAttribute('district_id');
        $model->forceFill(['district_id' => $districtId])->save();
        app(AuditLogger::class)->record('branch.district_set', $model, $request->user(), null, ['district_id' => $before], ['district_id' => $districtId]);
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(['id' => $model->public_id, 'district_id' => $validated['district_id']]);
    }

    public function ratings(Request $request, string $restaurant): JsonResponse
    {
        $model = $this->restaurantFor($request, $restaurant);
        $branchIds = $this->visibleBranchIds($request, $model);

        $ratings = OrderRating::where('restaurant_id', $model->getKey())
            ->where('status', 'published')
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->with(['order:id,reference', 'branch:id,name'])
            ->orderByDesc('id')
            ->paginate(25);

        $ratings->setCollection($ratings->getCollection()->map(fn (OrderRating $r): array => [
            'id' => $r->getAttribute('public_id'),
            'order_reference' => $r->getRelationValue('order')?->getAttribute('reference'),
            'branch' => $r->getRelationValue('branch')?->getAttribute('name'),
            'score' => (int) $r->getAttribute('restaurant_score'),
            'comment' => $r->getAttribute('comment'),
            // The quick tags the customer tapped ("Tasty", "Arrived cold"),
            // in the reader's language.
            'tags' => array_map(fn (string $code): array => ['code' => $code, 'label' => OrderRatings::tagLabel($code)],
                array_values((array) ($r->getAttribute('restaurant_tags') ?? []))),
            'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
        ]));

        return ApiResponse::paginated($ratings, meta: [
            'summary' => $this->ratingSummary($model, $branchIds),
        ]);
    }

    /**
     * The branches this caller may see, or null for the whole restaurant
     * (review L4).
     *
     * Staff kept to one branch were shown every branch's name and every
     * branch's reviews here, against the rule that "a staff member assigned
     * to Gombe does not learn that Limete exists" (Owner/RestaurantController).
     *
     * @return list<int>|null
     */
    private function visibleBranchIds(Request $request, Restaurant $restaurant): ?array
    {
        $all = Branch::where('restaurant_id', $restaurant->getKey())->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $visible = app(RestaurantAccess::class)->branchesFor($this->user($request))
            ->filter(fn (Branch $b): bool => (int) $b->getAttribute('restaurant_id') === (int) $restaurant->getKey())
            ->map(fn (Branch $b): int => (int) $b->getKey())->sort()->values()->all();

        return $visible === $all ? null : $visible;
    }

    /**
     * The rating summary over what the caller may see: the restaurant's
     * running totals, or for branch-limited staff their branches' ratings.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed>
     */
    private function ratingSummary(Restaurant $restaurant, ?array $branchIds): array
    {
        if ($branchIds === null) {
            return OrderRatings::summary((int) $restaurant->getAttribute('rating_count'), (int) $restaurant->getAttribute('rating_total'));
        }

        $published = OrderRating::where('restaurant_id', $restaurant->getKey())
            ->where('status', 'published')->whereIn('branch_id', $branchIds)->whereNotNull('restaurant_score');

        return OrderRatings::summary((int) (clone $published)->count(), (int) $published->sum('restaurant_score'));
    }

    /** @return array<string, mixed> */
    /** @param  list<int>|null  $branchIds  null: every branch */
    private function payload(Restaurant $restaurant, ?array $branchIds = null): array
    {
        $chosenCuisines = $restaurant->getRelationValue('cuisines')->pluck('code')->all();
        $chosenTags = $restaurant->getRelationValue('tags')->pluck('code')->all();
        $city = $restaurant->getRelationValue('city');
        $branches = Branch::where('restaurant_id', $restaurant->getKey())
            ->when($branchIds !== null, fn ($q) => $q->whereIn('id', $branchIds))
            ->with('district')->orderBy('name')->get();

        return [
            'id' => $restaurant->getAttribute('public_id'),
            'city' => $city instanceof City ? CataloguePresenter::city($city) : null,
            'currency' => $restaurant->getAttribute('currency'),
            'limits' => ['cuisines' => self::MAX_CUISINES, 'tags' => self::MAX_TAGS],
            'cuisines' => Cuisine::where('active', true)->orderBy('position')->get()->map(fn (Cuisine $c): array => CataloguePresenter::listEntry($c) + [
                'selected' => in_array($c->getAttribute('code'), $chosenCuisines, true),
            ])->values()->all(),
            'tags' => Tag::where('active', true)->orderBy('position')->get()->map(fn (Tag $t): array => CataloguePresenter::listEntry($t) + [
                'selected' => in_array($t->getAttribute('code'), $chosenTags, true),
            ])->values()->all(),
            'districts' => District::where('city_id', $restaurant->getAttribute('city_id'))->where('active', true)
                ->orderBy('position')->orderBy('name')->get()
                ->map(fn (District $d): array => ['id' => $d->getAttribute('public_id'), 'name' => $d->getAttribute('name')])->values()->all(),
            'branches' => $branches->map(fn (Branch $b): array => [
                'id' => $b->public_id,
                'name' => $b->name,
                'district_id' => $b->getRelationValue('district')?->getAttribute('public_id'),
                'currency' => $b->getAttribute('currency'),
            ])->values()->all(),
            'rating' => $this->ratingSummary($restaurant, $branchIds),
            'status_look' => $restaurant->statusLook(),
        ];
    }

    private function requireMenuPermission(Request $request): void
    {
        if (! $this->user($request)->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }
}
