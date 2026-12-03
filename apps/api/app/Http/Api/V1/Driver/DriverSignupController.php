<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Devices\DeviceRegistry;
use App\Application\Drivers\DriverSignup;
use App\Domain\Drivers\VehicleType;
use App\Http\Api\V1\Resources\DriverResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Applying to deliver, from the driver app, without an invitation.
 */
final class DriverSignupController extends Controller
{
    public function __construct(private readonly DriverSignup $signup) {}

    public function begin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:24'],
            'email' => ['nullable', 'email', 'max:190'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'vehicle' => ['required', 'array'],
            'vehicle.type' => ['required', Rule::enum(VehicleType::class)],
            'vehicle.plate' => ['nullable', 'string', 'max:20'],
            'vehicle.model' => ['nullable', 'string', 'max:60'],
        ]);

        return ApiResponse::data($this->signup->begin($validated, $request->ip()), status: 202);
    }

    public function verify(Request $request, DeviceRegistry $devices): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'code' => ['required', 'string', 'max:12'],
            'device_name' => ['required', 'string', 'max:120'],
            // Returned by the first step; ties the code to this application.
            'application_id' => ['required', 'string', 'size:40'],
            // The phone signing up: install id, system, push token (optional).
            ...DeviceRegistry::rules(),
        ]);

        $result = $this->signup->complete($validated['phone'], $validated['code'], $validated['device_name'], $validated['application_id']);

        $user = $result['driver']->getRelationValue('user') ?? $result['driver']->user()->first();
        if ($user instanceof User) {
            $devices->recordFromRequest($request, $user, 'driver', atSignup: true);
        }

        return ApiResponse::data([
            'driver' => DriverResource::make($result['driver']),
            'token' => $result['token'],
        ], status: 201);
    }
}
