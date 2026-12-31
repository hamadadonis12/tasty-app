<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Customers\CompensationPoints;
use App\Application\Deliveries\DeliveriesFollowOrder;
use App\Application\Deliveries\DriverApproach;
use App\Application\Dispatch\DeliveriesFollowDriver;
use App\Application\Growth\PlusBenefits;
use App\Application\Growth\PlusMembership;
use App\Application\Notifications\PushNotifier;
use App\Application\Orders\AutoAcceptOrders;
use App\Application\Orders\OrderFollowsDelivery;
use App\Application\Payments\PaymentsFollowOrder;
use App\Application\Risk\PromoLimits;
use App\Application\Risk\RiskRules;
use App\Application\Risk\TrustSignals;
use App\Application\Settlements\Commission;
use App\Application\Support\SupportCases;
use App\Application\Wallet\WalletFollowsOrder;
use App\Events\CallRinging;
use App\Events\CallStopped;
use App\Events\CompensationGranted;
use App\Events\DeliveryAssigned;
use App\Events\DeliveryCancelledByOperations;
use App\Events\DeliveryDelivered;
use App\Events\DeliveryFoundNoDriver;
use App\Events\DeliveryPickedUp;
use App\Events\DeliveryShown;
use App\Events\DriverChangeAsked;
use App\Events\DriverLocationMocked;
use App\Events\DriverLostApproval;
use App\Events\DriverMoved;
use App\Events\DriverNearby;
use App\Events\DriverRemovedFromDispatch;
use App\Events\FailedDeliveryResolved;
use App\Events\OfferMade;
use App\Events\OrderBecameReady;
use App\Events\OrderCancelled;
use App\Events\OrderCancelling;
use App\Events\OrderEstimateChanged;
use App\Events\OrderStatusShown;
use App\Events\PaymentFailed;
use App\Events\PlusPaymentFailed;
use App\Events\PlusPaymentSucceeded;
use App\Events\PushRequested;
use App\Events\RepeatedClaimsSeen;
use App\Events\RestaurantContractAccepted;
use App\Events\SupportCaseChanged;
use App\Events\TipConfirmed;
use App\Events\WalletPaymentRequested;
use App\Listeners\QueueDispatchForReadyOrder;
use App\Listeners\RecordTipForDriver;
use Illuminate\Support\Facades\Event;

/**
 * Who reacts to what between modules, in one place and in the order the
 * listeners run (tracker G-181, G-97; docs/architecture/service-
 * boundaries.md, "Cross-module events").
 *
 * Listed by hand rather than discovered from the code (bootstrap/app.php
 * turns discovery off): when one event has two listeners, their order is
 * part of the behaviour - a cancelled order's delivery is closed before its
 * payment is settled, as when these were direct calls - and a list keeps
 * that order fixed and readable.
 */
