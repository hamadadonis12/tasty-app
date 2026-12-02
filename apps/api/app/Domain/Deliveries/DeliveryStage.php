<?php

declare(strict_types=1);

namespace App\Domain\Deliveries;

/**
 * The backend-controlled delivery lifecycle.
 *
 * The Driver app renders whatever this says and never advances a stage on its
 * own. Offline and Idle describe a driver with no active delivery, so no
 * deliveries row ever holds them - they exist here because the app needs one
 * vocabulary for "what am I doing right now", and splitting it across two
 * enums would invite the phone to invent a state the server did not send.
 */
enum DeliveryStage: string
{
    // --- No active delivery ------------------------------------------------
    case Offline = 'offline';
    case Idle = 'idle';

    // --- An offer is on the table ------------------------------------------
    case OfferPending = 'offerPending';

    // --- Working the delivery ----------------------------------------------
    case Assigned = 'assigned';
    case ToRestaurant = 'toRestaurant';
    case AtRestaurant = 'atRestaurant';
    case PickedUp = 'pickedUp';
    case ToCustomer = 'toCustomer';
    case Arrived = 'arrived';
    case Handover = 'handover';

    // --- Terminal ----------------------------------------------------------
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Reassigned = 'reassigned';

    /**
     * Stages a driver may move to next, by their own action.
     *
     * Cancellation and reassignment are absent on purpose: those are
     * administrative interventions, not steps a driver can take, and they go
     * through a different entry point that demands a reason.
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::OfferPending => [self::Assigned],
            self::Assigned => [self::ToRestaurant],
            self::ToRestaurant => [self::AtRestaurant],
            self::AtRestaurant => [self::PickedUp],
            self::PickedUp => [self::ToCustomer],
            self::ToCustomer => [self::Arrived],
            self::Arrived => [self::Handover],

            // Handover does not advance by tapping. Only a verified customer
            // code moves it, which is why Delivered is not reachable here.
            self::Handover => [],

            default => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Delivered, self::Cancelled, self::Reassigned], true);
    }

    /** @return list<string> the stored values of the terminal stages */
    public static function terminalValues(): array
    {
        return array_values(array_map(
            fn (self $s): string => $s->value,
            array_filter(self::cases(), fn (self $s): bool => $s->isTerminal()),
        ));
    }

    /** Whether a delivery in this stage occupies the driver. */
    public function isActive(): bool
    {
        return ! $this->isTerminal()
            && ! in_array($this, [self::Offline, self::Idle], true);
    }

    /** Whether the driver is holding the customer's food. */
    public function hasCustomerOrder(): bool
    {
        return in_array($this, [
            self::PickedUp, self::ToCustomer, self::Arrived, self::Handover,
        ], true);
    }

    /**
     * The single action the Driver app offers in this stage.
     *
     * One per stage, by design: a screen with two filled buttons makes a
     * rider in traffic choose, and that is where mistakes come from.
     */
    public function primaryAction(): ?string
    {
        return match ($this) {
            self::Assigned => __('Start heading to the restaurant'),
            // Translated like the others (audit DA-09).
            self::ToRestaurant => __('I’ve arrived at the restaurant'),
            self::AtRestaurant => __('I’ve collected the order'),
            self::PickedUp => __('Start heading to the customer'),
            self::ToCustomer => __('I’ve arrived at the customer'),
            self::Arrived => __('Enter the customer code'),
            default => null,
        };
    }

    /**
     * What the customer reads (audit CA-27).
     *
     * The driver's own stage names - "offer pending", "confirming handover",
     * "reassigned" - mean nothing to the person waiting for their food.
     */
    public function customerLabel(): string
    {
        return match ($this) {
            self::Offline, self::Idle, self::OfferPending, self::Reassigned => __('Finding a driver'),
            self::Assigned, self::ToRestaurant => __('A driver is on the way to the restaurant'),
            self::AtRestaurant => __('Your driver is at the restaurant'),
            self::PickedUp, self::ToCustomer => __('Your order is on its way'),
            self::Arrived, self::Handover => __('Your driver has arrived'),
            self::Delivered => __('Delivered'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Offline => __('Offline'),
            self::Idle => __('Waiting for an order'),
            self::OfferPending => __('New order offered'),
            self::Assigned => __('Order assigned'),
            self::ToRestaurant => __('Heading to the restaurant'),
            self::AtRestaurant => __('At the restaurant'),
            self::PickedUp => __('Order collected'),
            self::ToCustomer => __('Heading to the customer'),
            self::Arrived => __('At the customer'),
            self::Handover => __('Confirming handover'),
            self::Delivered => __('Delivered'),
            self::Cancelled => __('Cancelled'),
            self::Reassigned => __('Reassigned'),
        };
    }
}
