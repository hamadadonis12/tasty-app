<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Notifications\BroadcastAudience;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who a message to many people reaches (tracker G-127, #51): the
 * Notifications module's audience port, answered here because Reporting may
 * read customers, drivers and orders (docs/architecture/service-boundaries.md).
 *
 * - Customers: a login that is not suspended and not erased. For "offers",
 *   only those who turned offers on in the app's notification settings
 *   (it is off until they do). "In a city": they ordered from a
 *   restaurant there in the last broadcasts.city_customer_days days -
 *   customers have no home city of their own.
 * - Drivers: a login that is not suspended, whose papers are approved or
 *   still being checked (not refused or stopped). "In a city": the city
 *   they work in.
 */
final class BroadcastRecipients implements BroadcastAudience
{
    public function count(string $audience, string $kind, ?int $cityId): array
    {
        $people = $this->people($audience, $kind, $cityId);
        $app = $audience === 'drivers' ? 'driver' : 'customer';

        return [
            'people' => (clone $people)->count(),
            'with_app' => (clone $people)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('device_tokens')
                    ->whereColumn('device_tokens.user_id', 'users.id')
                    ->where('device_tokens.app', $app)
                    ->whereNotNull('device_tokens.token'))
                ->count(),
        ];
    }

    public function userIds(string $audience, string $kind, ?int $cityId, int $afterUserId, int $limit): array
    {
        return $this->people($audience, $kind, $cityId)
            ->where('users.id', '>', $afterUserId)
            ->orderBy('users.id')
            ->limit($limit)
            ->pluck('users.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    private function people(string $audience, string $kind, ?int $cityId): Builder
    {
        if ($audience === 'drivers') {
            return DB::table('drivers')
                ->join('users', 'users.id', '=', 'drivers.user_id')
                ->whereNull('users.suspended_at')
                ->whereIn('drivers.kyc_status', ['approved', 'pending'])
                ->when($cityId !== null, fn ($q) => $q->where('drivers.city_id', $cityId))
                ->select('users.id');
        }

        $since = now()->subDays((int) config('broadcasts.city_customer_days', 180));

        return DB::table('customers')
            ->join('users', 'users.id', '=', 'customers.user_id')
            ->whereNull('users.suspended_at')
            ->when($kind === 'offers', fn ($q) => $q->where('customers.notify_offers', true))
            ->when($cityId !== null, fn ($q) => $q->whereExists(fn ($o) => $o->selectRaw('1')->from('orders')
                ->join('branches', 'branches.id', '=', 'orders.branch_id')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->where('branches.city_id', $cityId)
                ->where('orders.created_at', '>=', $since)))
            ->select('users.id');
    }
}
