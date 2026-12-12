<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Cities\CityDirectory;
use App\Application\Notifications\CampaignAudience;
use App\Domain\Orders\OrderStatus;
use App\Models\Customer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who a marketing campaign reaches: the Notifications module's
 * CampaignAudience port, answered here because Reporting may read customers,
 * orders, restaurants and loyalty points (docs/architecture/
 * service-boundaries.md). The rules are described in
 * App\Application\Notifications\SegmentRules.
 *
 * Always: a customer with a login that is not suspended, who agreed to
 * offers. Order updates are a separate setting and never count.
 */
final class CampaignRecipients implements CampaignAudience
{
    /** How far back "ordered in this city" and "ordered this cuisine" look. */
    private const RECENT_DAYS = 180;

    /** Loyalty tiers count points earned in this many days (LoyaltyTiers). */
    private const TIER_WINDOW_DAYS = 365;

    public function __construct(private readonly CityDirectory $cities) {}

    public function count(array $rules): array
    {
        $people = $this->people($rules);

        return [
            'people' => (clone $people)->count(),
            'with_app' => (clone $people)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('device_tokens')
                    ->whereColumn('device_tokens.user_id', 'users.id')
                    ->where('device_tokens.app', 'customer')
                    ->whereNotNull('device_tokens.token'))
                ->count(),
        ];
    }

    public function userIds(array $rules, int $afterUserId, int $limit): array
    {
        return $this->people($rules)
            ->where('users.id', '>', $afterUserId)
            ->orderBy('users.id')
            ->limit($limit)
            ->pluck('users.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function stillReachable(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return $this->reachable()
            ->whereIn('users.id', $userIds)
            ->orderBy('users.id')
            ->pluck('users.id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function profiles(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $default = $this->defaultTimezone();

        // The time zone of the city they last ordered in; the default city's
        // for someone who never ordered.
        $rows = DB::table('customers')
            ->join('users', 'users.id', '=', 'customers.user_id')
            ->whereIn('users.id', $userIds)
            ->select('users.id as user_id', 'customers.id as customer_id', 'customers.name', 'users.name as user_name')
            ->selectSub(fn ($q) => $q->from('orders')
                ->join('branches', 'branches.id', '=', 'orders.branch_id')
                ->join('cities', 'cities.id', '=', 'branches.city_id')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->orderByDesc('orders.id')
                ->limit(1)
                ->select('cities.timezone'), 'timezone')
            ->get();

        // Phone numbers are stored encrypted; the model decrypts them.
        $phones = Customer::query()->whereIn('id', $rows->pluck('customer_id')->all())->get(['id', 'phone'])
            ->mapWithKeys(fn (Customer $c): array => [(int) $c->getKey() => $c->getAttribute('phone')])->all();

        $profiles = [];
        foreach ($rows as $row) {
            $phone = $phones[(int) $row->customer_id] ?? null;
            $name = trim((string) ($row->name ?: $row->user_name));
            $profiles[(int) $row->user_id] = [
                'customer_id' => (int) $row->customer_id,
                'first_name' => $name === '' ? '' : (string) preg_split('/\s+/u', $name)[0],
                'timezone' => is_string($row->timezone) && $row->timezone !== '' ? $row->timezone : $default,
                'phone' => is_string($phone) && $phone !== '' ? $phone : null,
            ];
        }

        return $profiles;
    }

    public function triggered(string $trigger, int $delay, array $rules, int $limit): array
    {
        $people = $this->people($rules);

        $rows = match ($trigger) {
            // A priced bag (a checkout quote) with no order since, left
            // between $delay minutes and an hour after that ago.
            'abandoned_bag' => $people
                ->join('order_quotes', 'order_quotes.customer_id', '=', 'customers.id')
                ->whereNull('order_quotes.order_id')
                ->where('order_quotes.created_at', '<=', now()->subMinutes($delay))
                ->where('order_quotes.created_at', '>', now()->subMinutes($delay + 60))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('orders')
                    ->whereColumn('orders.customer_id', 'customers.id')
                    ->whereColumn('orders.created_at', '>=', 'order_quotes.created_at'))
                ->selectRaw("'bag:' || order_quotes.public_id as trigger_key")
                ->orderBy('order_quotes.id'),

            // Their first order was delivered $delay minutes ago or more,
            // within the last day.
            'first_order' => $people
                ->joinSub(DB::table('orders')
                    ->where('status', OrderStatus::Delivered->value)
                    ->groupBy('customer_id')
                    ->selectRaw('customer_id, min(delivered_at) as first_delivered, count(*) as delivered'), 'firsts', 'firsts.customer_id', '=', 'customers.id')
                ->where('firsts.delivered', 1)
                ->where('firsts.first_delivered', '<=', now()->subMinutes($delay))
                ->where('firsts.first_delivered', '>', now()->subMinutes($delay)->subDay())
                ->selectRaw("'first-order' as trigger_key")
                ->orderBy('users.id'),

            // No order for $delay days: their latest order is between $delay
            // and $delay + 1 days old. Keyed by that order, so a customer who
            // comes back and leaves again can be won back again.
            'win_back' => $people
                ->joinSub(DB::table('orders')
                    ->where('status', '!=', OrderStatus::Cancelled->value)
                    ->groupBy('customer_id')
                    ->selectRaw('customer_id, max(created_at) as last_at, max(id) as last_id'), 'latest', 'latest.customer_id', '=', 'customers.id')
                ->where('latest.last_at', '<=', now()->subDays($delay))
                ->where('latest.last_at', '>', now()->subDays($delay + 1))
                ->selectRaw("'win-back:' || latest.last_id as trigger_key")
                ->orderBy('users.id'),

            // Their birthday is today (in UTC; the message itself still waits
            // for the end of quiet hours in their own time zone).
            'birthday' => $people
                ->whereNotNull('customers.birthday')
                ->whereRaw('extract(month from customers.birthday) = ?', [(int) now()->utc()->month])
                ->whereRaw('extract(day from customers.birthday) = ?', [(int) now()->utc()->day])
                ->selectRaw("'birthday:' || ? as trigger_key", [(string) now()->utc()->year])
                ->orderBy('users.id'),

            default => null,
        };

        if ($rows === null) {
            return [];
        }

        return $rows->limit($limit)->get()
            ->map(fn ($row): array => ['user_id' => (int) $row->id, 'key' => (string) $row->trigger_key])
            // One a person per round: several bags left are one reminder.
            ->unique(fn (array $row): int => $row['user_id'])
            ->values()
            ->all();
    }

    public function userIdForPhone(string $phone): ?int
    {
        $id = Customer::query()->wherePhone($phone)->whereNotNull('user_id')->orderBy('id')->value('user_id');

        return $id === null ? null : (int) $id;
    }

    /** Customers who may receive marketing at all. */
    private function reachable(): Builder
    {
        $query = DB::table('customers')
            ->join('users', 'users.id', '=', 'customers.user_id')
            ->whereNull('users.suspended_at')
            ->where('customers.notify_offers', true)
            ->select('users.id');

        return self::withRecordedConsent($query);
    }

    /**
     * The consent record, when it exists (close-out: A6 consent records,
     * branch closeout/kyc-consent).
     *
     * That work keeps each person's answer per purpose, with its history, in
     * App\Application\Privacy\Consents. Once both branches are combined,
     * campaigns reach only people who agreed to "marketing_push" there as
     * well as having the app's "Offers and news" switch on; until then the
     * switch is the only answer we have. Looked up by name so this branch
     * does not depend on the other being merged first.
     */
    private static function withRecordedConsent(Builder $query): Builder
    {
        $consents = 'App\\Application\\Privacy\\Consents';

        if (class_exists($consents) && method_exists($consents, 'whereAllowed') && config('marketing.use_consent_records', true)) {
            /** @var Builder $query */
            $query = $consents::whereAllowed($query, 'marketing_push', 'users.id');
        }

        return $query;
    }

    /** @param array<string, mixed> $rules */
    private function people(array $rules): Builder
    {
        $query = $this->reachable();
        $recent = now()->subDays(self::RECENT_DAYS);

        if (isset($rules['city_ids'])) {
            $query->whereExists(fn ($o) => $o->selectRaw('1')->from('orders')
                ->join('branches', 'branches.id', '=', 'orders.branch_id')
                ->join('cities', 'cities.id', '=', 'branches.city_id')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->whereIn('cities.public_id', $rules['city_ids'])
                ->where('orders.created_at', '>=', $recent));
        }

        if (isset($rules['zone_ids'])) {
            $query->whereExists(fn ($a) => $a->selectRaw('1')->from('customer_addresses')
                ->join('delivery_zone_cells', 'delivery_zone_cells.h3_cell', '=', 'customer_addresses.h3_cell')
                ->join('delivery_zones', 'delivery_zones.id', '=', 'delivery_zone_cells.delivery_zone_id')
                ->whereColumn('customer_addresses.customer_id', 'customers.id')
                ->whereIn('delivery_zones.public_id', $rules['zone_ids']));
        }

        if (isset($rules['cuisine_ids'])) {
            $query->whereExists(fn ($o) => $o->selectRaw('1')->from('orders')
                ->join('branches', 'branches.id', '=', 'orders.branch_id')
                ->join('restaurant_cuisines', 'restaurant_cuisines.restaurant_id', '=', 'branches.restaurant_id')
                ->join('cuisines', 'cuisines.id', '=', 'restaurant_cuisines.cuisine_id')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->whereIn('cuisines.public_id', $rules['cuisine_ids'])
                ->where('orders.status', '!=', OrderStatus::Cancelled->value)
                ->where('orders.created_at', '>=', $recent));
        }

        $lastOrder = fn ($q) => $q->from('orders')->whereColumn('orders.customer_id', 'customers.id')
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)->selectRaw('max(orders.created_at)');

        if (isset($rules['last_order_after'])) {
            $query->where($lastOrder, '>=', $rules['last_order_after'].' 00:00:00');
        }
        if (isset($rules['last_order_before'])) {
            $query->where($lastOrder, '<', now()->parse($rules['last_order_before'])->addDay()->toDateString().' 00:00:00');
        }
        if (isset($rules['lapsed_days'])) {
            $query->where($lastOrder, '<', now()->subDays((int) $rules['lapsed_days']));
        }

        $delivered = fn ($q) => $q->from('orders')->whereColumn('orders.customer_id', 'customers.id')
            ->where('orders.status', OrderStatus::Delivered->value)->selectRaw('count(*)');

        if (isset($rules['min_orders'])) {
            $query->where($delivered, '>=', (int) $rules['min_orders']);
        }
        if (isset($rules['max_orders'])) {
            $query->where($delivered, '<=', (int) $rules['max_orders']);
        }

        if (isset($rules['spend_min']) || isset($rules['spend_max'])) {
            $currency = (string) ($rules['spend_currency'] ?? 'CDF');
            $spend = fn ($q) => $q->from('orders')->whereColumn('orders.customer_id', 'customers.id')
                ->where('orders.status', OrderStatus::Delivered->value)
                ->where('orders.currency', $currency)
                ->selectRaw('coalesce(sum(orders.total_centimes), 0)');
            if (isset($rules['spend_min'])) {
                $query->where($spend, '>=', (int) $rules['spend_min']);
            }
            if (isset($rules['spend_max'])) {
                $query->where($spend, '<=', (int) $rules['spend_max']);
            }
        }

        if ($rules['never_ordered'] ?? false) {
            $query->whereNotExists(fn ($o) => $o->selectRaw('1')->from('orders')->whereColumn('orders.customer_id', 'customers.id'));
        }

        if (isset($rules['languages']) || isset($rules['platforms'])) {
            $query->whereExists(function ($d) use ($rules): void {
                $d->selectRaw('1')->from('device_tokens')
                    ->whereColumn('device_tokens.user_id', 'users.id')
                    ->where('device_tokens.app', 'customer');
                if (isset($rules['languages'])) {
                    $d->where(function ($l) use ($rules): void {
                        foreach ($rules['languages'] as $language) {
                            $l->orWhere('device_tokens.locale', 'like', $language.'%');
                        }
                    });
                }
                if (isset($rules['platforms'])) {
                    $d->whereIn('device_tokens.platform', $rules['platforms']);
                }
            });
        }

        if (isset($rules['tiers'])) {
            $this->tiers($query, $rules['tiers']);
        }

        return $query;
    }

    /**
     * A tier is a band of points earned in the last year: from its minimum
     * up to the next tier's.
     *
     * @param  list<string>  $codes
     */
    private function tiers(Builder $query, array $codes): void
    {
        $tiers = DB::table('loyalty_tiers')->orderBy('min_points')->get(['code', 'min_points'])->values();
        $bands = [];
        foreach ($tiers as $i => $tier) {
            if (in_array($tier->code, $codes, true)) {
                $bands[] = [(int) $tier->min_points, isset($tiers[$i + 1]) ? (int) $tiers[$i + 1]->min_points : null];
            }
        }

        if ($bands === []) {
            $query->whereRaw('false');

            return;
        }

        $since = now()->subDays(self::TIER_WINDOW_DAYS);
        $earned = fn ($q) => $q->from('loyalty_entries')->whereColumn('loyalty_entries.customer_id', 'customers.id')
            ->whereIn('loyalty_entries.reason', ['earned', 'referral', 'bonus'])
            ->where('loyalty_entries.points', '>', 0)
            ->where('loyalty_entries.occurred_at', '>=', $since)
            ->selectRaw('coalesce(sum(loyalty_entries.points), 0)');

        $query->where(function ($q) use ($bands, $earned): void {
            foreach ($bands as [$min, $max]) {
                $q->orWhere(function ($b) use ($min, $max, $earned): void {
                    $b->where($earned, '>=', $min);
                    if ($max !== null) {
                        $b->where($earned, '<', $max);
                    }
                });
            }
        });
    }

    private function defaultTimezone(): string
    {
        $id = $this->cities->defaultId();
        $zone = DB::table('cities')->where('id', $id)->value('timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'Africa/Kinshasa';
    }
}
