<?php

declare(strict_types=1);

namespace App\Http\Api\V1\System;

use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Is this version of the app still allowed?" - asked by the app at launch.
 *
 * update_required stops the app at a screen that sends the person to the
 * store; update_available may show a gentle prompt. Public, because an app
 * too old to sign in still has to be told to update.
 */
final class AppVersionController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'app' => ['required', Rule::in(['customer', 'driver'])],
            'version' => ['required', 'string', 'regex:/^\d+\.\d+\.\d+$/'],
        ]);

        $limits = config("app_versions.{$validated['app']}");

        return ApiResponse::data([
            'minimum' => $limits['minimum'],
            'latest' => $limits['latest'],
            'update_required' => version_compare($validated['version'], $limits['minimum'], '<'),
            'update_available' => version_compare($validated['version'], $limits['latest'], '<'),
        ]);
    }
}
