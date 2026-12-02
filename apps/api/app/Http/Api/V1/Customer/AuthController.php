<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\AccountDeletion;
use App\Application\Customers\CustomerAuthService;
use App\Application\Customers\LoyaltyLedger;
use App\Http\Api\V1\Resources\CustomerResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AuthController extends Controller
{
    use ResolvesCustomer;

    public function __construct(private readonly CustomerAuthService $auth) {}

    public function requestLoginCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
        ]);

        return ApiResponse::data(
            $this->auth->requestLoginCode($validated['phone'], $request->ip())
        );
    }

    public function verifyLoginCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'code' => ['required', 'string', 'max:12'],
            'device_name' => ['required', 'string', 'max:120'],
        ]);

        $result = $this->auth->verifyLoginCode(
            $validated['phone'],
            $validated['code'],
            $validated['device_name'],
        );

        return ApiResponse::data([
            'customer' => CustomerResource::make($result['customer']),
            'token' => $result['token'],
        ]);
    }

    public function beginSignup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['required', 'string', 'max:24'],

            // The address is optional at this point: a customer may register
            // from checkout with a temporary location they have not saved.
            'address' => ['nullable', 'array'],
            'address.label' => ['nullable', Rule::in(['Home', 'Work', 'Other'])],
            'address.address' => ['required_with:address', 'string', 'max:255'],
            'address.commune' => ['nullable', 'string', 'max:120'],
            'address.neighbourhood' => ['nullable', 'string', 'max:120'],
            'address.building' => ['nullable', 'string', 'max:120'],
            'address.unit' => ['nullable', 'string', 'max:60'],
            'address.floor' => ['nullable', 'string', 'max:30'],
            'address.landmark' => ['nullable', 'string', 'max:255'],
            'address.instructions' => ['nullable', 'string', 'max:500'],
            // Coordinates are required with an address: text alone cannot
            // decide coverage, dispatch or tracking.
            'address.lat' => ['required_with:address', 'numeric', 'between:-90,90'],
            'address.lng' => ['required_with:address', 'numeric', 'between:-180,180'],
        ]);

        return ApiResponse::data(
            $this->auth->beginSignup($validated, $request->ip()),
            status: 201,
        );
    }

    public function verifySignup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'code' => ['required', 'string', 'max:12'],
            'device_name' => ['required', 'string', 'max:120'],
            // Returned by the sign-up request. Ties the code to the details
            // this person typed, so a stranger restarting the sign-up for
            // the same number cannot have it create *their* account (G-168).
            'registration_id' => ['required', 'uuid'],
        ]);

        $result = $this->auth->verifySignup(
            $validated['phone'],
            $validated['code'],
            $validated['device_name'],
            $validated['registration_id'],
        );

        return ApiResponse::data([
            'customer' => CustomerResource::make($result['customer']),
            'token' => $result['token'],
            'address' => $result['address'] === null
                ? null
                : CustomerResource::address($result['address']),
        ], status: 201);
    }

    /**
     * The call the app makes on launch to restore a session.
     */
    public function me(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        return ApiResponse::data([
            'customer' => CustomerResource::make(
                $customer->load('defaultAddress'),
                app(LoyaltyLedger::class)->balanceFor($customer),
            ),
            'addresses' => $customer->addresses()->orderByDesc('is_default')->get()
                ->map(fn ($a) => CustomerResource::address($a))->values()->all(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        // Only this device's token. Signing out on a phone should not sign the
        // customer out of a tablet they left at home.
        $request->user()?->currentAccessToken()?->delete();

        return ApiResponse::noContent();
    }

    /**
     * Delete my account.
     *
     * Asks for `confirm: true` so a stray request cannot do it; the app puts
     * that behind its own confirmation. Refused with ORDER_ALREADY_ACTIVE
     * while an order is on its way.
     */
    public function destroy(Request $request, AccountDeletion $deletion): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'accepted']]);

        $deletion->delete($this->customer($request), $request->user());

        return ApiResponse::noContent();
    }
}
