<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Application\Support\ChatCustomerDirectory;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Providers\PushSender;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;

/**
 * Support chat's view of a customer and their orders (close-out). See
 * ChatCustomerDirectory.
 */
final class SupportChatCustomers implements ChatCustomerDirectory
{
    /** How many recent orders the chat panel shows. */
    private const RECENT_ORDERS = 10;

    public function profile(int $userId): ?array
    {
        $customer = Customer::query()->where('user_id', $userId)->first();
        if ($customer === null) {
            return null;
        }

        $orders = Order::query()->where('customer_id', $customer->id)
            ->with(['branch.restaurant:id,name', 'payments'])
            ->orderByDesc('id')
            ->limit(self::RECENT_ORDERS)
            ->get();

        return [
            'customer_id' => (string) $customer->public_id,
            'name' => $customer->getAttribute('name') ?? User::query()->whereKey($userId)->value('name'),
            // The language their phone last told us.
            'language' => DeviceToken::query()->where('user_id', $userId)->where('app', 'customer')->orderByDesc('last_seen_at')->value('locale'),
            'orders' => $orders->map(fn (Order $o): array => $this->order($o))->values()->all(),
        ];
    }

    public function canReceivePush(int $userId): bool
    {
        return app(PushSender::class)->isConfigured()
            && DeviceToken::query()->where('user_id', $userId)->where('app', 'customer')->whereNotNull('token')->exists();
    }

    public function ownOrder(int $userId, string $orderPublicId): ?array
    {
        $order = Order::query()->where('public_id', $orderPublicId)
            ->whereHas('customer', fn ($q) => $q->where('user_id', $userId))
            ->first(['id', 'public_id', 'reference']);

        return $order === null ? null : ['id' => (int) $order->id, 'public_id' => (string) $order->public_id, 'reference' => (string) $order->reference];
    }

    public function orderReferences(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        return Order::query()->whereIn('id', $orderIds)->get(['id', 'public_id', 'reference'])
            ->mapWithKeys(fn (Order $o): array => [(int) $o->id => ['public_id' => (string) $o->public_id, 'reference' => (string) $o->reference]])
            ->all();
    }

    public function names(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $names = User::query()->whereIn('id', $userIds)->pluck('name', 'id')->all();
        foreach (Customer::query()->whereIn('user_id', $userIds)->whereNotNull('name')->get(['user_id', 'name']) as $c) {
            $names[(int) $c->user_id] = (string) $c->getAttribute('name');
        }

        return array_map('strval', $names);
    }

    /** @return array<string, mixed> */
    private function order(Order $o): array
    {
        $paid = $o->getRelationValue('payments')?->first(
            fn (Payment $p): bool => $p->getAttribute('purpose') === Payment::FOR_ORDER && $p->status === PaymentStatus::Succeeded,
        );

        return [
            'id' => (string) $o->public_id,
            'reference' => (string) $o->reference,
            'status' => $o->status->value,
            'restaurant' => $o->getRelationValue('branch')?->getRelationValue('restaurant')?->getAttribute('name'),
            'total_minor' => (int) $o->getAttribute('total_centimes'),
            'currency' => (string) ($o->getAttribute('currency') ?? 'CDF'),
            'placed_at' => ($o->getAttribute('placed_at') ?? $o->getAttribute('created_at'))?->toIso8601String(),
            // Paid online and not already being given back: support can refund it.
            'refundable' => $paid instanceof Payment && $paid->refund_required_at === null && $paid->refunded_at === null,
            'paid_online_minor' => $paid instanceof Payment ? (int) $paid->getAttribute('amount_centimes') : 0,
        ];
    }

    public function loginOf(string $customerPublicId): ?int
    {
        $customer = Customer::query()->where('public_id', $customerPublicId)->with('user')->first();
        $user = $customer?->getRelationValue('user');

        return $user === null || $user->isDeleted() ? null : (int) $user->id;
    }
}
