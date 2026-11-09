<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Application\Features\FeatureFlags;
use App\Domain\Orders\OrderStatus;
use App\Jobs\SendPushNotification;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Which events reach a locked phone.
 *
 * A short list on purpose. Every realtime event already reaches an open app;
 * a push is for the moments worth waking someone for - their food has been
 * accepted, has left, has arrived, or was cancelled; a driver has an offer
 * that will expire. "Ready" and "placed" are not among them: the customer
 * has just placed it, and "ready" means nothing to someone who cannot collect
 * it.
 *
 * Queued after the commit, so a rolled-back change never notifies anyone.
 */
final class PushNotifier
{
    public function __construct(private readonly FeatureFlags $flags) {}

    public function orderChanged(Order $order, string $to): void
    {
        $message = match ($to) {
            OrderStatus::Accepted->value => [self::translatable('Order accepted'), self::translatable(':restaurant has accepted order :reference.')],
            OrderStatus::Preparing->value => [self::translatable('Being prepared'), self::translatable(':restaurant is preparing your order.')],
            OrderStatus::PickedUp->value => [self::translatable('On the way to you'), self::translatable('Order :reference has left the restaurant.')],
            OrderStatus::Delivered->value => [self::translatable('Delivered'), self::translatable('Order :reference was delivered. Enjoy your meal!')],
            OrderStatus::Cancelled->value => [self::translatable('Order cancelled'), self::translatable('Order :reference was cancelled.')],
            default => null,
        };

        $userId = $order->customer?->user_id;

        if ($message === null || $userId === null) {
            return;
        }

        $this->queue($userId, 'customer', $message, [
            'restaurant' => $order->branch->restaurant->name,
            'reference' => $order->reference,
        ], ['type' => 'order.changed', 'order_id' => $order->public_id, 'status' => $to]);
    }

    public function offerCreated(Driver $driver, Delivery $delivery): void
    {
        $this->queue($driver->user_id, 'driver', [
            self::translatable('New delivery offer'),
            self::translatable('A delivery from :restaurant is waiting for you. Answer before it expires.'),
        ], [
            'restaurant' => $delivery->order->branch->restaurant->name,
        ], ['type' => 'offer.created', 'delivery_id' => $delivery->public_id]);
    }

    /**
     * Marks a translation key that is rendered later, per device.
     *
     * The key cannot go through __() here - that would translate it into
     * whatever language this request happens to be in. The translation
     * coverage test looks for this call as well as __(), so a key added here
     * still needs its French.
     */
    public static function translatable(string $key): string
    {
        return $key;
    }

    /**
     * @param  array{0: string, 1: string}  $message
     * @param  array<string, string>  $replace
     * @param  array<string, string>  $data
     */
    private function queue(int $userId, string $app, array $message, array $replace, array $data): void
    {
        if (! $this->flags->active('push-notifications', User::find($userId))) {
            return;
        }

        DB::afterCommit(fn () => SendPushNotification::dispatch($userId, $app, $message[0], $message[1], $replace, $data));
    }
}
