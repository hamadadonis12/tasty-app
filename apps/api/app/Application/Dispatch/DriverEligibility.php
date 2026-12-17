<?php

declare(strict_types=1);

namespace App\Application\Dispatch;

use App\Application\Cities\CashLimits;
use App\Application\Drivers\DocumentExpiry;
use App\Application\Drivers\DriverShifts;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Drivers\VehicleType;
use App\Domain\Orders\OrderPaymentMethod;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;

/**
 * Whether a driver may be offered a particular order.
 *
 * Each rule returns a named reason rather than a bare false, and the reason is
 * written to dispatch_attempt_rejections. Without that, an admin looking at an
 * order nobody took can only guess why - and "no drivers available" is the
 * least useful thing an operations console can say.
 */
final class DriverEligibility
{
    public const MANAGED = 'not_tasty_managed';

    /**
     * A fleet partner's driver whose fleet asks for booked shifts, outside
     * a shift (docs/fleet/README.md).
     */
    public const NO_SHIFT = 'no_booked_shift';

    public const SUSPENDED = 'account_suspended';

    public const KYC = 'kyc_not_approved';

    public const DOCUMENT_EXPIRED = 'document_expired';

    public const OFFLINE = 'offline';

    public const STALE_LOCATION = 'location_stale';

    public const BUSY = 'has_active_delivery';

    public const ZONE = 'outside_operational_zone';

    public const VEHICLE = 'vehicle_not_eligible';

    public const NO_VEHICLE = 'no_active_vehicle';

    public const CITY = 'other_city';

    /**
     * Holds more cash for TastyLife than their city allows, and the order is
     * paid in cash (enterprise gaps B2). Orders paid by mobile money still
     * come; cash orders come again once they hand cash in.
     */
    public const CASH_LIMIT = 'cash_limit_reached';

    /** Offered as a second order, but the first is collected, grouped already, or gone (G-124). */
    public const GROUP = 'group_not_possible';

    /**
     * With $joining, the driver is asked to add this order to that delivery
     * of theirs (grouped deliveries, tracker G-124): holding it is then not
     * "busy", as long as it is their only one and not yet collected.
     *
     * @return string|null the rejection reason, or null when eligible
     */
    public function reject(Driver $driver, Order $order, Branch $branch, ?Delivery $joining = null): ?string
    {
        // TastyLife's own drivers, and fleet partners' drivers while their
        // fleet is active and has not paused them (docs/fleet/README.md).
        if (! $driver->worksForDispatch()) {
            return self::MANAGED;
        }

        if (! $driver->isTastyManaged() && ! app(DriverShifts::class)->mayWorkNow($driver)) {
            return self::NO_SHIFT;
        }

        // Drivers work in their own city (audit G-117).
        if ((int) $driver->getAttribute('city_id') !== (int) $branch->getAttribute('city_id')) {
            return self::CITY;
        }

        // Checked here as well as in middleware: dispatch runs from a queue
        // worker, where there is no request and so no middleware to have run.
        if ($driver->user?->isSuspended()) {
            return self::SUSPENDED;
        }

        if (! $driver->kyc_status->permitsWork()) {
            return self::KYC;
        }

        // A required document has run out (audit G-121). Checked here, at
        // the moment of dispatch, as well as by the daily pass that takes
        // the driver offline - so a document expiring at midnight stops
        // offers at midnight, not when the job next runs.
        if (app(DocumentExpiry::class)->expiredRequired($driver) !== []) {
            return self::DOCUMENT_EXPIRED;
        }

        if (! $driver->isOnline()) {
            return self::OFFLINE;
        }

        if (! $driver->hasFreshLocation()) {
            return self::STALE_LOCATION;
        }

        if ($joining !== null) {
            $reason = $this->groupReason($driver, $joining);

            if ($reason !== null) {
                return $reason;
            }
        } elseif ($driver->hasActiveDelivery()) {
            return self::BUSY;
        }

        $vehicle = $driver->activeVehicle;

        if ($vehicle === null) {
            return self::NO_VEHICLE;
        }

        if (! $this->vehicleIsEligible($vehicle->type, $order)) {
            return self::VEHICLE;
        }

        if (! $this->insideZone($driver, $branch)) {
            return self::ZONE;
        }

        // Last, as it reads the cash ledger: only for an order paid in cash.
        if ($this->overCashLimit($driver, $order)) {
            return self::CASH_LIMIT;
        }

        return null;
    }

    /**
     * The same rules for a delivery's order and branch (grouped deliveries,
     * G-124), for callers that hold only the delivery.
     */
    public function rejectFor(Driver $driver, Delivery $delivery, ?Delivery $joining = null): ?string
    {
        $order = $delivery->getRelationValue('order');
        $branch = $order instanceof Order ? $order->getRelationValue('branch') : null;

        if (! $order instanceof Order || ! $branch instanceof Branch) {
            return self::GROUP;
        }

        return $this->reject($driver, $order, $branch, $joining);
    }

    public function isEligible(Driver $driver, Order $order, Branch $branch): bool
    {
        return $this->reject($driver, $order, $branch) === null;
    }

    /**
     * Whether $joining is still a delivery another order can be added to:
     * this driver's only live one, not collected yet, not grouped already.
     */
    private function groupReason(Driver $driver, Delivery $joining): ?string
    {
        $live = $driver->liveDeliveries()->get(['id', 'stage', 'group_id']);

        if ($live->count() !== 1 || (int) $live->first()?->getKey() !== (int) $joining->getKey()) {
            return self::GROUP;
        }

        $current = $live->first();
        /** @var DeliveryStage $stage */
        $stage = $current->getAttribute('stage');

        if (! in_array($stage->value, Delivery::BEFORE_PICKUP, true) || $current->getAttribute('group_id') !== null) {
            return self::GROUP;
        }

        return null;
    }

    /**
     * The driver would collect cash at the door for this order, and already
     * holds more than their city's limit.
     */
    private function overCashLimit(Driver $driver, Order $order): bool
    {
        if ($order->paymentMethod() !== OrderPaymentMethod::Cash) {
            return false;
        }

        $cityId = (int) $driver->getAttribute('city_id');
        $limits = app(CashLimits::class);

        // No limit for the city: no need to add up the ledger.
        if ($limits->forCity($cityId)['limit_minor'] === null) {
            return false;
        }

        $assessed = $limits->assess($cityId, app(DriverCash::class)->heldBy((int) $driver->getKey()));

        return $assessed['level'] === CashLimits::OVER;
    }

    private function vehicleIsEligible(VehicleType $type, Order $order): bool
    {
        $allowed = $order->allowed_vehicle_types;

        // An order that names no restriction accepts any vehicle.
        if (empty($allowed)) {
            return true;
        }

        return in_array($type->value, $allowed, true);
    }

    /**
     * A branch with no zone is unrestricted. A branch that has one requires
     * the driver's current cell to be inside it.
     */
    private function insideZone(Driver $driver, Branch $branch): bool
    {
        $zone = $branch->deliveryZone;

        if ($zone === null) {
            return true;
        }

        // A switched-off zone is not "anywhere" (audit G-141).
        if (! $zone->active) {
            return false;
        }

        $cell = $driver->currentLocation?->h3_cell;

        return $cell !== null && $zone->covers($cell);
    }
}
