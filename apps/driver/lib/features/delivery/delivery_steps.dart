import '../../domain/models/driver_models.dart';
import '../../l10n/app_localizations.dart';

/// The six steps a driver sees on the delivery sheet, in order.
///
/// Only a way of showing the server's stage: the stage still comes from the
/// server, and so do the words on the button and the next stage. This maps
/// it to a place in a fixed list so the driver can see how far along they
/// are.
enum DeliveryStep { goToRestaurant, atRestaurant, pickedUp, goToCustomer, arrived, handoverCode }

/// Where [stage] sits in the six steps; null when it is not a delivery in
/// progress (offline, idle, finished).
DeliveryStep? deliveryStepFor(DeliveryStage stage) => switch (stage) {
  DeliveryStage.assigned || DeliveryStage.toRestaurant => DeliveryStep.goToRestaurant,
  DeliveryStage.atRestaurant => DeliveryStep.atRestaurant,
  DeliveryStage.pickedUp => DeliveryStep.pickedUp,
  DeliveryStage.toCustomer => DeliveryStep.goToCustomer,
  DeliveryStage.arrived => DeliveryStep.arrived,
  DeliveryStage.handover => DeliveryStep.handoverCode,
  _ => null,
};

/// Moving to [stage] cannot be taken back, so the button for it is a swipe
/// rather than a tap: collecting the order (the restaurant hands it over and
/// the customer's address is released) and completing the delivery.
bool needsSwipeToConfirm(DeliveryStage stage) =>
    stage == DeliveryStage.pickedUp || stage == DeliveryStage.delivered;

extension DeliveryStepLabel on DeliveryStep {
  String label(AppLocalizations l) => switch (this) {
    DeliveryStep.goToRestaurant => l.stepGoToRestaurant,
    DeliveryStep.atRestaurant => l.stepAtRestaurant,
    DeliveryStep.pickedUp => l.stepPickedUp,
    DeliveryStep.goToCustomer => l.stepGoToCustomer,
    DeliveryStep.arrived => l.stepArrived,
    DeliveryStep.handoverCode => l.stepHandoverCode,
  };
}
