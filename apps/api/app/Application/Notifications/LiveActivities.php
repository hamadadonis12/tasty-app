<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Jobs\SendLiveActivityUpdate;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\LiveActivityToken;
use App\Models\Order;
use App\Models\User;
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
 * .swift) and the same wording as the app's tracking screen, so an update
 * from the server and one from the app look the same.
 */
final class LiveActivities
{
    /** The push data type the push service sends as a Live Activity update. */
    public const TYPE = 'live_activity';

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
     * struct's: headline, status, progress, etaEpoch, driverName.
     *
     * @return array{headline: string, status: string, progress: float, etaEpoch: float|null, driverName: string|null}
     */
    public function contentState(Order $order, string $locale): array
    {
        $previous = App::getLocale();
        App::setLocale($locale);

        try {
            $delivery = $order->getRelationValue('delivery');
            $stage = $delivery instanceof Delivery ? $delivery->getAttribute('stage') : null;
            $stage = $stage instanceof DeliveryStage ? $stage : null;
            $finished = $order->status->isTerminal();

            $headline = ! $finished && $stage !== null
                ? $stage->customerLabel()
                : self::statusLabel($order->status);

            $eta = $finished || ! $delivery instanceof Delivery ? null : $delivery->getAttribute('dropoff_eta_at');
            $eta = $eta instanceof CarbonInterface ? $eta : null;
            $first = $finished ? '' : self::driverFirstName($order);

            return [
                'headline' => $headline,
                'status' => $order->status->value,
                'progress' => self::progress($order->status, $stage),
                'etaEpoch' => $eta === null ? null : (float) $eta->getTimestamp(),
                'driverName' => $first === '' ? null : $first,
            ];
        } finally {
            App::setLocale($previous);
        }
    }

    /** The delivery's driver's first name, or an empty string. */
    public static function driverFirstName(Order $order): string
    {
        $delivery = $order->getRelationValue('delivery');
        $driver = $delivery instanceof Delivery ? $delivery->getRelationValue('driver') : null;
        $user = $driver instanceof Driver ? $driver->getRelationValue('user') : null;
        $name = $user instanceof User ? trim((string) $user->getAttribute('name')) : '';

        return $name === '' ? '' : (string) strtok($name, ' ');
    }

    /** The delivery's arrival estimate, or null. */
    public static function eta(Order $order): ?CarbonInterface
    {
        $delivery = $order->getRelationValue('delivery');
        $eta = $delivery instanceof Delivery ? $delivery->getAttribute('dropoff_eta_at') : null;

        return $eta instanceof CarbonInterface ? $eta : null;
    }

    /** The order's state in the tracking screen's words (TrackingController.orderStatusLabel). */
    public static function statusLabel(OrderStatus $status): string
    {
        return match ($status) {
            OrderStatus::Scheduled => __('Scheduled'),
            OrderStatus::Placed => __('Sent to the restaurant'),
            OrderStatus::Accepted => __('The restaurant is preparing your order'),
            OrderStatus::Preparing => __('Being prepared'),
            OrderStatus::Ready => __('Ready, waiting for a driver'),
            OrderStatus::Dispatched => __('A driver is on the way to collect it'),
            OrderStatus::PickedUp => __('On the way to you'),
            OrderStatus::Delivered => __('Delivered'),
            OrderStatus::Cancelled => __('Cancelled'),
        };
    }

    /**
     * How far along, for the progress bar: fixed steps by stage, the same as
     * the app's (LiveOrderCard._progress), never a timer.
     */
    public static function progress(OrderStatus $status, ?DeliveryStage $stage): float
    {
        if ($status === OrderStatus::Delivered) {
            return 1.0;
        }

        if ($status === OrderStatus::Cancelled) {
            return 0.0;
        }

        if ($stage === DeliveryStage::Arrived || $stage === DeliveryStage::Handover) {
            return 0.95;
        }

        if ($stage === DeliveryStage::PickedUp || $stage === DeliveryStage::ToCustomer) {
            return 0.8;
        }

        return match ($status) {
            OrderStatus::Scheduled => 0.05,
            OrderStatus::Placed => 0.1,
            OrderStatus::Accepted => 0.25,
            OrderStatus::Preparing => 0.4,
            OrderStatus::Ready => 0.55,
            OrderStatus::Dispatched => 0.65,
            OrderStatus::PickedUp => 0.8,
            default => 0.1,
        };
    }
}
