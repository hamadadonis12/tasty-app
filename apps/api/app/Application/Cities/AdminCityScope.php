<?php

declare(strict_types=1);

namespace App\Application\Cities;

use App\Models\City;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Which cities an administrator works in, and the one filter every admin
 * list and page applies for it (tracker B1).
 *
 * An administrator with no cities listed works everywhere. One limited to
 * Lubumbashi sees Lubumbashi's orders, deliveries, drivers, restaurants,
 * support cases and statements, and nothing of Kinshasa's: lists leave the
 * rest out, and a page about something elsewhere answers "not found", the
 * same as a page that does not exist, so it does not even confirm it does.
 *
 * Controllers do not write their own city filter. They name the path from
 * their record to a city column and call restrict():
 *
 *   restrict($orders, $user, 'branch.city_id')
 *   restrict($deliveries, $user, 'order.branch.city_id')
 *   restrict($drivers, $user, 'city_id')
 *
 * A path is followed through the models' own relations, so this class needs
 * to know nothing about orders or drivers, and every module can use it.
 */
final class AdminCityScope
{
    /**
     * The city ids the person is limited to, or null for every city.
     *
     * Someone who is not signed in is limited to no city at all: a missing
     * user must never read as "unrestricted".
     *
     * @return list<int>|null
     */
    public function cityIds(mixed $user): ?array
    {
        if (! $user instanceof User) {
            return [];
        }

        $ids = DB::table('admin_cities')->where('user_id', $user->getKey())->orderBy('city_id')->pluck('city_id')
            ->map(fn ($id): int => (int) $id)->values()->all();

        return $ids === [] ? null : $ids;
    }

    /**
     * Keep only rows in the person's cities.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  string  $path  a city column ("city_id"), or relations then the column ("order.branch.city_id")
     * @param  bool  $orUnlinked  also keep rows with no first relation at all (a support chat about no order is everyone's)
     * @return Builder<TModel>
     */
    public function restrict(Builder $query, mixed $user, string $path, bool $orUnlinked = false): Builder
    {
        $cities = $this->cityIds($user);
        if ($cities === null) {
            return $query;
        }

        if ($cities === []) {
            return $query->whereRaw('1 = 0');
        }

        $dot = strrpos($path, '.');
        if ($dot === false) {
            return $query->whereIn($query->qualifyColumn($path), $cities);
        }

        $relation = substr($path, 0, $dot);
        $column = substr($path, $dot + 1);
        $inCities = fn (Builder $related) => $related->whereIn($related->qualifyColumn($column), $cities);

        if ($orUnlinked) {
            $first = explode('.', $relation)[0];

            return $query->where(fn (Builder $q) => $q->whereDoesntHave($first)->orWhereHas($relation, $inCities));
        }

        return $query->whereHas($relation, $inCities);
    }

    /** Whether the person may see something in this city. A record with no city is seen only by those who work everywhere. */
    public function allows(mixed $user, ?int $cityId): bool
    {
        $cities = $this->cityIds($user);

        return $cities === null || ($cityId !== null && in_array($cityId, $cities, true));
    }

    /**
     * The cities of many administrators at once, for the Team page.
     *
     * @param  list<int>  $userIds
     * @return array<int, list<array{id: string, name: string}>> user id => cities
     */
    public function citiesOf(array $userIds): array
    {
        $found = [];
        $rows = DB::table('admin_cities')
            ->join('cities', 'cities.id', '=', 'admin_cities.city_id')
            ->whereIn('admin_cities.user_id', $userIds)
            ->orderBy('cities.name')
            ->get(['admin_cities.user_id', 'cities.public_id', 'cities.name']);

        foreach ($rows as $row) {
            $found[(int) $row->user_id][] = ['id' => (string) $row->public_id, 'name' => (string) $row->name];
        }

        return $found;
    }

    /**
     * Limit someone to these cities; an empty list means every city.
     *
     * @param  list<int>  $cityIds
     */
    public function limit(User $user, array $cityIds, ?User $by): void
    {
        DB::transaction(function () use ($user, $cityIds, $by): void {
            DB::table('admin_cities')->where('user_id', $user->getKey())->whereNotIn('city_id', $cityIds)->delete();

            $now = now();
            DB::table('admin_cities')->insertOrIgnore(array_map(fn (int $city): array => [
                'user_id' => $user->getKey(),
                'city_id' => $city,
                'added_by' => $by?->getKey(),
                'created_at' => $now,
            ], $cityIds));
        });
    }

    /**
     * City public ids to their ids, refusing an unknown one.
     *
     * @param  list<string>  $publicIds
     * @return list<int>|null null when one of them is not a city
     */
    public function idsFor(array $publicIds): ?array
    {
        $publicIds = array_values(array_unique($publicIds));
        $ids = City::query()->whereIn('public_id', $publicIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return count($ids) === count($publicIds) ? array_values($ids) : null;
    }
}
