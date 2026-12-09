<?php

declare(strict_types=1);

namespace App\Application\Features;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\City;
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

    private const CITY_CACHE_KEY = 'feature-city-overrides';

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
     * Whether a feature is on in a city (tracker G-124).
     *
     * The city's own switch first, then the switch for everyone, then the
     * rollout - which, with no person to slice by, counts only at 100%.
     */
    public function activeInCity(string $name, ?int $cityId): bool
    {
        if (config("features.flags.{$name}") === null) {
            return false;
        }

        if ($cityId !== null) {
            $city = $this->cityOverrides()[$name][$cityId] ?? null;

            if ($city !== null) {
                return $city === 'on';
            }
        }

        return $this->active($name);
    }

    /** @param  'on'|'off'|null  $state  null clears the city's switch */
    public function overrideCity(string $name, int $cityId, ?string $state, User $by, ?string $reason = null): void
    {
        if (config("features.flags.{$name}") === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $before = $this->cityOverrides()[$name][$cityId] ?? null;

        if ($state === null) {
            DB::table('feature_city_overrides')->where('name', $name)->where('city_id', $cityId)->delete();
        } else {
            DB::table('feature_city_overrides')->updateOrInsert(['name' => $name, 'city_id' => $cityId], [
                'state' => $state,
                'set_by' => $by->id,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Cache::forget(self::CITY_CACHE_KEY);

        $this->audit->record('feature.city_override', actor: $by, reason: $reason,
            before: ['name' => $name, 'city_id' => $cityId, 'override' => $before],
            after: ['name' => $name, 'city_id' => $cityId, 'override' => $state]);
    }

    /** @return array<string, array<int, string>> flag => city id => on|off */
    public function cityOverrides(): array
    {
        return Cache::remember(self::CITY_CACHE_KEY, 60, function (): array {
            $found = [];

            foreach (DB::table('feature_city_overrides')->get(['name', 'city_id', 'state']) as $row) {
                $found[(string) $row->name][(int) $row->city_id] = (string) $row->state;
            }

            return $found;
        });
    }

    /**
     * Every flag, with its switch for everyone and, per city, its own switch
     * and whether it is on there (tracker G-124).
     *
     * @return array<int, array{name: string, description: string, rollout_percent: int, override: ?string, cities: list<array{id: string, name: string, override: ?string, active: bool}>}>
     */
    public function all(): array
    {
        $overrides = $this->overrides();
        $cityOverrides = $this->cityOverrides();
        $cities = City::query()->orderBy('name')->get(['id', 'public_id', 'name']);

        return collect(config('features.flags'))
            ->map(fn (array $flag, string $name): array => [
                'name' => $name,
                'description' => $flag['description'],
                'rollout_percent' => (int) $flag['rollout_percent'],
                'override' => $overrides[$name] ?? null,
                'cities' => $cities->map(fn (City $city): array => [
                    'id' => (string) $city->getAttribute('public_id'),
                    'name' => (string) $city->getAttribute('name'),
                    'override' => $cityOverrides[$name][(int) $city->getKey()] ?? null,
                    'active' => $this->activeInCity($name, (int) $city->getKey()),
                ])->values()->all(),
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
