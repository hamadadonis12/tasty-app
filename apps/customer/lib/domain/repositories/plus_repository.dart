import '../../api/result.dart';
import '../models/offer_zone_models.dart';
import '../models/plus_models.dart';

/// TastyLife Plus for the signed-in customer, and what points buy
/// (TastyLife Plus package). Signed in only: a guest never reaches these.
abstract class PlusRepository {
  /// The plans, the customer's membership, and whether paying is open.
  Future<Result<PlusOverview>> overview();

  /// Join and pay by mobile money; the phone is asked to approve. While
  /// paying is not open the server refuses ("coming soon").
  Future<Result<PlusOverview>> join({required String planId, required String method, required String payerPhone, required String idempotencyKey});

  /// Start the free trial (once, for a customer who never had Plus).
  Future<Result<PlusOverview>> startTrial({required String planId});

  /// Cancel: nothing more is charged, the benefits last to the end date.
  Future<Result<PlusOverview>> cancel();

  /// Buy a free-delivery voucher with points.
  Future<Result<RewardVoucherInfo>> buyFreeDeliveryVoucher({required String idempotencyKey});
}

/// The Offer zone's meal deals near a point.
abstract class OfferZoneRepository {
  Future<Result<List<MealDeal>>> mealDeals({required double lat, required double lng});
}