final class ModuleListeners
{
    /** @var array<class-string, list<class-string|array{0: class-string, 1: string}>> */
    public const LISTENERS = [
        // Held until the commit, then queued (their own classes say why).
        OrderBecameReady::class => [QueueDispatchForReadyOrder::class],
        TipConfirmed::class => [RecordTipForDriver::class],

        // Ordering -> Fulfilment, Payments: an order is cancelled.
        OrderCancelling::class => [[DeliveriesFollowOrder::class, 'lockLiveDeliveries']],
        OrderCancelled::class => [
            [DeliveriesFollowOrder::class, 'close'],
            [PaymentsFollowOrder::class, 'orderCancelled'],
            // The part paid from the wallet goes back to it (docs/ops/wallet.md).
            [WalletFollowsOrder::class, 'orderCancelled'],
            // Its promotions are given back to the phone limits (B4).
            [PromoLimits::class, 'orderCancelled'],
            // Its Plus free delivery and points voucher are given back.
            [PlusBenefits::class, 'onOrderCancelled'],
        ],

        // Ordering -> Payments: part of an order paid from the wallet, taken
        // in the placement's transaction (docs/ops/wallet.md).
        WalletPaymentRequested::class => [[WalletFollowsOrder::class, 'paymentRequested']],

        // Fulfilment -> Ordering (and, through it, Customers' loyalty).
        DeliveryAssigned::class => [[OrderFollowsDelivery::class, 'assigned']],
        DeliveryPickedUp::class => [[OrderFollowsDelivery::class, 'pickedUp']],
        DeliveryDelivered::class => [[OrderFollowsDelivery::class, 'delivered']],
        DeliveryCancelledByOperations::class => [[OrderFollowsDelivery::class, 'deliveryCancelled']],
        DeliveryFoundNoDriver::class => [[OrderFollowsDelivery::class, 'foundNoDriver']],
        FailedDeliveryResolved::class => [[OrderFollowsDelivery::class, 'failureResolved']],

        // Drivers -> Fulfilment.
        DriverRemovedFromDispatch::class => [[DeliveriesFollowDriver::class, 'closeOffers']],
        DriverLostApproval::class => [[DeliveriesFollowDriver::class, 'reassignHeldDeliveries']],
        // A driver's position moved: are they close to a customer's door? (plan D1)
        DriverMoved::class => [[DriverApproach::class, 'moved']],

        // Platform (realtime feed) -> Notifications.
        PushRequested::class => [[PushNotifier::class, 'onPushRequested']],
        OfferMade::class => [[PushNotifier::class, 'onOfferMade']],
        // ...and to Ordering: a new order at a branch that accepts
        // automatically is accepted (restaurant ops, item 3).
        OrderStatusShown::class => [[PushNotifier::class, 'onOrderStatusShown'], [AutoAcceptOrders::class, 'onOrderStatusShown']],
        DeliveryShown::class => [[PushNotifier::class, 'onDeliveryShown']],
        // Ordering -> Notifications: the kitchen's prep time moved the
        // arrival window on the lock-screen card (close-out).
        OrderEstimateChanged::class => [[PushNotifier::class, 'onOrderEstimateChanged']],

        // Fulfilment -> Notifications: the driver is close to the drop-off (plan D1).
        DriverNearby::class => [[PushNotifier::class, 'onDriverNearby']],

        // Fulfilment -> Notifications: an in-app call rings, or stops ringing.
        CallRinging::class => [[PushNotifier::class, 'onCallRinging']],
        CallStopped::class => [[PushNotifier::class, 'onCallStopped']],

        // Ordering -> Support: a restaurant asks for another driver (portal redesign).
        DriverChangeAsked::class => [[SupportCases::class, 'onDriverChangeAsked']],
        // Support -> Notifications: a customer's case moved on or was answered (plan S3).
        SupportCaseChanged::class => [[PushNotifier::class, 'onSupportCaseChanged']],
        // Catalogue -> Payments: an accepted contract sets the commission rule
        // settlements use (close-out).
        RestaurantContractAccepted::class => [[Commission::class, 'onContractAccepted']],

        // Support -> Customers: a problem settled automatically with points.
        CompensationGranted::class => [[CompensationPoints::class, 'onCompensationGranted']],
        // Payments -> Customers: a TastyLife Plus payment starts or renews
        // the membership, or ends the request (docs/ops/tastylife-plus.md).
        PlusPaymentSucceeded::class => [[PlusMembership::class, 'onPaymentSucceeded']],
        PlusPaymentFailed::class => [[PlusMembership::class, 'onPaymentFailed']],
        // Support -> Risk: a customer reporting many problems is flagged.
        RepeatedClaimsSeen::class => [[RiskRules::class, 'repeatedClaims']],
        // Payments, Drivers -> Risk: counted by the trust and safety rules (B4).
        PaymentFailed::class => [[TrustSignals::class, 'paymentFailed']],
        DriverLocationMocked::class => [[TrustSignals::class, 'driverLocationMocked']],
    ];

    public static function register(): void
    {
        foreach (self::LISTENERS as $event => $listeners) {
            foreach ($listeners as $listener) {
                Event::listen($event, $listener);
            }
        }
    }
}
