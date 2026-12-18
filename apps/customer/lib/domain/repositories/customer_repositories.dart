import '../../api/result.dart';
import '../models/notification_models.dart';
import '../models/browse_models.dart';
import '../models/catalogue_models.dart';
import '../models/checkout_models.dart';
import '../models/customer_models.dart';
import '../models/order_models.dart';

/// The one-time code challenge the backend issued.
///
/// [code] is non-null only when the backend deliberately echoed it back, which
/// it does only in local and testing. It is carried here so the sign-in screen
/// can show it *labelled as simulated*; a build without the matching
/// dart-define never renders it at all.
class OtpChallenge {
  const OtpChallenge({
    required this.sent,
    required this.simulated,
    this.expiresAt,
    this.resendAfter,
    this.code,
    this.registrationId,
  });

  factory OtpChallenge.fromJson(Map<String, dynamic> json) => OtpChallenge(
        sent: json['sent'] as bool? ?? false,
        simulated: json['simulated'] as bool? ?? false,
        expiresAt: DateTime.tryParse(json['expires_at'] as String? ?? '')?.toLocal(),
        resendAfter: DateTime.tryParse(json['resend_after'] as String? ?? '')?.toLocal(),
        code: json['code'] as String?,
        registrationId: json['registration_id'] as String?,
      );

  final bool sent;

  /// The backend logged the code instead of sending it. The screen has to say
  /// so - letting someone wait for an SMS that is never coming is worse than
  /// telling them there is no provider.
  final bool simulated;

  final DateTime? expiresAt;
  final DateTime? resendAfter;
  final String? code;

  /// Sign-up only: which registration this code belongs to. Sent back with
  /// the code so someone who restarts the sign-up for the same number cannot
  /// have this person's code complete *their* registration (audit G-168).
  final String? registrationId;

  int get resendInSeconds {
    if (resendAfter == null) return 0;
    final remaining = resendAfter!.difference(DateTime.now()).inSeconds;
    return remaining < 0 ? 0 : remaining;
  }
}

/// A verified session: who the customer is, and the token that proves it.
class AuthSession {
  const AuthSession({required this.customer, required this.token, this.address});

  final CustomerProfile customer;
  final String token;

  /// The address created during registration, when one was supplied.
  final CustomerAddress? address;
}

/// Everything the app collects before a registration code is requested.
class SignupDraft {
  const SignupDraft({
    required this.firstName,
    required this.lastName,
    required this.email,
    required this.phone,
    this.address,
    this.termsVersion,
    this.heardFrom,
  });

  /// The terms and privacy policy the customer accepted (audit G-116).
  static const currentTermsVersion = '2026-12';

  final String? termsVersion;

  /// Where they heard of TastyLife, if they answered.
  final String? heardFrom;

  final String firstName;
  final String lastName;
  final String email;
  final String phone;
  final AddressDraft? address;

  Map<String, dynamic> toJson() => {
        'first_name': firstName,
        'last_name': lastName,
        'email': email,
        'phone': phone,
        if (address != null) 'address': address!.toJson(),
        'terms_version': ?termsVersion,
        'heard_from': ?heardFrom,
      };
}

/// An address being entered, before the backend has given it an id.
class AddressDraft {
  const AddressDraft({
    required this.address,
    required this.lat,
    required this.lng,
    this.label,
    this.commune,
    this.neighbourhood,
    this.building,
    this.unit,
    this.floor,
    this.landmark,
    this.instructions,
  });

  final String address;
  final double lat;
  final double lng;
  final String? label;
  final String? commune;
  final String? neighbourhood;
  final String? building;
  final String? unit;
  final String? floor;
  final String? landmark;
  final String? instructions;

  Map<String, dynamic> toJson() => {
        'address': address,
        'lat': lat,
        'lng': lng,
        if (label != null) 'label': label,
        if (commune != null && commune!.isNotEmpty) 'commune': commune,
        if (neighbourhood != null && neighbourhood!.isNotEmpty) 'neighbourhood': neighbourhood,
        if (building != null && building!.isNotEmpty) 'building': building,
        if (unit != null && unit!.isNotEmpty) 'unit': unit,
        if (floor != null && floor!.isNotEmpty) 'floor': floor,
        if (landmark != null && landmark!.isNotEmpty) 'landmark': landmark,
        if (instructions != null && instructions!.isNotEmpty) 'instructions': instructions,
      };
}

