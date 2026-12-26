<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\PhoneReveals;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Show number": a customer's or driver's full phone number, on request.
 *
 * The console's order, customer, failed-delivery and driver pages show phone
 * numbers masked. Each of these answers with the full number only for an
 * administrator who may see the page and also holds `admin.contact.reveal`,
 * and writes `contact.phone_revealed` to the audit trail (PhoneReveals).
 * POST, not GET: it writes to the audit trail, and a browser or a link
 * preview must never fetch it on its own.
 */
final class ContactRevealController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(private readonly PhoneReveals $reveals) {}

    /** The phone number of the customer who placed this order. */
    public function orderCustomer(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);
        $this->requirePermission($request, Permission::AdminContactReveal);

        $model = $this->inAdminCities(Order::query(), 'branch.city_id')->where('public_id', $order)->with('customer')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $customer = $model->customer;

        return ApiResponse::data([
            'phone' => $customer === null ? null : $this->reveals->reveal($customer, 'customer', $request->user(), $model->reference),
        ]);
    }

    /** A customer's phone number, from their page. */
    public function customer(Request $request, string $customer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);
        $this->requirePermission($request, Permission::AdminContactReveal);

        $model = Customer::query()->where('public_id', $customer)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data(['phone' => $this->reveals->reveal($model, 'customer', $request->user())]);
    }

    /** A driver's phone number, from the driver's page. */
    public function driver(Request $request, string $driver): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);
        $this->requirePermission($request, Permission::AdminContactReveal);

        $model = $this->inAdminCities(Driver::query(), 'city_id')->where('public_id', $driver)->with('user')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data(['phone' => $this->reveals->reveal($model->user, 'driver', $request->user())]);
    }

    /** A restaurant owner's phone number, from the restaurant's page ("Call owner"). */
    public function restaurantOwner(Request $request, string $restaurant): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $this->requirePermission($request, Permission::AdminContactReveal);

        $model = $this->inAdminCities(Restaurant::query(), 'city_id')->where('public_id', $restaurant)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $owner = $model->members()->where('role', 'owner')->with('user')->oldest('id')->first()?->user;

        return ApiResponse::data(['phone' => $owner === null ? null : $this->reveals->reveal($owner, 'restaurant_owner', $request->user())]);
    }
}
