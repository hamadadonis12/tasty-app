<?php

declare(strict_types=1);

namespace App\Application\Realtime;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\RealtimeTransport;
use App\Events\DeliveryShown;
use App\Events\OfferMade;
use App\Events\OrderStatusShown;
use App\Events\PushRequested;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\RealtimeEvent;
use App\Support\Resilience\CircuitOpenException;
use App\Support\Resilience\Resilience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Publishes realtime events.
 *
 * Two things happen for every event: a durable row per audience, and a push
 * over whatever transport is configured. The row is what makes the polling
 * fallback complete - a client that was disconnected, or one whose socket
 * never worked, sees exactly the same sequence.
 *
 * Audiences are decided here rather than by the caller, so a new emission site
 * cannot accidentally address the wrong people.
 */
final class EventBus
{
    public const OFFER_CREATED = 'offer.created';

    public const OFFER_EXPIRED = 'offer.expired';

    public const OFFER_TAKEN = 'offer.taken';

    public const DELIVERY_ASSIGNED = 'delivery.assigned';

    public const DELIVERY_STAGE_CHANGED = 'delivery.stage_changed';

    public const ORDER_CHANGED = 'order.changed';

    public const PROMOTION_STATE_CHANGED = 'promotion.state_changed';

    public const RESTAURANT_AVAILABILITY_CHANGED = 'restaurant.availability_changed';

    public function __construct(
        private readonly RealtimeTransport $transport,
        private readonly Resilience $resilience,
    ) {}

    /**
     * A message for one person: in their inbox and as a push (audit G-121,
     * G-131).
     *
     * Modules send notifications through here, the platform's feed, rather
     * than calling the notifications module themselves (service boundaries).
     * $message is [title, body] as translation keys marked with
     * translatable(); they are translated into the person's language when
     * sent.
     *
     * @param  array{0: string, 1: string}  $message
     * @param  array<string, string>  $replace
     * @param  array<string, string>  $data  must include 'type'
     */
    public function notify(int $userId, string $app, array $message, array $replace = [], array $data = [], bool $inbox = true): void
    {
        // Notifications sends it (tracker G-181).
        event(new PushRequested($userId, $app, $message, $replace, $data, $inbox));
    }

    /** Marks a notification text for translation (lang/fr.json); returns it unchanged. */
    public static function translatable(string $key): string
    {
        return $key;
    }

    /**
     * @param  array<int, array{0: string, 1: int}>  $audiences  [type, id] pairs
     */
    public function publish(string $type, array $payload, array $audiences): void
    {
        $eventId = (string) Str::uuid();
        $now = now();

        foreach ($audiences as [$audienceType, $audienceId]) {
            RealtimeEvent::create([
                'event_id' => $eventId,
                'type' => $type,
                'audience_type' => $audienceType,
                'audience_id' => $audienceId,
                'payload' => $payload,
                'created_at' => $now,
            ]);

            /*
             * The push can fail; the event cannot.
             *
             * The durable row above is already written, so a transport outage
             * costs latency - clients fall back to polling and see the same
             * event a few seconds later. Letting it propagate would mean an
             * order failing to move to Ready because a notification could not
             * be delivered, which is a far worse outcome than a slow update.
             *
             * Guarded here rather than in each adapter so the guarantee holds
             * for every transport, including ones added later.
             */
            /*
             * Pushed after the commit, never before.
             *
             * The row above is written inside the caller's transaction and
             * disappears with it on rollback; the push used to go out
             * immediately. So an order that failed to save could still be
             * announced to a restaurant over the socket - a notification for
             * something that never happened. afterCommit runs at once when
             * there is no transaction, and not at all when it rolls back.
             */
            $this->pushAfterCommit("{$audienceType}.{$audienceId}", $type, $payload + ['event_id' => $eventId]);
        }

        /*
         * The operations console hears that something moved (G-20).
         *
         * Administrators are nobody's audience above, so their pages used to
         * reload every ten seconds whether or not anything had changed. This
         * says only "an order or a delivery changed" - the event's type and
         * id, no order, no customer, no driver - so the console knows to
         * read its pages again. Pushed only: there is no durable row, because
         * the console's own reload is its fallback.
         */
        if (in_array($type, self::OPERATIONS_EVENTS, true)) {
            $this->pushAfterCommit(RealtimeAudiences::OPERATIONS_CHANNEL, $type, ['event_id' => $eventId]);
        }
    }

