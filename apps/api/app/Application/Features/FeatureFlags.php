<?php

declare(strict_types=1);

namespace App\Application\Features;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Whether a feature is on, for whom.
 *
 * Deterministic: a user's place in a gradual rollout comes from a hash of
 * their id and the flag's name, so nothing per user is stored and the same
 * people stay in as the percentage rises. An override, when set, decides for
 * everyone - it is read from the cache and refreshed the moment it changes,
 * so switching a broken feature off takes effect on the next request.
 */
final class FeatureFlags
{
    private const CACHE_KEY = 'feature-overrides';

    public function __construct(private readonly AuditLogger $audit) {}

    public function active(string $name, ?User $user = null): bool
    {
        $flag = config("features.flags.{$name}");

        if ($flag === null) {
            // An unknown flag is off: a typo must not quietly enable something.
            return false;
        }

        $override = $this->overrides()[$name] ?? null;

        if ($override !== null) {
            return $override === 'on';
        }

        $percent = max(0, min(100, (int) $flag['rollout_percent']));

        if ($percent >= 100) {
            return true;
        }

        if ($percent <= 0 || $user === null) {
            return false;
        }

        return crc32("{$name}|{$user->public_id}") % 100 < $percent;
    }

    /**
     * @return array<int, array{name: string, description: string, rollout_percent: int, override: ?string}>
     */
    public function all(): array
    {
        $overrides = $this->overrides();

        return collect(config('features.flags'))
            ->map(fn (array $flag, string $name): array => [
                'name' => $name,
                'description' => $flag['description'],
                'rollout_percent' => (int) $flag['rollout_percent'],
                'override' => $overrides[$name] ?? null,
            ])
            ->values()
            ->all();
    }

    /** @param  'on'|'off'|null  $state  null clears the override */
    public function override(string $name, ?string $state, User $by, ?string $reason = null): void
    {
        if (config("features.flags.{$name}") === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $before = $this->overrides()[$name] ?? null;

        DB::transaction(function () use ($name, $state, $by, $reason): void {
            if ($state === null) {
                DB::table('feature_overrides')->where('name', $name)->delete();
            } else {
                DB::table('feature_overrides')->updateOrInsert(['name' => $name], [
                    'state' => $state,
                    'set_by' => $by->id,
                    'reason' => $reason,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        Cache::forget(self::CACHE_KEY);

        $this->audit->record('feature.override', actor: $by, reason: $reason,
            before: ['name' => $name, 'override' => $before], after: ['name' => $name, 'override' => $state]);
    }

    /** @return array<string, string> */
    private function overrides(): array
    {
        return Cache::remember(self::CACHE_KEY, 60, fn (): array => DB::table('feature_overrides')->pluck('state', 'name')->all());
    }
}
