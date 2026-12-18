<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Settings\ClientConfig;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The console's "App settings" page (enterprise gaps A8): what the apps
 * read from GET /system/config. Needs admin.feature.manage, like the
 * feature switches. Every save is in the audit trail.
 */
final class AppSettingsController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly ClientConfig $config) {}

    public function show(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);

        return ApiResponse::data($this->present());
    }

    public function update(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);

        $version = ['string', 'regex:/^\d+\.\d+\.\d+$/'];
        $rules = [
            'flags' => ['sometimes', 'array'],
            'flags.*' => ['string', 'distinct'],
            'maintenance' => ['sometimes', 'array'],
            'maintenance.customer' => ['sometimes', 'boolean'],
            'maintenance.driver' => ['sometimes', 'boolean'],
            'maintenance.message_en' => ['sometimes', 'string', 'min:3', 'max:500'],
            'maintenance.message_fr' => ['sometimes', 'string', 'min:3', 'max:500'],
            'maintenance.until' => ['sometimes', 'nullable', 'date'],
            'support' => ['sometimes', 'array'],
            'support.phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'support.email' => ['sometimes', 'nullable', 'email', 'max:160'],
            'support.whatsapp' => ['sometimes', 'nullable', 'string', 'max:32'],
            'versions' => ['sometimes', 'array'],
            // Every Home row once, in the order wanted.
            'home_rows' => ['sometimes', 'array', 'size:'.count(ClientConfig::HOME_ROWS)],
            'home_rows.*.key' => ['required_with:home_rows', 'string', 'distinct', Rule::in(ClientConfig::HOME_ROWS)],
            'home_rows.*.on' => ['required_with:home_rows', 'boolean'],
        ];
        foreach (ClientConfig::APPS as $app) {
            foreach (ClientConfig::PLATFORMS as $platform) {
                $p = "versions.{$app}.{$platform}";
                $rules["{$p}.minimum"] = ['sometimes', ...$version];
                $rules["{$p}.latest"] = ['sometimes', ...$version];
                $rules["{$p}.force"] = ['sometimes', 'boolean'];
                $rules["{$p}.store_url"] = ['sometimes', 'nullable', 'url:https', 'max:300'];
            }
        }

        $validated = $request->validate($rules);
        if (isset($validated['maintenance']) && array_key_exists('until', $validated['maintenance']) && $validated['maintenance']['until'] !== null) {
            $validated['maintenance']['until'] = CarbonImmutable::parse($validated['maintenance']['until'])->toIso8601String();
        }

        $this->config->save($validated, $request->user());

        return ApiResponse::data($this->present());
    }

    /** @return array<string, mixed> */
    private function present(): array
    {
        return [
            'settings' => $this->config->settings(),
            // Every flag the server knows, to choose which the apps see.
            'known_flags' => collect((array) config('features.flags'))
                ->map(fn (array $flag, string $name): array => ['name' => $name, 'description' => (string) $flag['description']])
                ->values()->all(),
            // What the apps get right now, as they get it.
            'preview' => $this->config->forApps(),
        ];
    }
}
