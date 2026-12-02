<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A customer's favourite restaurants (audit G-103), kept with the account so
 * they survive a restart and follow the customer to a new phone.
 */
final class FavouriteController extends Controller
{
    use ResolvesCustomer;

    /** The restaurants' ids, newest first. */
    public function index(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        $ids = DB::table('customer_favourites')
            ->join('restaurants', 'restaurants.id', '=', 'customer_favourites.restaurant_id')
            ->where('customer_favourites.customer_id', $customer->id)
            ->whereNull('restaurants.deleted_at')
            ->orderByDesc('customer_favourites.id')
            ->pluck('restaurants.public_id');

        return ApiResponse::data($ids->values()->all());
    }

    public function store(Request $request, string $restaurant): JsonResponse
    {
        $customer = $this->customer($request);
        $model = Restaurant::where('public_id', $restaurant)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        // Saying it twice is not an error.
        DB::table('customer_favourites')->insertOrIgnore([
            'customer_id' => $customer->id,
            'restaurant_id' => $model->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ApiResponse::noContent();
    }

    public function destroy(Request $request, string $restaurant): JsonResponse
    {
        $customer = $this->customer($request);
        $model = Restaurant::where('public_id', $restaurant)->first();

        if ($model !== null) {
            DB::table('customer_favourites')
                ->where('customer_id', $customer->id)
                ->where('restaurant_id', $model->id)
                ->delete();
        }

        return ApiResponse::noContent();
    }
}
