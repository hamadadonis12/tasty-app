<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The preparation time to suggest when the kitchen accepts an order: how
 * long this branch really took on similar orders - the same hour of the day
 * (an hour either side) and about the same size - over the last 60 days.
 *
 * The middle value of those times (half took less, half took more), so one
 * forgotten ticket does not pull it up. Times under 2 or over 120 minutes
 * are left out as mistakes. With fewer than 10 such orders there is no
 * suggestion and the branch's own default stays. Worked out again at most
 * every 10 minutes per branch, hour and size. The cook can always change it.
 */
final class PreparationSuggestion
{
    public const MIN_ORDERS = 10;

    public const DAYS = 60;

    public function for(Order $order): ?int
    {
        $branch = $order->branch;
        if ($branch === null) {
            return null;
        }

        $timezone = (string) ($branch->getAttribute('timezone') ?? 'Africa/Kinshasa');
        $placed = $order->placed_at ?? now();
        $hour = (int) $placed->copy()->setTimezone($timezone)->format('G');
        $size = self::sizeOf((int) $order->items->sum('quantity'));

        $minutes = Cache::remember(
            "prep-suggestion:{$branch->id}:{$hour}:{$size}",
            now()->addMinutes(10),
            fn (): ?int => $this->work($branch->id, $timezone, $hour, $size),
        );

        // The Redis cache keeps a number as plain text and gives it back as a
        // string ("15"), which broke the restaurant's order list on staging
        // (TypeError on this method's int return) from the second request on.
        return $minutes === null ? null : (int) $minutes;
    }

    /** 1 or 2 items, 3 to 5, or 6 and more. */
    public static function sizeOf(int $items): string
    {
        return match (true) {
            $items <= 2 => 'small',
            $items <= 5 => 'medium',
            default => 'large',
        };
    }

    private function work(int $branchId, string $timezone, int $hour, string $size): ?int
    {
        [$low, $high] = match ($size) {
            'small' => [0, 2],
            'medium' => [3, 5],
            default => [6, 100000],
        };
        $hours = [($hour + 23) % 24, $hour, ($hour + 1) % 24];

        $row = DB::selectOne(
            'select count(*) as orders,
                    percentile_cont(0.5) within group (order by minutes) as middle
               from (
                 select extract(epoch from (o.ready_at - o.accepted_at)) / 60 as minutes
                   from orders o
                  where o.branch_id = ?
                    and o.accepted_at is not null and o.ready_at is not null
                    and o.accepted_at >= now() - make_interval(days => ?)
                    and extract(hour from o.accepted_at at time zone ?) in (?, ?, ?)
                    and (select coalesce(sum(i.quantity), 0) from order_items i where i.order_id = o.id) between ? and ?
               ) t
              where minutes between 2 and 120',
            [$branchId, self::DAYS, $timezone, ...$hours, $low, $high],
        );

        if ($row === null || (int) $row->orders < self::MIN_ORDERS || $row->middle === null) {
            return null;
        }

        return max(5, min(KitchenEstimate::MAX_MINUTES, (int) ceil((float) $row->middle)));
    }
}
