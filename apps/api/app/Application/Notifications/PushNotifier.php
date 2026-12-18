<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Application\Features\FeatureFlags;
use App\Domain\Notifications\OrderUpdatePreferences;
use App\Domain\Orders\OrderStatus;
use App\Events\CallRinging;
use App\Events\CallStopped;
use App\Events\DeliveryShown;
use App\Events\DriverNearby;
use App\Events\OfferMade;
use App\Events\OrderEstimateChanged;
use App\Events\OrderStatusShown;
use App\Events\PushRequested;
use App\Events\SupportCaseChanged;
use App\Jobs\SendCallPush;
use App\Jobs\SendPushNotification;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Which events reach a locked phone.
 *
 * A short list on purpose. Every realtime event already reaches an open app;
 * a push is for the moments worth waking someone for - their order has
 * reached the restaurant (QA TL-055: without it the customer had no word
 * that it went through), has been accepted, has left, is nearly there, has
 * arrived, or was cancelled; a driver has an offer that will expire.
 * "Ready" for a delivery is kept in the inbox without a push (staging
 * report Q6: the inbox skipped that step); it is not worth waking someone
 * who cannot collect it.
 *
 * Queued after the commit, so a rolled-back change never notifies anyone.
 */
final class PushNotifier
{
    public function __construct(
        private readonly FeatureFlags $flags,
        private readonly LiveActivities $liveActivities,
        private readonly OrderUpdatePreferences $preferences,
    ) {}

    /**
     * The order or its delivery moved: its iPhone Live Activities follow,
     * whatever the customer's push settings - the card is one they started
     * themselves, and it says nothing a notification would not.
     */
    public function liveActivity(Order $order): void
    {
        $this->liveActivities->refresh($order);

        // The sweep for changes no event announces need not send this again
        // (orders:refresh-live-cards, docs/ops/live-updates.md).
        $orderId = (int) $order->getKey();
        DB::afterCommit(fn () => $this->liveActivities->remember($orderId));
    }

    /*
     * What the realtime feed announces (tracker G-181). The feed, a platform
     * service, used to call this class; it now announces, and Notifications
     * decides here what reaches a locked phone. In-process and at once,
     * inside whatever transaction the announcement was made in; the pushes
     * themselves are still queued after the commit.
     */

    public function onPushRequested(PushRequested $event): void
    {
        $this->notify($event->userId, $event->app, $event->message, $event->replace, $event->data, $event->inbox);
    }

    public function onOfferMade(OfferMade $event): void
    {
        $driver = Driver::query()->find($event->driverId);
        $delivery = Delivery::query()->find($event->deliveryId);

        if ($driver !== null && $delivery !== null) {
            $this->offerCreated($driver, $delivery);
        }
    }

    /**
     * An in-app call rings the other person's phones, even with the app
     * closed (docs/ops/in-app-calls.md). Not kept in the inbox, and like
     * every push it obeys the push-notifications switch.
     */
    public function onCallRinging(CallRinging $event): void
    {
        if (! $this->flags->active('push-notifications', User::find($event->calleeUserId))) {
            return;
        }

        DB::afterCommit(fn () => SendCallPush::dispatch($event->calleeUserId, $event->app, 'call.incoming', [
            'call_id' => $event->callId,
            'caller' => $event->callerRole,
            'caller_name' => $event->callerName,
            'order_reference' => $event->orderReference,
        ], $event->ringingUntil));
    }

    /** The call stopped ringing: phones still showing it take it down. */
    public function onCallStopped(CallStopped $event): void
    {
        if (! $this->flags->active('push-notifications', User::find($event->calleeUserId))) {
            return;
        }

        DB::afterCommit(fn () => SendCallPush::dispatch($event->calleeUserId, $event->app, 'call.ended', [
            'call_id' => $event->callId,
            'status' => $event->status,
        ], now()->addMinutes(2)->toIso8601String()));
    }

