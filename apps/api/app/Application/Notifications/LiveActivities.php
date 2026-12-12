<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\DriverCard;
use App\Domain\Drivers\DriverCards;
use App\Domain\Orders\OrderArrival;
use App\Domain\Orders\OrderStatus;
use App\Jobs\SendLiveActivityUpdate;
use App\Models\Delivery;
use App\Models\LiveActivityToken;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;

/**
 * iPhone Live Activities: the order card on the lock screen and in the
 * Dynamic Island, kept up to date while the app is closed.
 *
 * The app starts the card and sends its push token here
 * (PUT /customer/orders/{order}/live-activity). From then on every change of
 * the order or its delivery is sent to that token through the push service
 * (APNs, push type "liveactivity"), and the order's end closes the card and
 * forgets the token.
 *
 * What the card shows - contentState() - has exactly the fields of the
 * app's Swift ContentState (apps/customer/ios/Shared/OrderActivityAttributes
 * .swift) and of the app's own LiveOrderCardContent.toActivityState, with the
 * same wording as the app's order card, so an update from the server and one
 * from the app look the same. A test reads all three files and checks the
 * names agree (apps/customer/test/native_order_card_test.dart).
 */
final class LiveActivities
{
    /** The push data type the push service sends as a Live Activity update. */
    public const TYPE = 'live_activity';

    public function __construct(private readonly DriverCards $drivers) {}

    /**
     * Something about this order changed: update its cards, if it has any.
     * Queued after the commit, so a rolled-back change updates nothing.
     */
    public function refresh(Order $order): void
    {
        $orderId = (int) $order->getKey();

        if (! LiveActivityToken::where('order_id', $orderId)->exists()) {
            return;
        }

        DB::afterCommit(fn () => SendLiveActivityUpdate::dispatch($orderId));
    }

    /**
     * What the card says, in one language. Field names are the Swift
     * struct's (camelCase), in the same order.
     *
     * - restaurant, reference: the top row and, before a driver, the bottom row
     * - headline: the status sentence ("Burger Lab is preparing your order")
     * - status: the order's status as the API names it ("picked_up")
     * - step, stepFraction: the three-part progress bar (step())
     * - etaFrom, etaTo: the arrival window, seconds since 1970, or null
     * - onTime: true "On time", false "Running late", null when unknown
     * - driverName, vehicleModel, plate, driverAvatar: the bottom row once a
     *   driver is assigned; null before
     * - deepLink: where "Track order" opens the app
     *
     * @return array{restaurant: string, headline: string, status: string, step: int, stepFraction: float, etaFrom: float|null, etaTo: float|null, onTime: bool|null, driverName: string|null, vehicleModel: string|null, plate: string|null, driverAvatar: string|null, reference: string, deepLink: string}
     */
    public function contentState(Order $order, string $locale, ?CarbonInterface $now = null): array
    {
        $previous = App::getLocale();
        App::setLocale($locale);

        try {
            $delivery = $order->getRelationValue('delivery');
            $delivery = $delivery instanceof Delivery ? $delivery : null;
            $stage = $delivery?->getAttribute('stage');
            $stage = $stage instanceof DeliveryStage ? $stage : null;
            $finished = $order->status->isTerminal();
            $restaurant = self::restaurantName($order);

            // The same window as the order card (CustomerOrderResource::arrival):
            // none for a pickup, a scheduled order or a finished one.
            $window = $finished || $order->isScheduled() || ($order->getAttribute('fulfilment') ?? 'delivery') === 'pickup'
                ? null
                : OrderArrival::bounds(self::eta($order), $now);

            $driver = $finished ? null : $this->driver($order);
            [$step, $fraction] = self::step($order->status, $finished ? null : $stage);

            return [
                'restaurant' => $restaurant,
                'headline' => self::sentence($order, $restaurant),
                'status' => $order->status->value,
                'step' => $step,
                'stepFraction' => $fraction,
                'etaFrom' => $window === null ? null : (float) $window['from']->getTimestamp(),
                'etaTo' => $window === null ? null : (float) $window['to']->getTimestamp(),
                'onTime' => $window === null ? null : ! $window['late'],
                'driverName' => $driver === null || $driver->firstName === '' ? null : $driver->firstName,
                'vehicleModel' => $driver?->vehicleModel,
                'plate' => $driver?->plate,
                'driverAvatar' => $driver?->avatarKey,
                'reference' => (string) $order->reference,
                'deepLink' => self::deepLink($order),
            ];
        } finally {
            App::setLocale($previous);
        }
    }