    /**
     * Pushed over the socket only, with no row in the feed: a nudge that
     * something is waiting elsewhere (a call's technical messages, read from
     * the calls API). Nothing is lost when it does not arrive: the app reads
     * that place on its own as well.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, array{0: string, 1: int}>  $audiences  [type, id] pairs
     */
    public function nudge(string $type, array $payload, array $audiences): void
    {
        foreach ($audiences as [$audienceType, $audienceId]) {
            $this->pushAfterCommit("{$audienceType}.{$audienceId}", $type, $payload);
        }
    }

    /**
     * Support's chat queue: a chat changed (close-out: live support chat).
     * Its id only; the console reads the chat again. Socket only, like the
     * operations hint: the queue page also reloads on a timer.
     */
    public function supportChatChanged(string $chatPublicId): void
    {
        $this->pushAfterCommit(RealtimeAudiences::SUPPORT_CHANNEL, 'support_chat.changed', [
            'event_id' => (string) Str::uuid(),
            'chat_id' => $chatPublicId,
        ]);
    }

    /** What the operations console is told about. */
    private const OPERATIONS_EVENTS = [
        self::ORDER_CHANGED,
        self::DELIVERY_ASSIGNED,
        self::DELIVERY_STAGE_CHANGED,
        self::RESTAURANT_AVAILABILITY_CHANGED,
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    private function pushAfterCommit(string $channel, string $type, array $payload): void
    {
        DB::afterCommit(function () use ($channel, $type, $payload): void {
            try {
                /*
                 * Behind the "realtime" circuit breaker (audit G-96). With
                 * Reverb down, every push used to wait out its timeout -
                 * once per audience, inside the request. Once the breaker
                 * opens they are skipped at once; clients poll meanwhile.
                 */
                $this->resilience->guard('realtime', fn () => $this->transport->publish($channel, $type, $payload));
            } catch (CircuitOpenException) {
                // Already reported when it opened; not once per event.
            } catch (Throwable $e) {
                Log::warning('Realtime push failed; the event is still durable and pollable.', [
                    'type' => $type,
                    'transport' => $this->transport->name(),
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    public function offerCreated(Driver $driver, Delivery $delivery): void
    {
        // The driver only. A pending offer is not the restaurant's business
        // until somebody accepts it.
        $this->publish(self::OFFER_CREATED, [
            'delivery_id' => $delivery->public_id,
            'expires_at' => $delivery->offers()->where('driver_id', $driver->id)
                ->latest('id')->first()?->expires_at?->toIso8601String(),
        ], [['driver', $driver->id]]);

        // Notifications decides whether to wake the phone (G-181).
        event(new OfferMade((int) $driver->id, (int) $delivery->id));
    }

    public function offerTaken(Driver $loser, Delivery $delivery): void
    {
        $this->publish(self::OFFER_TAKEN, [
            'delivery_id' => $delivery->public_id,
        ], [['driver', $loser->id]]);
    }

    /**
     * The driver's offer ran out (audit NF-043). Phones used to rely on their
     * own clock to drop it; one with a wrong clock kept showing it.
     */
    public function offerExpired(Driver $driver, Delivery $delivery): void
    {
        $this->publish(self::OFFER_EXPIRED, [
            'delivery_id' => $delivery->public_id,
        ], [['driver', $driver->id]]);
    }

    public function deliveryAssigned(Delivery $delivery): void
    {
        $this->publish(self::DELIVERY_ASSIGNED, [
            'delivery_id' => $delivery->public_id,
            'order_reference' => $delivery->order->reference,
        ], $this->deliveryAudiences($delivery));

        // The driver's name on the customer's lock-screen card.
        $this->liveActivity($delivery);
    }

    public function deliveryStageChanged(Delivery $delivery, string $from, string $to): void
    {
        $this->publish(self::DELIVERY_STAGE_CHANGED, [
            'delivery_id' => $delivery->public_id,
            'from' => $from,
            'to' => $to,
        ], $this->deliveryAudiences($delivery));

        // "On its way", "Your driver has arrived" on the lock-screen card.
        $this->liveActivity($delivery);
    }

    private function liveActivity(Delivery $delivery): void
    {
        $order = $delivery->getRelationValue('order');

        if ($order instanceof Order) {
            // Notifications updates the lock-screen card (G-181).
            event(new DeliveryShown((int) $order->id));
        }
    }

    public function orderChanged(Order $order, ?string $from, string $to): void
    {
        $audiences = [
            ['branch', $order->branch_id],
            ['restaurant', $order->branch->restaurant_id],
            // The customer waiting for it. Their own order only - the audience
            // is their customer id, so no poll can widen into anyone else's.
            ['customer', $order->customer_id],
        ];

        // An order still waiting for its mobile-money payment is the
        // customer's alone (tracker RM-21): its restaurant hears of it once
        // the payment is confirmed, as a new order.
        if ($order->isAwaitingPayment()) {
            $audiences = [['customer', $order->customer_id]];
        }

        if ($order->delivery?->driver_id !== null) {
            $audiences[] = ['driver', $order->delivery->driver_id];
        }

        $this->publish(self::ORDER_CHANGED, [
            'order_id' => $order->public_id,
            'reference' => $order->reference,
            'from' => $from,
            'to' => $to,
        ], $audiences);

        // Notifications decides whether it is worth a push (G-181).
        event(new OrderStatusShown((int) $order->id, $to));
    }

    /**
     * Something about an order changed without its status moving: an item
     * taken off, a delivery that failed, a hold released (audit G-131). Every
     * screen showing it refetches; no push is sent from here - the caller
     * decides whether the change is worth waking someone for.
     */
    public function orderUpdated(Order $order, string $change): void
    {
        $audiences = [
            ['branch', $order->branch_id],
            ['restaurant', (int) $order->getRelationValue('branch')?->getAttribute('restaurant_id')],
            ['customer', $order->customer_id],
        ];

        $this->publish(self::ORDER_CHANGED, [
            'order_id' => $order->public_id,
            'reference' => $order->reference,
            'from' => $order->status->value,
            'to' => $order->status->value,
            'change' => $change,
        ], $audiences);
    }

    public function restaurantAvailabilityChanged(Branch $branch): void
    {
        $this->publish(self::RESTAURANT_AVAILABILITY_CHANGED, [
            'branch_id' => $branch->public_id,
        ], [['branch', $branch->id], ['restaurant', $branch->restaurant_id]]);
    }

    public function promotionStateChanged(int $restaurantId, string $promotionPublicId, string $to): void
    {
        $this->publish(self::PROMOTION_STATE_CHANGED, [
            'promotion_id' => $promotionPublicId,
            'state' => $to,
        ], [['restaurant', $restaurantId]]);
    }

    /**
     * The driver's position moved: the customer whose order they carry is
     * nudged, so the tracking map moves at once instead of at the next
     * check. Socket only and identifiers only, like everything on the
     * socket (RealtimeAudiences): the app reads the position from the
     * tracking API, which applies the usual rules (the current position
     * only, only while the delivery is under way).
     */
    public function driverMoved(int $driverId): void
    {
        $working = array_values(array_map(
            fn (DeliveryStage $s): string => $s->value,
            array_filter(DeliveryStage::cases(), fn (DeliveryStage $s): bool => $s->isActive() && $s !== DeliveryStage::OfferPending),
        ));

        $deliveries = Delivery::query()
            ->where('driver_id', $driverId)
            ->whereIn('stage', $working)
            ->with('order:id,public_id,customer_id')
            ->limit(5)
            ->get(['id', 'public_id', 'order_id']);

        foreach ($deliveries as $delivery) {
            $order = $delivery->getRelationValue('order');
            if (! $order instanceof Order) {
                continue;
            }

            $this->nudge('driver.location', [
                'order_id' => $order->public_id,
                'delivery_id' => $delivery->public_id,
            ], [['customer', (int) $order->customer_id]]);
        }
    }

    /**
     * Who is entitled to hear about this delivery.
     *
     * The assigned driver, the branch, the restaurant, and the customer whose
     * order it is. Deliberately not other drivers - a driver learning the
     * progress of deliveries that are not theirs is a map of everyone else's
     * work - and deliberately not other customers.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    private function deliveryAudiences(Delivery $delivery): array
    {
        $audiences = [
            ['branch', $delivery->order->branch_id],
            ['restaurant', $delivery->order->branch->restaurant_id],
            ['customer', $delivery->order->customer_id],
        ];

        if ($delivery->driver_id !== null) {
            $audiences[] = ['driver', $delivery->driver_id];
        }

        return $audiences;
    }
}
