<?php

declare(strict_types=1);

namespace App\Application\Notifications;

/**
 * Orders that followed a campaign (close-out: marketing and push).
 *
 * A customer "ordered within 24 hours" when they placed an order (not
 * cancelled) in the 24 hours after the message was sent to them. Orders
 * belong to Ordering, so Reporting answers
 * (App\Application\Reporting\CampaignOrders).
 */
interface CampaignAttribution
{
    /**
     * Per variant id: the customers who ordered within $hours of their
     * message, and those orders' totals per currency (minor units).
     *
     * @return array<int, array{customers: int, orders: int, totals: array<string, int>}>
     */
    public function ordersWithin(int $campaignId, int $hours): array;
}
