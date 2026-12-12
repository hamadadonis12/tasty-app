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
 * "Is this version of the app still allowed?" - asked by the app at launch.
 *
 * update_required stops the app at a screen that sends the person to the
 * store; update_available may show a gentle prompt. Public, because an app
 * too old to sign in still has to be told to update.
 *
 * The limits are the ones administrators edit on the console's "App
 * settings" page (ClientConfig, the same values GET /system/config serves),
 * so the two answers never disagree. Before anyone saves there, they are the
 * configured defaults, which start from the same environment values as
 * before.
 *
 * Older apps do not say which phone system they run on. Without "platform"
 * the lower of the Android and iPhone limits applies: an admin who raises
 * the minimum on one system only must not stop phones on the other, where
 * the new version may not be in the store yet.
 */
final class AppVersionController extends Controller
{
    public function __construct(private readonly ClientConfig $config) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'app' => ['required', Rule::in(ClientConfig::APPS)],
            'version' => ['required', 'string', 'regex:/^\d+\.\d+\.\d+$/'],
            'platform' => ['sometimes', 'nullable', Rule::in(ClientConfig::PLATFORMS)],
        ]);

        /** @var array<string, array<string, array{minimum: string, latest: string, force: bool, store_url: ?string}>> $versions */
        $versions = $this->config->forApps()['versions'];
        $perPlatform = $versions[$validated['app']];
        $platform = $validated['platform'] ?? null;
        $rows = is_string($platform) ? [$perPlatform[$platform]] : array_values($perPlatform);

        $minimum = $this->lowest(array_column($rows, 'minimum'));
        $latest = $this->lowest(array_column($rows, 'latest'));
        // "force" off on a system means below the minimum is only a prompt
        // there; without a platform, any system that does not force wins.
        $force = ! in_array(false, array_map(fn (array $row): bool => (bool) $row['force'], $rows), true);

        $belowMinimum = version_compare($validated['version'], $minimum, '<');

        return ApiResponse::data([
            'minimum' => $minimum,
            'latest' => $latest,
            'update_required' => $belowMinimum && $force,
            'update_available' => $belowMinimum || version_compare($validated['version'], $latest, '<'),
        ]);
    }

    /** @param  list<mixed>  $versions */
    private function lowest(array $versions): string
    {
        $versions = array_map('strval', $versions);
        usort($versions, 'version_compare');

        return $versions[0] ?? '1.0.0';
    }
}