/// What the app knows after restoring a session on launch.
class RestoredSession {
  const RestoredSession({required this.customer, required this.addresses});

  final CustomerProfile customer;
  final List<CustomerAddress> addresses;
}

/// Signing in, registering, and the addresses that belong to an account.
abstract class AuthRepository {
  Future<Result<OtpChallenge>> requestLoginCode(String phone);

  Future<Result<AuthSession>> verifyLoginCode({
    required String phone,
    required String code,
    required String deviceName,
  });

  Future<Result<OtpChallenge>> beginSignup(SignupDraft draft);

  Future<Result<AuthSession>> verifySignup({
    required String phone,
    required String code,
    required String deviceName,
    String? registrationId,
  });

  /// Restores the session behind a stored token, or fails if it is no longer
  /// good. This is the only thing that decides whether a launch is a guest.
  Future<Result<RestoredSession>> restore();

  /// Swap the stored token for a new one when it is old enough (RM-41).
  ///
  /// A token ends thirty days after it was issued; a customer who keeps using
  /// the app gets a new one every few days and is never signed out for it.
  /// True when the token was replaced. A failure leaves the old token in
  /// place, still working.
  Future<Result<bool>> refreshTokenIfDue();

  Future<Result<void>> logout();

  /// Send a code to the account's phone to confirm a deletion (audit
  /// NF-018). Returns the code only where codes are simulated.
  Future<Result<String?>> requestDeletionCode();

  /// Delete the account for good (audit G-61), with the code just sent.
  /// Orders keep their history without the person's name; the sign-in on
  /// this phone is removed.
  Future<Result<void>> deleteAccount({required String code});

  /// Everything held about the customer, for them to keep (audit G-128).
  Future<Result<Map<String, dynamic>>> exportData();

  /// Name and email, saved on the account (audit CA-28). The phone number is
  /// the sign-in and is not changed here.
  Future<Result<CustomerProfile>> updateProfile({required String firstName, required String lastName, String? email});

  /// The in-app inbox and its settings (audit G-112).
  Future<Result<List<InboxNotification>>> notifications();

  Future<Result<void>> markNotificationsRead({String? id});

  Future<Result<NotificationSettings>> notificationSettings();

  Future<Result<NotificationSettings>> updateNotificationSettings({bool? orderUpdates, bool? offers});

  /// Favourite restaurants, kept with the account (audit G-103).
  Future<Result<List<String>>> favourites();

  Future<Result<void>> setFavourite(String restaurantId, {required bool favourite});

  Future<Result<List<CustomerAddress>>> addresses();

  Future<Result<CustomerAddress>> createAddress(AddressDraft draft, {bool makeDefault = false});

  /// Change an address the customer already saved. Partial: only the fields
  /// supplied are sent, so renaming a label cannot blank a landmark.
  Future<Result<CustomerAddress>> updateAddress(
    String addressId, {
    String? address,
    String? label,
    double? lat,
    double? lng,
    String? instructions,
  });

  Future<Result<CustomerAddress>> makeDefault(String addressId);

  Future<Result<void>> deleteAddress(String addressId);
}

/// What the server says about this version of the app (GET /app/version).
enum AppUpdate {
  /// Current, or no answer.
  none,

  /// Below the recommended version: suggest the store, let them carry on.
  available,

  /// Below the minimum version: nothing but "please update".
  required,
}

/// Where we deliver, and what is on the menu there.
///
/// Every answer comes from the backend for a specific coordinate. The app
/// never decides that a restaurant can reach somebody.
abstract class DiscoveryRepository {
  /// Whether this version of the app must be updated first (audit G-116), or
  /// may be (RM-42). A failure here never blocks the customer.
  Future<Result<AppUpdate>> versionCheck(String version);

  Future<Result<Serviceability>> serviceability({required double lat, required double lng});

  Future<Result<List<ServiceableRestaurant>>> restaurants({
    required double lat,
    required double lng,
  });

  Future<Result<BranchMenu>> menu({
    required String branchId,
    required double lat,
    required double lng,
  });

