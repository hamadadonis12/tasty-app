<?php

declare(strict_types=1);

namespace App\Application\Settings;

use App\Application\Audit\AuditLogger;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Values administrators change in the console instead of in the server's
 * configuration (missing-features row 33, audit G-115/G-118).
 *
 * Each key has defaults in a config file; what is stored is laid over them,
 * so a setting added in a later release has a value before anyone saves it.
 * Every change is written to the audit trail with what it was before.
 */
final class PlatformSettings
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    public function get(string $key, array $defaults): array
    {
        $stored = PlatformSetting::query()->where('key', $key)->value('value');

        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        return array_replace_recursive($defaults, is_array($stored) ? $stored : []);
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function put(string $key, array $defaults, array $changes, User $actor): array
    {
        return DB::transaction(function () use ($key, $defaults, $changes, $actor): array {
            $before = $this->get($key, $defaults);
            $after = array_replace_recursive($before, $changes);

            PlatformSetting::query()->updateOrCreate(['key' => $key], [
                'value' => $after,
                'updated_by' => $actor->id,
            ]);

            $this->audit->record(
                action: 'settings.'.$key.'.changed',
                subject: null,
                actor: $actor,
                before: $before,
                after: $after,
            );

            return $after;
        });
    }
}
