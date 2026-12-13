<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Restaurants\ImageVariants;
use App\Application\Restaurants\RestaurantImages;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A restaurant's cover photo and logo, and a branch's own cover, set from
 * the console (owner request, like HungerStation): for a restaurant that
 * sent its pictures by email, or to replace one that should not be there.
 * The same checks and the same audit entry as the owner's upload.
 */
final class RestaurantImageController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(private readonly RestaurantImages $images) {}

    public function show(Request $request, string $restaurant): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);

        return ApiResponse::data(self::payload($this->restaurant($restaurant)));
    }

    /** @param 'cover'|'logo' $kind */
    public function store(Request $request, string $restaurant, string $kind): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $request->validate(['image' => ImageVariants::UPLOAD_RULES]);
        $model = $this->restaurant($restaurant);

        $this->images->set($model, $kind, $request->file('image'), $request->user());

        return ApiResponse::data(self::payload($model->refresh()));
    }

    /** @param 'cover'|'logo' $kind */
    public function destroy(Request $request, string $restaurant, string $kind): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $model = $this->restaurant($restaurant);

        $this->images->remove($model, $kind, $request->user());

        return ApiResponse::data(self::payload($model->refresh()));
    }

    public function storeBranchCover(Request $request, string $branch): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $request->validate(['image' => ImageVariants::UPLOAD_RULES]);
        $model = $this->branch($branch);

        $this->images->set($model, 'cover', $request->file('image'), $request->user());

        return ApiResponse::data(['id' => $model->public_id] + RestaurantImages::branchOwn($model->refresh()));
    }

    public function destroyBranchCover(Request $request, string $branch): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $model = $this->branch($branch);

        $this->images->remove($model, 'cover', $request->user());

        return ApiResponse::data(['id' => $model->public_id] + RestaurantImages::branchOwn($model->refresh()));
    }

    /** @return array<string, mixed> */
    private static function payload(Restaurant $restaurant): array
    {
        return ['id' => $restaurant->public_id] + RestaurantImages::present($restaurant) + [
            'branches' => Branch::where('restaurant_id', $restaurant->getKey())->orderBy('name')->get()
                ->map(fn (Branch $b): array => ['id' => $b->public_id, 'name' => $b->name] + RestaurantImages::branchOwn($b))
                ->values()->all(),
            'limits' => [
                'cover' => ImageVariants::SHAPES['cover'],
                'logo' => ImageVariants::SHAPES['logo'],
                'max_kilobytes' => 5120,
            ],
        ];
    }

    private function restaurant(string $publicId): Restaurant
    {
        // A restaurant elsewhere is "not found" to an administrator limited
        // to cities (tracker B1; security review).
        return $this->inAdminCities(Restaurant::query(), 'city_id')->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function branch(string $publicId): Branch
    {
        return $this->inAdminCities(Branch::query(), 'city_id')->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