  /// Dishes matching [query] in every branch that reaches this point
  /// (audit CA-32). A dish containing any allergen in [avoid] is left out
  /// by the server (QA Q1).
  Future<Result<List<SearchDish>>> search({
    required String query,
    required double lat,
    required double lng,
    Set<String> avoid = const {},
  });

  /// A restaurant's average, rating count and newest written comments, for
  /// its Reviews tab (plan R6). Open to guests.
  Future<Result<RestaurantRatings>> ratings(String restaurantId);
  /// The offers restaurants run themselves at branches that deliver to this
  /// point (`GET /customer/deals`, close-out).
  Future<Result<List<RestaurantDeal>>> deals({
    required double lat,
    required double lng,
  });

  /// The branch within reach of this point that sells the dish, or null
  /// when none does (a marketing message that links to a dish).
  Future<Result<String?>> branchSellingDish({
    required String itemId,
    required double lat,
    required double lng,
  });
}

/// Pricing a cart, placing an order, and reading orders back.
abstract class OrderingRepository {
  /// Advisory pricing for the checkout screen. Open to guests.
  Future<Result<CartValidation>> validateCart({
    required String branchId,
    required List<CartLineRequest> lines,
    double? lat,
    double? lng,
    String? addressId,
    int? clientSubtotalCentimes,
    // 'delivery', or 'pickup' when the customer collects it (audit G-131).
    String fulfilment = 'delivery',
    // Points to spend and a discount code: the answer says what they take
    // off, or why not (tracker CA-14, audit G-127).
    int loyaltyPoints = 0,
    String? discountCode,
    // A time for later (G-124): the cart is checked for when the kitchen
    // would get it, and the answer says whether the time can be booked.
    String? scheduledFor,
    // The driver's tip, added to the amount to pay (tracker #54).
    int tipCentimes = 0,
  });

  /// The times this branch can take an order for later (G-124). Open to
  /// guests, like the cart.
  Future<Result<DeliverySlots>> deliverySlots({
    required String branchId,
    String fulfilment = 'delivery',
    String? addressId,
    double? lat,
    double? lng,
  });

  /// Tip the driver after delivery (tracker #54), paid by mobile money on
  /// [method]. The same [idempotencyKey] returns the same payment.
  Future<Result<PaymentAttempt>> tipAfterDelivery(
    String orderId, {
    required int amountCentimes,
    required String method,
    required String phone,
    required String idempotencyKey,
  });

  /// The ways to pay at checkout, and whether payments are simulated
  /// (tracker CA-14). Open to guests.
  Future<Result<PaymentOptions>> paymentOptions();

  /// Places the order. [idempotencyKey] is the caller's, deliberately: the
  /// same key has to survive a retry, and only the caller knows whether this
  /// is a retry or a new intention.
  Future<Result<CustomerOrder>> placeOrder({
    required String branchId,
    required String addressId,
    required List<CartLineRequest> lines,
    required String idempotencyKey,
    int loyaltyPoints = 0,
    String? deliveryInstructions,
    int? clientSubtotalCentimes,
    int? clientTotalCentimes,
    // The locked price from validateCart (audit G-119); the server charges
    // exactly it, or refuses with the reason and a new price.
    String? quoteId,
    // For a pickup the address is not sent (audit G-131).
    String fulfilment = 'delivery',
    // cash, mpesa, orange_money or airtel_money (tracker CA-14).
    String paymentMethod = 'cash',
    // A code the cart answer accepted (audit G-127).
    String? discountCode,
    // What the customer was shown to pay after the code and points; the
    // server refuses any other amount (tracker RM-22).
    int? clientPayableCentimes,
    // One of the times from deliverySlots, or null for now (G-124).
    String? scheduledFor,
    // The driver's tip (tracker #54).
    int tipCentimes = 0,
    // Leave it at the door; only for an order paid online (feature #41).
    bool leaveAtDoor = false,
    // Paid from the wallet, up to what there is to pay (docs/ops/wallet.md).
    int walletCentimes = 0,
  });

  /// Ask the customer's phone to pay for a mobile-money order. One payment
  /// per order: the same [idempotencyKey] returns the same payment.
  Future<Result<PaymentAttempt>> startPayment(
    String orderId, {
    required String phone,
    required String idempotencyKey,
  });

