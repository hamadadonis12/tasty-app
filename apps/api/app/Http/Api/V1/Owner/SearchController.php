<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\MenuItem;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The restaurant portal's top-bar search (portal redesign, Dec 2026):
 * orders by reference or customer name, and dishes by name, for the branch
 * on screen (or every branch the person may see). Only what the person's
 * permissions already show elsewhere.
 */
final class SearchController extends Controller
{
    use ResolvesOwnerBranch;

    public function __invoke(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate(['q' => ['required', 'string', 'max:80']]);
        $q = trim($validated['q']);
        if (mb_strlen($q) < 2) {
            return ApiResponse::data(['orders' => [], 'dishes' => []]);
        }
        $user = $this->user($request);
        $branchIds = $branch === 'all'
            ? app(RestaurantAccess::class)->branchIdsFor($user)
            : [(int) $this->branchFor($request, $branch)->getKey()];
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $orders = ! $user->hasPermissionTo(Permission::OwnerOrderView->value) ? collect() : Order::query()
            ->whereIn('branch_id', $branchIds)
            ->where(fn ($w) => $w->where('reference', 'ilike', $like)->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', $like)))
            ->with('customer:id,name')->orderByDesc('id')->limit(8)->get();

        $restaurantIds = Branch::query()->whereIn('id', $branchIds)->pluck('restaurant_id')->unique()->all();
        $dishes = ! $user->hasPermissionTo(Permission::OwnerMenuManage->value) ? collect() : MenuItem::query()
            ->whereHas('category', fn ($c) => $c->whereIn('restaurant_id', $restaurantIds))
            ->where('name', 'ilike', $like)->with('category:id,name')->orderBy('name')->limit(8)->get();

        return ApiResponse::data([
            'orders' => $orders->map(fn (Order $o): array => [
                'id' => $o->public_id,
                'reference' => $o->reference,
                'customer' => $o->customer?->name,
                'status' => $o->status->value,
                'placed_at' => $o->placed_at?->toIso8601String(),
            ])->values()->all(),
            'dishes' => $dishes->map(fn (MenuItem $m): array => [
                'id' => $m->public_id,
                'name' => $m->name,
                'category' => $m->category?->name,
            ])->values()->all(),
        ]);
    }
}
