<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Order;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use App\Models\PosConnection;
use App\Models\PosOrder;

/**
 * The kitchen portal's fallback when a POS is connected
 * (docs/integrations/pos-api.md, "When the POS is down").
 *
 * With a working POS, new orders go to the POS and the portal shows them
 * without ringing. The portal rings - as if there were no POS - for each new
 * order the POS did not get within `pos.fallback_after_seconds` (or whose
 * sending failed), and for each the POS got and nobody accepted within
 * `pos.accept_alert_after_seconds`. When the POS address is switched off or
 * failing, or webhooks are off, every new order rings at once, and the
 * portal says why.
 */
final class PosAttention
{
    /**
     * @return array{connected: bool, provider: ?string, status: ?string, auto_accept: bool, healthy: bool, problem: ?string, orders: list<array{id: string, reason: string}>}
     */
    public function forBranch(Branch $branch): array
    {
        $connection = PosConnection::query()->where('branch_id', $branch->id)
            ->where('environment', PosConnection::PRODUCTION)->whereNull('removed_at')->first();

        if ($connection === null || ! $connection->isActive()) {
            return ['connected' => false, 'provider' => null, 'status' => $connection?->status, 'auto_accept' => false, 'healthy' => true, 'problem' => null, 'orders' => []];
        }

        $endpoint = $connection->partner_webhook_endpoint_id === null ? null : PartnerWebhookEndpoint::query()->find($connection->partner_webhook_endpoint_id);
        $problem = match (true) {
            ! (bool) config('partners.webhooks.enabled') => 'webhooks_off',
            $endpoint === null => 'no_address',
            ! $endpoint->active || $endpoint->disabled_at !== null => 'address_off',
            ! in_array(PosPayloads::ORDER_CREATED, (array) $endpoint->event_types, true) => 'orders_not_sent',
            $endpoint->consecutive_failures >= 3 => 'failing',
            default => null,
        };

        $fallback = now()->subSeconds(max(5, (int) config('pos.fallback_after_seconds', 60)));
        $acceptBy = now()->subSeconds(max(10, (int) config('pos.accept_alert_after_seconds', 180)));
        $orders = [];

        $placed = Order::query()->where('branch_id', $branch->id)->where('status', OrderStatus::Placed->value)->visibleToRestaurant()
            ->orderBy('placed_at')->limit(100)->get(['id', 'public_id', 'placed_at', 'released_at', 'created_at']);
        $links = PosOrder::query()->whereIn('order_id', $placed->pluck('id'))->get()->keyBy('order_id');
        $deliveries = $endpoint === null ? collect() : PartnerWebhookDelivery::query()
            ->where('partner_webhook_endpoint_id', $endpoint->id)
            ->whereIn('event_id', $links->pluck('created_event_id')->filter()->values())
            ->get(['event_id', 'status'])->keyBy('event_id');

        foreach ($placed as $order) {
            // When it became the kitchen's: placed, or released for an order for later.
            $since = $order->getAttribute('released_at') ?? $order->placed_at ?? $order->getAttribute('created_at');
            $link = $links->get($order->id);
            $delivery = $link?->created_event_id === null ? null : $deliveries->get($link->created_event_id);
            $received = $delivery?->status === PartnerWebhookDelivery::SUCCEEDED;

            $reason = match (true) {
                $problem !== null && ! $received => 'pos_unreachable',
                ! $received && in_array($delivery?->status, [PartnerWebhookDelivery::DEAD], true) => 'not_delivered',
                ! $received && $since !== null && $since->lt($fallback) => 'not_delivered',
                $received && $since !== null && $since->lt($acceptBy) => 'not_accepted',
                default => null,
            };

            if ($reason !== null) {
                $orders[] = ['id' => (string) $order->public_id, 'reason' => $reason];
            }
        }

        return [
            'connected' => true,
            'provider' => PartnerApp::query()->whereKey($connection->partner_app_id)->value('name'),
            'status' => $connection->status,
            'auto_accept' => $connection->auto_accept,
            'healthy' => $problem === null,
            'problem' => $problem,
            'orders' => $orders,
        ];
    }
}