  /// A payment as it stands, to watch for the provider's answer.
  Future<Result<PaymentAttempt>> payment(String paymentId);

  Future<Result<Paged<CustomerOrder>>> history({int page = 1, int perPage = 20});

  /// The newest order still on its way, or null. Null is a normal answer.
  Future<Result<CustomerOrder?>> activeOrder();

  /// Every order on its way, newest first; empty when there is none. A
  /// customer may have a few at once (HungerStation pass).
  Future<Result<List<CustomerOrder>>> activeOrders();

  /// Cancel an order the restaurant has not accepted yet (audit CA-11).
  Future<Result<CustomerOrder>> cancelOrder(String orderId, {required String idempotencyKey});

  Future<Result<CustomerOrder>> order(String orderId);

  Future<Result<OrderTracking>> tracking(String orderId);

  /// Whether a handover code can be issued yet, without issuing one.
  Future<Result<HandoverAvailability>> handoverCodeAvailability(String orderId);

  /// Issue or rotate the code for this order's live delivery.
  ///
  /// The plaintext comes back once. It is held in memory for the session and
  /// written nowhere: not to preferences, not to analytics, not to a log.
  Future<Result<HandoverCode>> issueHandoverCode(String orderId);
}

/// Whether the customer can be shown a code yet.
class HandoverAvailability {
  const HandoverAvailability({required this.available, this.reason, this.deliveryStage});

  factory HandoverAvailability.fromJson(Map<String, dynamic> json) => HandoverAvailability(
        available: json['available'] as bool? ?? false,
        reason: json['reason'] as String?,
        deliveryStage: json['delivery_stage'] as String?,
      );

  final bool available;

  /// The backend's explanation, for the waiting state.
  final String? reason;

  final String? deliveryStage;
}

/// A code the customer reads out at the door.
class HandoverCode {
  const HandoverCode({required this.code, this.expiresAt, this.attemptsRemaining});

  factory HandoverCode.fromJson(Map<String, dynamic> json) => HandoverCode(
        code: json['code'] as String? ?? '',
        expiresAt: DateTime.tryParse(json['expires_at'] as String? ?? '')?.toLocal(),
        attemptsRemaining: json['attempts_remaining'] as int?,
      );

  final String code;
  final DateTime? expiresAt;
  final int? attemptsRemaining;

  bool get isExpired => expiresAt != null && DateTime.now().isAfter(expiresAt!);
}

/// The handover code for each live order, kept while the app runs
/// (audit NF-087).
///
/// It lived only in the tracking screen, so leaving the screen and coming
/// back meant asking for a new one - which cancels the code the customer
/// may already have read to the driver. Memory only: it is a credential and
/// is never written to the phone's storage.
class HandoverCodeKeeper {
  HandoverCodeKeeper._();

  static final Map<String, HandoverCode> _codes = {};

  static HandoverCode? forOrder(String orderId) {
    final code = _codes[orderId];
    if (code == null) return null;
    if (code.isExpired) {
      _codes.remove(orderId);
      return null;
    }
    return code;
  }

  static void keep(String orderId, HandoverCode code) => _codes[orderId] = code;

  static void forget(String orderId) => _codes.remove(orderId);

  static void clear() => _codes.clear();
}

abstract class LoyaltyRepository {
  Future<Result<LoyaltyBalance>> balance();

  Future<Result<Paged<LoyaltyEntry>>> ledger({int page = 1, int perPage = 20});

  /// The discount codes this customer can use now, for "My codes" (plan
  /// A2). With [branchId], the branch of the bag, each also says whether it
  /// works for that restaurant.
  Future<Result<List<MyDiscountCode>>> discountCodes({String? branchId});
}

/// A discount code chosen in "My codes" (plan A2), waiting for checkout.
///
/// Checkout starts with it in its code field and prices it with the rest.
/// It is let go once an order is placed, when the customer takes it out or
/// types another, and at sign-out. Memory only: a code given to one customer
/// is theirs alone.
class ChosenDiscountCode {
  ChosenDiscountCode._();

  static String? _code;

  static String? get code => _code;

  static void choose(String code) => _code = code;

  static void clear() => _code = null;
}
