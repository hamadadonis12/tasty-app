<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\RestaurantAccess;
use App\Http\Api\V1\Resources\BranchResource;
use App\Http\Api\V1\Resources\RestaurantResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class RestaurantController extends Controller
{
    public function __construct(private readonly RestaurantAccess $access) {}

    /**
     * Everything the branch selector needs in one call.
     *
     * Only the caller's own restaurants, and within each only the branches
     * they are scoped to - a staff member assigned to Gombe does not learn
     * that Limete exists.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $visibleBranchIds = $this->access->branchesFor($user)->pluck('id');

        $restaurants = $this->access->restaurantsFor($user)->map(
            fn ($restaurant) => RestaurantResource::make(
                $restaurant,
                $restaurant->branches->whereIn('id', $visibleBranchIds)
            )
        );

        return ApiResponse::data($restaurants->values()->all());
    }

    public function showBranch(Request $request, string $branch): JsonResponse
    {
        $model = Branch::where('public_id', $branch)->first();

        /*
         * 404 rather than 403 when the branch is not the caller's.
         *
         * A 403 would confirm that the id names a real branch, which turns this
         * endpoint into an existence oracle a competitor could walk. "Does not
         * exist" and "not yours" have to look identical from outside.
         */
        if ($model === null || Gate::denies('view', $model)) {
            throw new ModelNotFoundException;
        }

        return ApiResponse::data(BranchResource::make($model));
    }
}
