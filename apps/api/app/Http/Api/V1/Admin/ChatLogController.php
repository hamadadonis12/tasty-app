<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Deliveries\DeliveryCalls;
use App\Application\Deliveries\DeliveryChat;
use App\Application\Deliveries\RestaurantChat;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DeliveryChatMessage;
use App\Models\Order;
use App\Models\OrderChatMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The chat of one order between its customer and its driver, for support
 * (docs/ops/order-chat.md). Reading it is on the audit trail, with the
 * reason given. Names are first names, as the two people saw each other;
 * numbers typed into messages were hidden before they were stored.
 * Messages older than 30 days are gone. The restaurant's own threads (with
 * the driver, and its messages to the customer) come with it, as
 * `restaurant_messages`, so support sees every conversation on the order.
 */
final class ChatLogController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function forOrder(Request $request, string $order, DeliveryChat $chat): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);

        // Only an order in the administrator's cities (tracker B1; security
        // review): one elsewhere reads as an order with no chat.
        $delivery = $this->inAdminCities(Delivery::query(), 'order.branch.city_id')
            ->whereHas('order', fn ($q) => $q->where('public_id', $order))
            ->with('order')->orderByDesc('id')->first();
        $model = $delivery?->getRelationValue('order');

        if ($model === null) {
            // An order that never had a delivery has no driver chat; the
            // restaurant may still have written to the customer.
            $order = $this->inAdminCities(Order::query(), 'branch.city_id')->where('public_id', $order)->first();

            return ApiResponse::data([
                'messages' => [],
                'restaurant_messages' => $order === null ? [] : $this->restaurantThreads($order, []),
                'retention_days' => (int) config('chat.retention_days', 30),
            ]);
        }

        $messages = $chat->forSupport($model, $request->user(), isset($validated['reason']) ? (string) $validated['reason'] : null);

        $drivers = Delivery::query()->whereIn('id', $messages->pluck('delivery_id')->unique()->all())
            ->with('driver.user')->get()->keyBy('id');
        $customer = DeliveryCalls::firstName((string) ($model->getRelationValue('customer')?->getAttribute('name')
            ?? $model->customer()->value('name') ?? ''));

        return ApiResponse::data([
            'messages' => $messages->map(function (DeliveryChatMessage $m) use ($drivers, $customer): array {
                $driver = DeliveryCalls::firstName((string) ($drivers->get($m->getAttribute('delivery_id'))
                    ?->getRelationValue('driver')?->getRelationValue('user')?->getAttribute('name') ?? ''));

                return DeliveryChat::present($m, null) + [
                    'sender_name' => $m->sender_role === 'driver' ? $driver : $customer,
                    'delivery_id' => $drivers->get($m->getAttribute('delivery_id'))?->getAttribute('public_id'),
                ];
            })->values()->all(),
            'restaurant_messages' => $this->restaurantThreads($model, ['customer' => $customer]),
            'retention_days' => (int) config('chat.retention_days', 30),
        ]);
    }

    /**
     * The restaurant's messages on this order, both threads, oldest first.
     *
     * @param  array<string, string>  $names
     * @return list<array<string, mixed>>
     */
    private function restaurantThreads(Order $order, array $names): array
    {
        $messages = OrderChatMessage::query()->where('order_id', $order->getKey())->orderBy('id')->limit(1000)->get();
        if ($messages->isEmpty()) {
            return [];
        }

        $restaurant = (string) ($order->branch?->restaurant?->getAttribute('name') ?? '');
        $customer = $names['customer'] ?? DeliveryCalls::firstName((string) ($order->customer()->value('name') ?? ''));
        $drivers = Delivery::query()->whereIn('id', $messages->pluck('delivery_id')->filter()->unique()->all())
            ->with('driver.user')->get()->keyBy('id');

        return $messages->map(function (OrderChatMessage $m) use ($restaurant, $customer, $drivers): array {
            $name = match ($m->sender_role) {
                'restaurant' => $restaurant,
                'customer' => $customer,
                default => DeliveryCalls::firstName((string) ($drivers->get($m->getAttribute('delivery_id'))
                    ?->getRelationValue('driver')?->getRelationValue('user')?->getAttribute('name') ?? '')),
            };

            return RestaurantChat::present($m, null) + ['thread' => $m->thread, 'sender_name' => $name];
        })->values()->all();
    }
}
