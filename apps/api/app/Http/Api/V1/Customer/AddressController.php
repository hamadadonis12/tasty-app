<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\CustomerAuthService;
use App\Http\Api\V1\Resources\CustomerResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AddressController extends Controller
{
    use ResolvesCustomer;

    public function __construct(private readonly CustomerAuthService $auth) {}

    public function index(Request $request): JsonResponse
    {
        $addresses = $this->customer($request)->addresses()
            ->orderByDesc('is_default')->orderBy('label')->get();

        return ApiResponse::data(
            $addresses->map(fn ($a) => CustomerResource::address($a))->values()->all()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->rules($request);

        $address = $this->auth->createAddress(
            $this->customer($request),
            $validated,
            makeDefault: $request->boolean('is_default'),
        );

        return ApiResponse::data(CustomerResource::address($address), status: 201);
    }

    public function update(Request $request, string $address): JsonResponse
    {
        $validated = $this->rules($request, partial: true);
        $model = $this->ownAddress($request, $address);

        // Named fields only: customer_id and h3_cell are not assignable, so an
        // address cannot be moved to another account or made to claim a cell
        // it is not in.
        $model->forceFill($validated)->save();

        return ApiResponse::data(CustomerResource::address($model->fresh()));
    }

    public function destroy(Request $request, string $address): JsonResponse
    {
        $customer = $this->customer($request);
        $model = $this->ownAddress($request, $address);

        $model->delete();

        // Promote another address rather than leaving the account with a
        // dangling default that nothing points at.
        if ($customer->default_address_id === $model->id) {
            $next = $customer->addresses()->first();

            $customer->forceFill(['default_address_id' => $next?->id])->save();

            if ($next !== null) {
                $this->auth->makeDefault($customer, $next);
            }
        }

        return ApiResponse::noContent();
    }

    public function makeDefault(Request $request, string $address): JsonResponse
    {
        $customer = $this->customer($request);
        $model = $this->ownAddress($request, $address);

        $this->auth->makeDefault($customer, $model);

        return ApiResponse::data(CustomerResource::address($model->fresh()));
    }

    private function rules(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'label' => ['nullable', Rule::in(['Home', 'Work', 'Other'])],
            'address' => [$required, 'string', 'max:255'],
            'commune' => ['nullable', 'string', 'max:120'],
            'neighbourhood' => ['nullable', 'string', 'max:120'],
            'building' => ['nullable', 'string', 'max:120'],
            'unit' => ['nullable', 'string', 'max:60'],
            'floor' => ['nullable', 'string', 'max:30'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'instructions' => ['nullable', 'string', 'max:500'],
            // Required, because coverage, dispatch and tracking are all decided
            // from coordinates. Address text alone finds nobody.
            'lat' => [$required, 'numeric', 'between:-90,90'],
            'lng' => [$required, 'numeric', 'between:-180,180'],
        ]);
    }
}