    /**
     * The driver carrying the order, as the customer may see them, asked of
     * the Drivers module (DriverCards); null before one is assigned.
     */
    public function driver(Order $order): ?DriverCard
    {
        $delivery = $order->getRelationValue('delivery');
        $driverId = $delivery instanceof Delivery ? $delivery->getAttribute('driver_id') : null;

        return $driverId === null ? null : $this->drivers->forCustomer((int) $driverId);
    }

    /**
     * The delivery's arrival estimate; before there is one, the arrival by
     * the kitchen's own prep time while the food is being made (close-out,
     * the same rule as the order card); otherwise null.
     */
    public static function eta(Order $order): ?CarbonInterface
    {
        $delivery = $order->getRelationValue('delivery');
        $eta = $delivery instanceof Delivery ? $delivery->getAttribute('dropoff_eta_at') : null;
        if ($eta instanceof CarbonInterface) {
            return $eta;
        }

        $kitchen = in_array($order->status, [OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready], true)
            ? $order->getAttribute('estimated_arrival_at')
            : null;

        return $kitchen instanceof CarbonInterface ? $kitchen : null;
    }

    /** Opens the app at the order (lib/services/order_deep_link.dart). */
    public static function deepLink(Order $order): string
    {
        return 'tastylife://open/order/'.$order->public_id;
    }

    /** The restaurant's name as the order shows it. */
    public static function restaurantName(Order $order): string
    {
        $name = $order->getAttribute('restaurant_name') ?? $order->branch?->restaurant?->name;

        return trim((string) $name);
    }

    /**
     * The status sentence, the same words as the app's order card
     * (ActiveOrderCard.sentence in the customer app).
     */
    public static function sentence(Order $order, string $restaurant): string
    {
        $name = $restaurant === '' ? __('The restaurant') : $restaurant;

        if (! $order->status->isTerminal() && $order->isAwaitingPayment()) {
            return __('Waiting for your payment');
        }

        return match ($order->status) {
            OrderStatus::Placed => __('Waiting for :restaurant to accept your order', ['restaurant' => $name]),
            OrderStatus::Accepted, OrderStatus::Preparing => __(':restaurant is preparing your order', ['restaurant' => $name]),
            OrderStatus::Ready => ($order->getAttribute('fulfilment') ?? 'delivery') === 'pickup'
                ? __('Your order is ready to collect at :restaurant', ['restaurant' => $name])
                : __('Your order is ready for its driver'),
            OrderStatus::Dispatched => __('A driver is collecting your order'),
            OrderStatus::PickedUp => __('Your order is on the way'),
            OrderStatus::Delivered => __('Delivered'),
            OrderStatus::Cancelled => __('Cancelled'),
            OrderStatus::Scheduled => __('Follow your order'),
        };
    }

    /**
     * Where the order is on the card's three-part bar: which part (0, 1, 2)
     * and how much of it is filled (0...1). The parts are the gaps between
     * four moments - sent, preparing, on the way, delivered - so the part
     * being filled is the one the order is in now. Fixed steps by stage,
     * never a timer; the same table as the app (LiveOrderCard._step) and the
     * Android widget (OrderPushReceiver.stepFor).
     *
     * @return array{0: int, 1: float}
     */
    public static function step(OrderStatus $status, ?DeliveryStage $stage): array
    {
        if ($status === OrderStatus::Delivered) {
            return [2, 1.0];
        }

        if ($status === OrderStatus::Cancelled) {
            return [0, 0.0];
        }

        if ($stage === DeliveryStage::Arrived || $stage === DeliveryStage::Handover) {
            return [2, 0.9];
        }

        if ($stage === DeliveryStage::ToCustomer) {
            return [2, 0.5];
        }

        if ($stage === DeliveryStage::PickedUp) {
            return [2, 0.25];
        }

        return match ($status) {
            OrderStatus::Scheduled => [0, 0.1],
            OrderStatus::Placed => [0, 0.35],
            OrderStatus::Accepted => [0, 0.7],
            OrderStatus::Preparing => [1, 0.3],
            OrderStatus::Ready => [1, 0.65],
            OrderStatus::Dispatched => [1, 0.85],
            OrderStatus::PickedUp => [2, 0.25],
        };
    }
}
