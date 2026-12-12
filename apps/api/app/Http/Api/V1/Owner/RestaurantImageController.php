<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\ImageVariants;
use App\Application\Restaurants\RestaurantAccess;
use App\Application\Restaurants\RestaurantImages;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The restaurant's cover photo and logo, and a branch's own cover, from the
 * restaurant portal (owner request, like HungerStation).
 *
 * Owners, and staff given menu rights: the same people who may edit the
 * menu and the storefront's cuisines (ProfileController).
 */
final class RestaurantImageController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(private readonly RestaurantImages $images) {}

    public function show(Request $request, string $restaurant): JsonResponse
    {
        return ApiResponse::data(self::payload($this->restaurantFor($request, $restaurant), $this->user($request)));
    }

    /** @param 'cover'|'logo' $kind */
    public function store(Request $request, string $restaurant, string $kind): JsonResponse
    {
        $request->validate(['image' => ImageVariants::UPLOAD_RULES]);
        $model = $this->restaurantFor($request, $restaurant);
        $this->requireMenuPermission($request);

        $this->images->set($model, $kind, $request->file('image'), $this->user($request));

        return ApiResponse::data(self::payload($model->refresh(), $this->user($request)));
    }

    /** @param 'cover'|'logo' $kind */
    public function destroy(Request $request, string $restaurant, string $kind): JsonResponse
    {
        $model = $this->restaurantFor($request, $restaurant);
        $this->requireMenuPermission($request);

        $this->images->remove($model, $kind, $this->user($request));

        return ApiResponse::data(self::payload($model->refresh(), $this->user($request)));
    }

    public function storeBranchCover(Request $request, string $branch): JsonResponse
    {
        $request->validate(['image' => ImageVariants::UPLOAD_RULES]);
        $model = $this->writableBranchFor($request, $branch);
        $this->requireMenuPermission($request);

        $this->images->set($model, 'cover', $request->file('image'), $this->user($request));

        return ApiResponse::data(['id' => $model->public_id] + RestaurantImages::branchOwn($model->refresh()));
    }

    public function destroyBranchCover(Request $request, string $branch): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->requireMenuPermission($request);

        $this->images->remove($model, 'cover', $this->user($request));

        return ApiResponse::data(['id' => $model->public_id] + RestaurantImages::branchOwn($model->refresh()));
    }

    /**
     * The restaurant's pictures and each branch's own cover - only the
     * branches this person may see (review L4).
     *
     * @return array<string, mixed>
     */
    public static function payload(Restaurant $restaurant, User $user): array
    {
        $visible = app(RestaurantAccess::class)->branchesFor($user)
            ->filter(fn (Branch $b): bool => (int) $b->getAttribute('restaurant_id') === (int) $restaurant->getKey())
            ->map(fn (Branch $b): int => (int) $b->getKey())->values()->all();

        return ['id' => $restaurant->public_id] + RestaurantImages::present($restaurant) + [
            'branches' => Branch::where('restaurant_id', $restaurant->getKey())->whereIn('id', $visible)->orderBy('name')->get()
                ->map(fn (Branch $b): array => ['id' => $b->public_id, 'name' => $b->name] + RestaurantImages::branchOwn($b))
                ->values()->all(),
            'limits' => [
                'cover' => ImageVariants::SHAPES['cover'],
                'logo' => ImageVariants::SHAPES['logo'],
                'max_kilobytes' => 5120,
            ],
        ];
    }

    private function requireMenuPermission(Request $request): void
    {
        if (! $this->user($request)->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }
}