    public function onDeliveryShown(DeliveryShown $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order !== null) {
            $this->liveActivity($order);
        }
    }

    /**
     * The driver is about 500 m from the drop-off (plan D1): once per
     * delivery, as an order update - kept in the inbox, pushed unless the
     * customer turned order updates off. A tap opens the order's tracking
     * (`order_id`); the type is its own so the lock-screen card, which
     * follows `order.changed`, is left as it is.
     */
    public function onDriverNearby(DriverNearby $event): void
    {
        $order = Order::query()->find($event->orderId);

        // Still on its way: not delivered or cancelled in the meantime.
        if ($order === null || ! in_array($order->status, [OrderStatus::Dispatched, OrderStatus::PickedUp], true)) {
            return;
        }

        $this->sendOrderMessage($order, $order->status->value, [
            self::translatable('Your driver is close'),
            self::translatable('Order :reference is nearly there. Have your code ready.'),
        ], 'order.driver_nearby');
    }

    /**
     * Support moved a customer's case on, or answered it (plan S3): kept in
     * the inbox, and pushed unless the customer turned order updates off -
     * a case is about one of their orders, so it follows the same switch.
     * A tap opens My cases (`support.case_changed`, with the case's id).
     */
    public function onSupportCaseChanged(SupportCaseChanged $event): void
    {
        $message = match (true) {
            $event->change === 'reply' => [self::translatable('Support replied'), self::translatable('Support answered your request :reference.')],
            in_array($event->status, ['investigating', 'acknowledged'], true) => [self::translatable('We are looking into it'), self::translatable('Our team is looking into your case :reference.')],
            $event->status === 'resolved' => [self::translatable('Case resolved'), self::translatable('Your case :reference is resolved. See how in My cases.')],
            $event->status === 'rejected' => [self::translatable('Case closed'), self::translatable('Your case :reference is closed. See why in My cases.')],
            default => null,
        };

        if ($message === null) {
            return;
        }

        $replace = ['reference' => $event->reference];
        $data = [
            'type' => 'support.case_changed',
            'case_id' => $event->caseId,
            'case_kind' => $event->kind,
            'status' => $event->status,
            'reference' => $event->reference,
        ];

        // Kept in the inbox whatever the push settings (audit G-112).
        $this->keep($event->userId, $message, $replace, $data);

        if (! $this->preferences->wantsOrderUpdates($event->userId)) {
            return;
        }

        $this->queue($event->userId, 'customer', $message, $replace, $data);
    }

    /** The kitchen's prep time moved the arrival window (close-out). */
    public function onOrderEstimateChanged(OrderEstimateChanged $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order === null) {
            return;
        }

        // The kitchen reported a real delay (POS or kitchen portal): the
        // customer hears it from us before they start wondering.
        if ($event->delayMinutes >= 5 && in_array($order->status, [OrderStatus::Accepted, OrderStatus::Preparing], true)) {
            $this->sendOrderMessage($order, $order->status->value, [
                self::translatable('Running a little late'),
                self::translatable(':restaurant needs a little more time for order :reference. The new time is in the app.'),
            ]);
        }

        $this->liveActivity($order);
    }

    public function onOrderStatusShown(OrderStatusShown $event): void
    {
        $order = Order::query()->find($event->orderId);

        if ($order !== null) {
            $this->orderChanged($order, $event->to);
        }
    }

    public function orderChanged(Order $order, string $to): void
    {
        // A pickup order's "ready" is the moment to come to the counter, and
        // its "delivered" is the customer collecting it (audit G-131).
        $pickup = $order->getAttribute('fulfilment') === 'pickup';

        $message = match (true) {
            $pickup && $to === OrderStatus::Ready->value => [self::translatable('Ready to collect'), self::translatable('Order :reference is ready at :restaurant. Show the reference at the counter.')],
            $pickup && $to === OrderStatus::Delivered->value => [self::translatable('Collected'), self::translatable('You collected order :reference. Enjoy your meal!')],
            // Placed, or booked for later, by mobile money and not paid yet:
            // the restaurant does not have it until it is (tracker RM-21).
            $order->isAwaitingPayment() && in_array($to, [OrderStatus::Placed->value, OrderStatus::Scheduled->value], true) => [self::translatable('Waiting for payment'), self::translatable('Order :reference is waiting for your payment. :restaurant gets it once it is paid.')],
            default => $this->orderMessage($to),
        };

        // Ready for its driver: in the inbox, so the steps read in full
        // there, but no push (report Q6).
        if (! $pickup && $to === OrderStatus::Ready->value) {
            $this->sendOrderMessage($order, $to, [
                self::translatable('Ready for its driver'),
                self::translatable('Order :reference is ready at :restaurant and waiting for its driver.'),
            ], push: false);
            $this->liveActivity($order);

            return;
        }

        $this->sendOrderMessage($order, $to, $message);
        $this->liveActivity($order);
    }

    /**
     * Tell a person something, in their inbox and (unless they opted out of
     * order updates) on their locked phone.
     *
     * For events outside the order lifecycle: an item taken off an order, a
     * failed delivery, a driver document about to expire (audit G-121,
     * G-131). Title and body are translation keys rendered per device.
     *
     * @param  array{0: string, 1: string}  $message
     * @param  array<string, string>  $replace
     * @param  array<string, string>  $data  must include 'type'
     */
    public function notify(int $userId, string $app, array $message, array $replace, array $data, bool $inbox = true): void
    {
        if ($inbox) {
            $this->keep($userId, $message, $replace, $data);
        }

        $this->queue($userId, $app, $message, $replace, $data);
    }

    /** @return array{0: string, 1: string}|null */
    private function orderMessage(string $to): ?array
    {
        return match ($to) {
            /*
             * The order reached the restaurant (QA TL-055): placed and paid
             * or cash, a mobile-money payment that has just landed, or an
             * order for later released to the kitchen.
             */
            OrderStatus::Placed->value => [self::translatable('Order placed'), self::translatable(':restaurant has your order.')],
            OrderStatus::Scheduled->value => [self::translatable('Order scheduled'), self::translatable('Order :reference is booked. :restaurant gets it in time for the time you chose.')],
            OrderStatus::Accepted->value => [self::translatable('Order accepted'), self::translatable(':restaurant has accepted order :reference.')],
            OrderStatus::Preparing->value => [self::translatable('Being prepared'), self::translatable(':restaurant is preparing your order.')],
            OrderStatus::PickedUp->value => [self::translatable('On the way to you'), self::translatable('Order :reference has left the restaurant.')],
            OrderStatus::Delivered->value => [self::translatable('Delivered'), self::translatable('Order :reference was delivered. Enjoy your meal!')],
            OrderStatus::Cancelled->value => [self::translatable('Order cancelled'), self::translatable('Order :reference was cancelled.')],
            default => null,
        };
    }

    /**
     * @param  array{0: string, 1: string}|null  $message
     * @param  string  $type  'order.changed' for a new status; the apps' lock-screen card follows those only
     */
    private function sendOrderMessage(Order $order, string $to, ?array $message, string $type = 'order.changed', bool $push = true): void
    {
        $customer = $order->customer;
        $userId = $customer?->user_id;

        if ($message === null || $userId === null) {
            return;
        }

        $replace = ['restaurant' => $order->branch->restaurant->name, 'reference' => $order->reference];

        /*
         * What a closed app needs to bring its lock-screen card and home
         * screen widget up to date: the restaurant, the reference, the
         * delivery's estimate and driver (Android), and the card's whole
         * state for an iPhone's widget (LiveActivities::pushData).
         */
        $data = $this->liveActivities->pushData($order, $type, $to);
        $data['restaurant'] = (string) $replace['restaurant'];

        // Kept in the inbox whatever the push settings (audit G-112); the
        // card's state is for the closed app only, not for the inbox.
        $this->keep((int) $userId, $message, $replace, array_diff_key($data, ['card_state' => true]));

        // A customer who turned order updates off gets no push for them.
        if (! $push || $customer->getAttribute('notify_order_updates') === false) {
            return;
        }

        $this->queue($userId, 'customer', $message, $replace, $data);
    }

    public function offerCreated(Driver $driver, Delivery $delivery): void
    {
        /*
         * Expires with the offer (RM-47). A phone that only comes back into
         * signal after the offer has gone is not woken for it, and the push
         * service and the providers drop it at that moment.
         */
        $expiresAt = $delivery->offers()->where('driver_id', $driver->id)->latest('id')->first()?->getAttribute('expires_at');

        $this->queue($driver->user_id, 'driver', [
            self::translatable('New delivery offer'),
            self::translatable('A delivery from :restaurant is waiting for you. Answer before it expires.'),
        ], [
            'restaurant' => $delivery->order->branch->restaurant->name,
        ], ['type' => 'offer.created', 'delivery_id' => $delivery->public_id], $expiresAt?->toIso8601String());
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
    private function keep(int $userId, array $message, array $replace, array $data): void
    {
        DB::afterCommit(fn () => DB::table('user_notifications')->insert([
            'public_id' => (string) Str::uuid(),
            'user_id' => $userId,
            'type' => $data['type'],
            'title_key' => $message[0],
            'body_key' => $message[1],
            'replace' => json_encode($replace),
            'data' => json_encode($data),
            'created_at' => now(),
        ]));
    }

    /**
     * @param  array{0: string, 1: string}  $message
     * @param  array<string, string>  $replace
     * @param  array<string, string>  $data
     * @param  string|null  $expiresAt  when the news is stale; the push default without
     */
    private function queue(int $userId, string $app, array $message, array $replace, array $data, ?string $expiresAt = null): void
    {
        if (! $this->flags->active('push-notifications', User::find($userId))) {
            return;
        }

        DB::afterCommit(fn () => SendPushNotification::dispatch($userId, $app, $message[0], $message[1], $replace, $data, null, $expiresAt));
    }
}
