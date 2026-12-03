<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Application\Ratings\OrderRatings;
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

        return ApiResponse::data($this->payload($model));
    }

    public function update(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate([
            'cuisines' => ['present', 'array', 'max:'.self::MAX_CUISINES],
            'cuisines.*' => ['string', 'distinct', Rule::exists('cuisines', 'code')->where('active', true)],
            'tags' => ['present', 'array', 'max:'.self::MAX_TAGS],
            'tags.*' => ['string', 'distinct', Rule::exists('tags', 'code')->where('active', true)],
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

        return ApiResponse::data($this->payload($model->load(['cuisines', 'tags', 'city'])));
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

        $ratings = OrderRating::where('restaurant_id', $model->getKey())
            ->where('status', 'published')
            ->with(['order:id,reference', 'branch:id,name'])
            ->orderByDesc('id')
            ->paginate(25);

        $ratings->setCollection($ratings->getCollection()->map(fn (OrderRating $r): array => [
            'id' => $r->getAttribute('public_id'),
            'order_reference' => $r->getRelationValue('order')?->getAttribute('reference'),
            'branch' => $r->getRelationValue('branch')?->getAttribute('name'),
            'score' => (int) $r->getAttribute('restaurant_score'),
            'comment' => $r->getAttribute('comment'),
            'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
        ]));

        return ApiResponse::paginated($ratings, meta: [
            'summary' => OrderRatings::summary((int) $model->getAttribute('rating_count'), (int) $model->getAttribute('rating_total')),
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(Restaurant $restaurant): array
    {
        $chosenCuisines = $restaurant->getRelationValue('cuisines')->pluck('code')->all();
        $chosenTags = $restaurant->getRelationValue('tags')->pluck('code')->all();
        $city = $restaurant->getRelationValue('city');
        $branches = Branch::where('restaurant_id', $restaurant->getKey())->with('district')->orderBy('name')->get();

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
            'rating' => OrderRatings::summary((int) $restaurant->getAttribute('rating_count'), (int) $restaurant->getAttribute('rating_total')),
        ];
    }

    private function requireMenuPermission(Request $request): void
    {
        if (! $this->user($request)->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }
}
