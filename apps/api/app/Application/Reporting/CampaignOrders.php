<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Notifications\CampaignAttribution;
use App\Domain\Orders\OrderStatus;
use Illuminate\Support\Facades\DB;

/**
 * Orders that followed a campaign: the Notifications module's
 * CampaignAttribution port, answered here because Reporting may read orders
 * (docs/architecture/service-boundaries.md).
 *
 * A customer counts once per variant when they placed an order that was not
 * cancelled within the window after their message was sent. Every such
 * order counts towards the totals. Test sends are never counted.
 */
final class CampaignOrders implements CampaignAttribution
{
    public function ordersWithin(int $campaignId, int $hours): array
    {
        $rows = DB::table('marketing_messages')
            ->join('orders', function ($join) use ($hours): void {
                $join->on('orders.customer_id', '=', 'marketing_messages.customer_id')
                    ->whereColumn('orders.created_at', '>=', 'marketing_messages.sent_at')
                    ->whereRaw("orders.created_at < marketing_messages.sent_at + make_interval(hours => {$hours})");
            })
            ->where('marketing_messages.campaign_id', $campaignId)
            ->where('marketing_messages.status', 'sent')
            ->where('marketing_messages.is_test', false)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->groupBy('marketing_messages.variant_id', 'orders.currency')
            ->selectRaw('marketing_messages.variant_id, orders.currency, count(distinct marketing_messages.customer_id) as customers, count(distinct orders.id) as orders, sum(orders.total_centimes) as total')
            ->get();

        // Customers per variant are counted across currencies too.
        $customers = DB::table('marketing_messages')
            ->where('marketing_messages.campaign_id', $campaignId)
            ->where('marketing_messages.status', 'sent')
            ->where('marketing_messages.is_test', false)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('orders')
                ->whereColumn('orders.customer_id', 'marketing_messages.customer_id')
                ->whereColumn('orders.created_at', '>=', 'marketing_messages.sent_at')
                ->whereRaw("orders.created_at < marketing_messages.sent_at + make_interval(hours => {$hours})")
                ->where('orders.status', '!=', OrderStatus::Cancelled->value))
            ->groupBy('variant_id')
            ->selectRaw('variant_id, count(distinct customer_id) as customers')
            ->pluck('customers', 'variant_id');

        $out = [];
        foreach ($rows as $row) {
            $variant = (int) $row->variant_id;
            $out[$variant] ??= ['customers' => (int) ($customers[$variant] ?? 0), 'orders' => 0, 'totals' => []];
            $out[$variant]['orders'] += (int) $row->orders;
            $out[$variant]['totals'][(string) $row->currency] = (int) $row->total;
        }

        return $out;
    }
}
