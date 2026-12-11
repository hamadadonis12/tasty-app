<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\DropoffPoints;
use App\Events\DriverMoved;
use App\Events\DriverNearby;
use App\Models\Delivery;
use Throwable;

/**
 * "Your driver is close" (HungerStation plan D1).
 *
 * Each time a driver's position moves (DriverMoved, from the Drivers
 * module), the deliveries they are carrying to a customer are checked: the
 * first time one comes within NEARBY_METRES of its drop-off, it is marked
 * (deliveries.driver_nearby_at) and DriverNearby goes to Notifications,
 * which tells the customer. Once per delivery: the mark is set by a
 * conditional write, so two fixes arriving together send one push.
 *
 * The drop-off point is the order's (Ordering's data), asked through
 * DropoffPoints. A courtesy: nothing here may refuse a driver's location,
 * so a failure is reported and the fix stands.
 */
final class DriverApproach
{
    /** "About 500 m": a few minutes away on a moto in town. */
    public const NEARBY_METRES = 500;

    public function __construct(private readonly DropoffPoints $dropoffs) {}

    public function moved(DriverMoved $event): void
    {
        try {
            $this->check($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function check(DriverMoved $event): void
    {
        // On the way to the customer, and not yet told. Two when carried
        // together (G-124).
        $deliveries = Delivery::query()
            ->where('driver_id', $event->driverId)
            ->whereIn('stage', [DeliveryStage::PickedUp->value, DeliveryStage::ToCustomer->value])
            ->whereNull('driver_nearby_at')
            ->get(['id', 'order_id']);

        foreach ($deliveries as $delivery) {
            $point = $this->dropoffs->for((int) $delivery->getAttribute('order_id'));

            if ($point === null || self::metres($event->lat, $event->lng, $point['lat'], $point['lng']) > self::NEARBY_METRES) {
                continue;
            }

            $marked = Delivery::query()
                ->whereKey($delivery->getKey())
                ->whereNull('driver_nearby_at')
                ->update(['driver_nearby_at' => now(), 'updated_at' => now()]);

            if ($marked === 1) {
                event(new DriverNearby((int) $delivery->getAttribute('order_id'), (int) $delivery->getKey()));
            }
        }
    }

    /** Great-circle distance in metres. */
    private static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $rad = M_PI / 180;
        $a = sin(($lat2 - $lat1) * $rad / 2) ** 2
            + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lng2 - $lng1) * $rad / 2) ** 2;

        return 6_371_000.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
