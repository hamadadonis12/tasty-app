<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Public;

use App\Application\Restaurants\RestaurantOnboarding;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Put my restaurant on TastyLife" - the public application form (audit G-120).
 *
 * Open to anyone and rate-limited. It creates nothing but an application:
 * no account, no restaurant, until an administrator approves it. The answer
 * is the same whether the email has applied before or not, so the form
 * cannot be used to learn who has.
 */
final class RestaurantApplicationController extends Controller
{
    public function store(Request $request, RestaurantOnboarding $onboarding): JsonResponse
    {
        $validated = $request->validate([
            'restaurant_name' => ['required', 'string', 'min:2', 'max:120'],
            'contact_name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['required', 'string', 'min:6', 'max:32', 'regex:/^[0-9 +().-]+$/'],
            'city' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
            'cuisine' => ['nullable', 'string', 'max:120'],
            'branch_count' => ['nullable', 'integer', 'min:1', 'max:500'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $onboarding->apply($validated, $request->ip());

        return ApiResponse::data([
            'received' => true,
            // The same answer for a first and a second application, so the
            // form cannot tell anyone who has applied; it does say that a
            // second one is added to the first (staging report, finding 8).
            'message' => __('Thank you. Our team will review your application and contact you by email. If this email address has already applied, we have added these details to that application.'),
        ], status: 202);
    }
}
