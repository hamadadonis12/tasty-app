import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';

/// Payloads shaped exactly like the API's, decoded through the real
/// `fromJson`. Building models by constructor instead would let a mapping bug
/// pass every test.
DriverProfile profileFixture({
  String kyc = 'approved',
  bool online = true,
  bool freshLocation = true,
  bool activeDelivery = false,
  Map<String, dynamic>? documentExpiry,
}) {
  return DriverProfile.fromJson({
    'id': '11111111-1111-1111-1111-111111111111',
    'name': 'Patrick Mulumba',
    'phone': '+243900000001',
    'kyc': {
      'status': kyc,
      'permits_work': kyc == 'approved',
      'message': kyc == 'approved'
          ? 'Your account is verified.'
          : 'Your documents are being checked. We will let you know as soon as this is done.',
    },
    'availability': online ? 'online' : 'offline',
    'is_online': online,
    'vehicle': {'type': 'moto', 'label': 'Motorbike', 'plate': 'KN 4821'},
    'location': {
      'recorded_at': DateTime.now().toUtc().toIso8601String(),
      'is_fresh': freshLocation,
      'h3_cell': '88838e32c9fffff',
    },
    'has_active_delivery': activeDelivery,
    'document_expiry': ?documentExpiry,
  });
}

DispatchOffer offerFixture({
  String id = 'offer-1',
  Duration expiresIn = const Duration(seconds: 45),
  bool foodReady = false,
  int tipCentimes = 0,
}) {
  return DispatchOffer.fromJson({
    'id': id,
    'status': 'offered',
    'expires_at': DateTime.now().toUtc().add(expiresIn).toIso8601String(),
    'seconds_remaining': expiresIn.inSeconds,
    'payout_centimes': 250000,
    'pickup': {
      'restaurant': 'Burger Lab',
      'branch': 'Gombe',
      'address': 'Boulevard du 30 Juin, Gombe',
      'lat': -4.3167,
      'lng': 15.3,
      // The server sends no minutes once the food is ready (report D4).
      'preparation_minutes': foodReady ? null : 20,
      'food_ready': foodReady,
    },
    'dropoff': {'area': 'Kintambo', 'grid_distance': 2, 'eta_at': null},
    'order': {'reference': 'TL-DEMO01', 'item_count': 2},
    'tip_centimes': tipCentimes,
    'tip_currency': 'CDF',
  });
}

/// A delivery at a given stage.
///
/// The dropoff block changes shape with the stage exactly as the backend
/// changes it: an area before pickup, a full address after. That switch is the
/// privacy rule, so the fixture has to honour it or the tests would prove
/// nothing about it.
ActiveDelivery deliveryFixture({
  String stage = 'assigned',
  int attemptsRemaining = 5,
  bool locked = false,
  Map<String, dynamic>? failure,
  Map<String, dynamic>? proof,
  int tipCentimes = 0,
  int cashToCollectCentimes = 0,
  bool chatAvailable = false,
}) {
  final parsed = DeliveryStage.fromWire(stage);

  const actions = {
    'assigned': ('Start heading to the restaurant', 'toRestaurant'),
    'toRestaurant': ("I've arrived at the restaurant", 'atRestaurant'),
    'atRestaurant': ("I've collected the order", 'pickedUp'),
    'pickedUp': ('Start heading to the customer', 'toCustomer'),
    'toCustomer': ("I've arrived at the customer", 'arrived'),
    'arrived': ('Enter the customer code', 'handover'),
  };

  const labels = {
    'assigned': 'Order assigned',
    'toRestaurant': 'Heading to the restaurant',
    'atRestaurant': 'At the restaurant',
    'pickedUp': 'Order collected',
    'toCustomer': 'Heading to the customer',
    'arrived': 'At the customer',
    'handover': 'Confirming handover',
    'delivered': 'Delivered',
    'cancelled': 'Cancelled',
    'reassigned': 'Reassigned',
  };

  final action = actions[stage];

  return ActiveDelivery.fromJson({
    if (chatAvailable) 'chat': {'available': true, 'unread': 0},
    'id': 'delivery-1',
    'stage': stage,
    'stage_label': labels[stage] ?? stage,
    'primary_action': action?.$1,
    'next_stage': action?.$2,
    'payout_centimes': 250000,
    'pickup_eta_at': DateTime.now().toUtc().add(const Duration(minutes: 6)).toIso8601String(),
    'dropoff_eta_at': DateTime.now().toUtc().add(const Duration(minutes: 20)).toIso8601String(),
    'pickup': {
      'restaurant': 'Burger Lab',
      'branch': 'Gombe',
      'address': 'Boulevard du 30 Juin, Gombe',
      'lat': -4.3167,
      'lng': 15.3,
      'phone': '+243820000000',
      // Shown until the food is collected, as the API does.
      if (!parsed.hasCustomerOrder) 'code': '4821',
    },
    'dropoff': parsed.hasCustomerOrder
        ? {
            'name': 'Jérôme Kalala',
            'address': 'Avenue Kasa-Vubu 45, Kintambo',
            'instructions': 'Blue gate, ask for the concierge',
            'lat': -4.33,
            'lng': 15.29,
            'phone': '+243850000001',
          }
        : {'area': 'Kintambo', 'grid_distance': 2},
    'order': {
      'reference': 'TL-DEMO01',
      'tip_centimes': tipCentimes,
      'cash_to_collect_centimes': cashToCollectCentimes,
      'items': [
        {'name': 'Lab Classic', 'quantity': 1, 'notes': 'No pickles'},
        {'name': 'Hand-cut fries', 'quantity': 1, 'notes': null},
      ],
    },
    'handover': {'required': true, 'attempts_remaining': attemptsRemaining, 'locked': locked},
    'failure': ?failure,
    'proof': ?proof,
  });
}

DriverActivity activityFixture({String stage = 'idle', ActiveDelivery? delivery}) {
  return DriverActivity(
    stage: DeliveryStage.fromWire(stage),
    stageLabel: stage,
    delivery: delivery,
  );
}
