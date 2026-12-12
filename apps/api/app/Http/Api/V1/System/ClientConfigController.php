<?php

declare(strict_types=1);

namespace App\Http\Api\V1\System;

use App\Application\Settings\ClientConfig;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /system/config - what the customer and driver apps read at start
 * (enterprise gaps A8): feature switches they may see, whether this version
 * must or may update, maintenance mode and support contacts.
 *
 * Public and read-only: an app too old to sign in, or switched off for
 * maintenance, still has to be told. Nothing in it is about a person.
 */
final class ClientConfigController extends Controller
{
    public function __invoke(Request $request, ClientConfig $config): JsonResponse
    {
        $validated = $request->validate([
            'app' => ['nullable', Rule::in(ClientConfig::APPS)],
            'platform' => ['nullable', Rule::in(ClientConfig::PLATFORMS)],
            'version' => ['nullable', 'string', 'regex:/^\d+\.\d+\.\d+$/'],
        ]);

        $answer = $config->forApps($validated['app'] ?? null, $validated['platform'] ?? null, $validated['version'] ?? null);

        return ApiResponse::data($answer)
            ->header('Cache-Control', 'public, max-age='.max(0, (int) config('client_config.cache_seconds', 60)));
    }
}
