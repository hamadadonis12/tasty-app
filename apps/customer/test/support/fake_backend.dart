import 'dart:async';
import 'package:customer/api/api_error.dart';
import 'package:customer/api/app_config.dart';
import 'package:customer/api/result.dart';
import 'package:customer/domain/models/branch_status.dart';
import 'package:customer/data/api_browse_repository.dart';
import 'package:customer/domain/models/browse_models.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/domain/models/customer_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/domain/models/notification_models.dart';
import 'package:customer/domain/repositories/customer_repositories.dart';
import 'package:customer/features/auth/sign_in_progress.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/services/location_provider.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/local_store.dart';

/// A backend that behaves, in memory.
///
/// The journey tests drive the real screens against this: it enforces the
/// rules the API enforces - a one-time code that has to match, a cart priced
/// from its own menu, an idempotency key that makes a retry return the first
/// order - so a test can prove the app handles them without a server, a
/// database or a network.
class FakeBackend {
  FakeBackend({
    this.otp = '123456',
    this.registeredPhones = const {'+243850000001'},
  });

  final String otp;
  final Set<String> registeredPhones;

  // What the fake API has been asked to do, for tests that care.
  final List<String> calls = [];

  /// The inbox and its settings "on the server" (audit G-112).
  List<InboxNotification> inbox = [];
  NotificationSettings notificationSettings = const NotificationSettings(orderUpdates: true, offers: false);

  /// Favourite restaurants held "on the server" (audit G-103).
  final Set<String> favourites = {};

  /// What the version check answers (audit G-116): required wins.
  bool updateRequired = false;
  bool updateAvailable = false;
  final Map<String, CustomerOrder> ordersByKey = {};
  final List<CustomerOrder> orders = [];

  /// Set to make the active-order list fail (the network, say).
  ApiFailure? activeOrdersFailure;

  /// The branch's details on its menu (TL-029); none unless a test sets them.
  String? branchAddress;
  String? branchPhone;
  final List<OpeningHours> openingHours = [];
  int? minimumOrderCentimes;
  int? deliveryFeeFromCentimes;

  /// As the API's orders.max_active_per_customer: how many orders may be on
  /// their way at once (HungerStation pass).
  int maxActiveOrders = 3;

  int get activeOrderCount => orders.where((o) => o.isActive).length;

  /// The API's sentence for the limit.
  String get activeLimitMessage =>
      'You already have $maxActiveOrders orders on the way. You can order again once one of them has arrived.';

  /// Flipped by a test to make the next call fail in a specific way.
  ApiFailure? nextFailure;

  /// The bill the app said the customer confirmed (audit G-155).
  int? lastClientTotalCentimes;

  /// The quote id and fulfilment the last placement used (audits G-119, G-131).
  String? lastQuoteId;
  String lastFulfilment = 'delivery';

  /// What the app sent back with the last sign-up code (audit G-168).
  String? lastRegistrationId;

  /// The last sign-up sent, to check what went with it.
  SignupDraft? lastSignupDraft;

  /// Cart validation's answer. Tests override it to produce changes.
  CartValidation Function(List<CartLineRequest> lines)? cartAnswer;

  // --- Paying at checkout (tracker CA-14, RM-21, RM-22, audit G-127) -------

  /// What GET /customer/payment-options answers.
  PaymentOptions paymentOptions = const PaymentOptions(
    methods: [
      PaymentMethodOption(id: 'cash', label: 'Cash', prepaid: false, available: true),
      PaymentMethodOption(id: 'mpesa', label: 'M-Pesa', prepaid: true, available: true),
      PaymentMethodOption(id: 'orange_money', label: 'Orange Money', prepaid: true, available: true),
      PaymentMethodOption(id: 'airtel_money', label: 'Airtel Money', prepaid: true, available: true),
    ],
    defaultMethod: 'cash',
    simulated: false,
  );

  /// Discount codes the fake accepts, with what each takes off.
  Map<String, int> discountCodes = {'WELCOME10': 85000};

  /// What GET /customer/discount-codes answers ("My codes", plan A2), and
  /// the branch it was last asked about. A failure answers with it instead.
  List<MyDiscountCode> myCodes = const [];
  String? lastMyCodesBranchId;
  ApiFailure? myCodesFailure;

  /// What the last cart question and the last placement carried.
  int lastQuotedLoyaltyPoints = 0;
  String? lastQuotedDiscountCode;
  String? lastPaymentMethod;
  String? lastDiscountCode;
  int? lastClientPayableCentimes;
  int lastLoyaltyPoints = 0;

  /// Mobile-money payments, and how the provider answers the next one.
  final List<PaymentAttempt> payments = [];
  final Map<String, PaymentAttempt> paymentsByKey = {};
  String nextPaymentOutcome = 'succeeded';
  String? lastPaymentPhone;
  int startPaymentCalls = 0;

  // --- Orders for later (G-124), tips (#54), left at the door (#41) -------

  /// What GET /customer/branches/{branch}/slots answers. None by default,
  /// like an API that offers no ordering for later.
  DeliverySlots slots = DeliverySlots.none;

  /// The tip choices cart answers carry; null like an API without tips.
  TipOptions? tipOptions;

  /// What the last cart question and the last placement carried.
  String? lastQuotedScheduledFor;
  int lastQuotedTipCentimes = 0;
  String? lastScheduledFor;
  int lastTipCentimes = 0;
  bool lastLeaveAtDoor = false;

  /// The wallet part sent with the last order (docs/ops/wallet.md).
  int lastWalletCentimes = 0;

  /// Tips paid after delivery, and what the last one was asked with.
  final List<PaymentAttempt> tipPayments = [];
  String? lastTipMethod;

  /// The discount the fake's rules give [code], or null when it is refused.
  int? discountFor(String? code) => code == null ? null : discountCodes[code.trim().toUpperCase()];

  int placeOrderCalls = 0;

  /// Create the order, then answer as though the connection dropped.
  ///
  /// The case idempotency exists for: the backend did the work and the app
  /// never heard about it.
  bool loseNextResponse = false;

  /// What the last placement actually put on the wire, for the tests that
  /// care which ids and which note were sent.
  List<CartLineRequest> lastOrderLines = const [];
  String? lastIdempotencyKey;
  String? lastDeliveryInstructions;
  String? lastAddressId;

  /// The delivery as the tests want it.
  String deliveryStage = 'toCustomer';
  String orderStatus = 'dispatched';
  Completer<void>? holdNextRestaurants;
  List<SearchDish> searchResults = const [];

  /// Offers restaurants run themselves (close-out), each at a branch.
  List<RestaurantDeal> deals = [];

  /// Dish id => the branch within reach that sells it (marketing links).
  Map<String, String> dishBranches = {};

  /// The restaurant list a test wants instead of the four demo storefronts
  /// (fees, offers, ratings); null for the usual four.
  List<ServiceableRestaurant>? restaurantsOverride;

  /// What GET /customer/offers answers; null for the deals among the list.
  List<ServiceableRestaurant>? offerRows;

  /// What GET /customer/orders/usual answers.
  List<UsualDish> usualDishes = [];
  bool trackingActive = true;
  String? trackingDriverFirstName = 'Papy';
  double? trackingDriverLat = -4.317;
  double? trackingDriverLng = 15.301;
  int pollAfterSeconds = 5;

  /// After ordering (plan T3, T5, T7): the delivery's estimate, a masked
  /// number for the driver, and a tracking check that keeps failing.
  DateTime? trackingDropoffEtaAt;
  String? trackingDriverContact;
  ApiFailure? trackingFailure;

  /// Until when the driver can be called (calls_allowed_until). Unset, it is
  /// the server's rule: half an hour on from now while a driver carries the
  /// order, and half an hour after [finishOrder] when one did.
  DateTime? trackingCallsAllowedUntil;

  /// Order history in pages of this size; null answers with every order.
  int? historyPageSize;

  /// Every code this fake has handed out, newest last.
  final List<String> issuedHandoverCodes = [];

  bool get handoverStageReady =>
      const ['pickedUp', 'toCustomer', 'arrived', 'handover'].contains(deliveryStage);

  /// End an order the way the backend would: the order row changes status and
  /// stops being active, the delivery stops carrying a driver, and tracking
  /// reports the final state.
  void finishOrder(String status, {int awardPoints = 0}) {
    if (trackingDriverFirstName != null) {
      trackingCallsAllowedUntil ??= DateTime.now().add(const Duration(minutes: 30));
    }
    orderStatus = status;
    trackingActive = false;
    deliveryStage = status == 'delivered' ? 'delivered' : 'cancelled';
    trackingDriverFirstName = null;
    trackingDriverLat = null;
    trackingDriverLng = null;
    loyaltyPoints = awardPoints;

    for (var i = 0; i < orders.length; i++) {
      if (!orders[i].isActive) continue;

      orders[i] = CustomerOrder(
        id: orders[i].id,
        reference: orders[i].reference,
        status: status,
        isActive: false,
        restaurant: orders[i].restaurant,
        branch: orders[i].branch,
        itemCount: orders[i].itemCount,
        totalCentimes: orders[i].totalCentimes,
        placedAt: orders[i].placedAt,
        deliveredAt: status == 'delivered' ? DateTime.now() : null,
        totals: orders[i].totals,
        items: orders[i].items,
        callsAllowedUntil: trackingCallsAllowedUntil,
      );
    }
  }

  OrderTracking trackingFor(String orderId) {
    return OrderTracking(
      orderId: orderId,
      reference: 'TL-1000',
      status: orderStatus,
      isActive: trackingActive,
      pollAfterSeconds: pollAfterSeconds,
      stage: trackingDriverFirstName == null ? null : deliveryStage,
      stageLabel: trackingDriverFirstName == null ? null : 'On the way',
      driverFirstName: trackingDriverFirstName,
      driverLat: trackingDriverLat,
      driverLng: trackingDriverLng,
      driverLocationAt: trackingDriverLat == null ? null : DateTime.now(),
      dropoffEtaAt: trackingDropoffEtaAt,
      driverContact: trackingDriverContact,
      callsAllowedUntil: trackingCallsAllowedUntil ??
          (trackingActive && trackingDriverFirstName != null
              ? DateTime.now().add(const Duration(minutes: 30))
              : null),
    );
  }
  int loyaltyPoints = 0;

  /// The order the ledger's "earned" line names, when a test wants one
  /// (plan A1: "+120 points" on that order).
  String? loyaltyOrderReference;

  /// More ledger lines after that one, such as goodwill (plan S5).
  List<LoyaltyEntry> loyaltyEntries = const [];

  CustomerProfile _profile = const CustomerProfile(
    id: 'customer-1',
    firstName: 'Jérôme',
    lastName: 'Kalala',
    name: 'Jérôme Kalala',
    phone: '+243850000001',
    phoneVerified: true,
    email: 'jerome@example.cd',
  );

  final List<CustomerAddress> addresses = [];

  String? token;

  /// How many launches in a row find no signal when restoring (RM-41).
  int restoreNetworkFailures = 0;

  /// Whether the stored token is old enough to be swapped for a new one.
  bool tokenRefreshDue = false;

  static const home = CustomerAddress(
    id: 'address-1',
    label: 'Home',
    address: '12 Avenue du Commerce, Gombe',
    lat: -4.3167,
    lng: 15.3000,
    isDefault: true,
  );

  /// The four demo storefronts, by the slugs the backend seeds, each with a
  /// cuisine from the backend's list (ReferenceDataSeeder::CUISINES), which is
  /// where the category filters now get their tags (audit G-111).
  List<ServiceableRestaurant> restaurantsFor(double lat, double lng) {
    // A point far from Gombe is out of every zone, which is how the tests
    // exercise "this address is not covered".
    if (lat < -4.35) return const [];
    final override = restaurantsOverride;
    if (override != null) return override;

    return const [
      ServiceableRestaurant(
        id: 'r-burger',
        branchId: 'branch-burger',
        slug: 'burger-lab',
        name: 'Burger Lab',
        branchName: 'Gombe',
        isOpen: true,
        orderable: true,
        promoted: false,
        etaMinutes: 25,
        cuisines: [CatalogueEntry(code: 'burgers', name: 'Burgers')],
      ),
      ServiceableRestaurant(
        id: 'r-shawar',
        branchId: 'branch-shawar',
        slug: 'shawarmama',
        name: "Shawar'Mama",
        branchName: 'Bandal',
        isOpen: true,
        orderable: true,
        promoted: true,
        etaMinutes: 30,
        cuisines: [CatalogueEntry(code: 'lebanese', name: 'Lebanese')],
      ),
      ServiceableRestaurant(
        id: 'r-nice',
        branchId: 'branch-nice',
        slug: 'nice-cream',
        name: "N'ice Cream",
        branchName: 'Gombe',
        isOpen: true,
        orderable: true,
        promoted: false,
        etaMinutes: 20,
        cuisines: [CatalogueEntry(code: 'desserts', name: 'Desserts')],
      ),
      ServiceableRestaurant(
        id: 'r-sarayi',
        branchId: 'branch-sarayi',
        slug: 'chocolate-sarayi',
        name: 'Chocolate Sarayi',
        branchName: 'Ngaliema',
        isOpen: true,
        orderable: true,
        promoted: false,
        etaMinutes: 35,
        cuisines: [CatalogueEntry(code: 'desserts', name: 'Desserts')],
      ),
    ];
  }

  // --- Package 1: browse & menu (HungerStation plan F3, F5, F6, R2, R4) ----

  /// Per branch, what the restaurant list says about delivery, pictures,
  /// ratings and state. Empty by default, like an API that does not send
  /// them yet: the app must then say nothing rather than guess.
  final Map<String, int> deliveryFeeByBranch = {};
  final Map<String, int> freeDeliveryOverByBranch = {};
  final Map<String, int> smallOrderThresholdByBranch = {};
  final Map<String, String> coverUrlByBranch = {};
  final Map<String, String> logoUrlByBranch = {};
  final Map<String, ({double average, int count})> ratingByBranch = {};
  final Map<String, BranchStatus> stateByBranch = {};

  /// The menu's most ordered dishes, by id; none by default (plan R4).
  List<String> popularItemIds = const [];

  // --- Offers and reviews (HungerStation plan F4, R6) ----------------------

  /// Per branch, the offers the restaurant list carries; none by default.
  final Map<String, List<StorefrontOffer>> offersByBranch = {};

  /// The offers the menu carries, or null like an API that sends none
  /// there (the list's then stand).
  List<StorefrontOffer>? menuOffers;

  /// Per restaurant id, what GET /customer/restaurants/{id}/ratings
  /// answers; a restaurant not here has no ratings.
  final Map<String, RestaurantRatings> ratingsByRestaurant = {};

  /// Set to make the next ratings question fail.
  ApiFailure? ratingsFailure;

  /// Lets a test hold the ratings answer back.
  Completer<void>? holdNextRatings;

  /// [list] with whatever a test set above.
  List<ServiceableRestaurant> withBrowseExtras(List<ServiceableRestaurant> list) => [
        for (final r in list)
          ServiceableRestaurant(
            id: r.id,
            branchId: r.branchId,
            slug: r.slug,
            name: r.name,
            branchName: r.branchName,
            isOpen: stateByBranch[r.branchId]?.canOrder ?? r.isOpen,
            orderable: stateByBranch[r.branchId]?.canOrder ?? r.orderable,
            promoted: r.promoted,
            description: r.description,
            address: r.address,
            etaMinutes: r.etaMinutes,
            nextOpeningAt: r.nextOpeningAt,
            cuisines: r.cuisines,
            tags: r.tags,
            district: r.district,
            ratingAverage: ratingByBranch[r.branchId]?.average ?? r.ratingAverage,
            ratingCount: ratingByBranch[r.branchId]?.count ?? r.ratingCount,
            currency: r.currency,
            branchState: stateByBranch[r.branchId] ?? r.branchState,
            deliveryFeeCentimes: deliveryFeeByBranch[r.branchId] ?? r.deliveryFeeCentimes,
            freeDelivery: r.freeDelivery,
            freeDeliveryOverCentimes: freeDeliveryOverByBranch[r.branchId] ?? r.freeDeliveryOverCentimes,
            minimumOrderCentimes: r.minimumOrderCentimes,
            smallOrderThresholdCentimes: smallOrderThresholdByBranch[r.branchId] ?? r.smallOrderThresholdCentimes,
            smallOrderFeeCentimes: r.smallOrderFeeCentimes,
            logoUrl: logoUrlByBranch[r.branchId] ?? r.logoUrl,
            logoSizes: r.logoSizes,
            coverUrl: coverUrlByBranch[r.branchId] ?? r.coverUrl,
            coverSizes: r.coverSizes,
            offers: offersByBranch[r.branchId] ?? r.offers,
            source: r.source,
          ),
      ];

  static const burger = MenuItemDto(
    id: 'item-burger',
    assetKey: 'bl-cheese-burger-ek',
    name: 'Cheese Burger EK',
    priceCentimes: 850000,
    available: true,
    modifierGroups: [
      ModifierGroupDto(
        id: 'group-cooked',
        name: 'How would you like it cooked?',
        required: true,
        minSelect: 1,
        maxSelect: 1,
        modifiers: [
          ModifierDto(id: 'mod-medium', name: 'Medium', priceDeltaCentimes: 0),
          ModifierDto(id: 'mod-well', name: 'Well done', priceDeltaCentimes: 0),
        ],
      ),
      ModifierGroupDto(
        id: 'group-extras',
        name: 'Add extras',
        required: false,
        minSelect: 0,
        maxSelect: 3,
        modifiers: [
          ModifierDto(id: 'mod-cheese', name: 'Extra cheese', priceDeltaCentimes: 100000),
          ModifierDto(id: 'mod-bacon', name: 'Bacon', priceDeltaCentimes: 200000),
        ],
      ),
    ],
  );

  static const fries = MenuItemDto(
    id: 'item-wings',
    assetKey: 'bl-bone-in-wings',
    name: 'Bone-in Wings',
    priceCentimes: 400000,
    available: true,
    modifierGroups: [],
  );

  /// The branch menu, as the test wants it right now.
  ///
  /// Mutable so a test can rename an item, delist one, or give two items the
  /// same display name - the cases where resolving an order by name would
  /// quietly serve somebody the wrong food.
  late List<MenuItemDto> menuItems = [burger, fries];

  /// The branch's meal deals (audit G-125). None unless a test adds them.
  List<ComboDto> combos = const [];

  /// Menu sections after "Burgers", such as drinks and desserts for "You
  /// may also like" (plan B5). None unless a test adds them.
  List<MenuCategoryDto> moreCategories = const [];

  /// Price of one unit of a line: a combo at its bundle price, a dish at its own.
  int priceOfLine(CartLineRequest line) {
    if (line.isCombo) {
      for (final combo in combos) {
        if (combo.id == line.comboId) return combo.priceCentimes;
      }
      return 0;
    }
    return priceOf(line.itemId);
  }

  String nameOfLine(CartLineRequest line) {
    if (line.isCombo) {
      for (final combo in combos) {
        if (combo.id == line.comboId) return combo.name;
      }
      return 'Unknown combo';
    }
    return nameOf(line.itemId);
  }

  /// Price per item id, so a cart's total reflects what it actually holds.
  int priceOf(String itemId) {
    for (final item in menuItems) {
      if (item.id == itemId) return item.priceCentimes;
    }

    return 0;
  }

  String nameOf(String itemId) {
    for (final item in menuItems) {
      if (item.id == itemId) return item.name;
    }

    return 'Unknown item';
  }
}

class FakeAuthRepository implements AuthRepository {
  FakeAuthRepository(this.backend);

  final FakeBackend backend;

  @override
  Future<Result<OtpChallenge>> requestLoginCode(String phone) async {
    backend.calls.add('requestLoginCode');

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    if (!backend.registeredPhones.contains(phone)) {
      return const Failure(
        ApiFailure(
          code: ApiErrorCode.notFound,
          message: 'We could not find an account for that number.',
        ),
      );
    }

    return Success(
      OtpChallenge(
        sent: true,
        simulated: true,
        code: backend.otp,
        resendAfter: DateTime.now().add(const Duration(seconds: 60)),
      ),
    );
  }

  @override
  Future<Result<AuthSession>> verifyLoginCode({
    required String phone,
    required String code,
    required String deviceName,
  }) async {
    backend.calls.add('verifyLoginCode');

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    if (code != backend.otp) {
      return const Failure(
        ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: 'That code is not correct.',
          details: {
            'code': ['That code is not correct.'],
          },
        ),
      );
    }

    backend.token = 'token-abc';
    if (backend.addresses.isEmpty) backend.addresses.add(FakeBackend.home);

    return Success(AuthSession(customer: backend._profile, token: backend.token!));
  }

  @override
  Future<Result<OtpChallenge>> beginSignup(SignupDraft draft) async {
    backend.calls.add('beginSignup');
    backend.lastSignupDraft = draft;

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    return Success(
      OtpChallenge(sent: true, simulated: true, code: backend.otp, registrationId: 'reg-1'),
    );
  }

  @override
  Future<Result<AuthSession>> verifySignup({
    required String phone,
    required String code,
    required String deviceName,
    String? registrationId,
  }) async {
    backend.calls.add('verifySignup');
    backend.lastRegistrationId = registrationId;

    if (code != backend.otp) {
      return const Failure(
        ApiFailure(
          code: ApiErrorCode.validationFailed,
          message: 'That code is not correct.',
          details: {
            'code': ['That code is not correct.'],
          },
        ),
      );
    }

    backend.token = 'token-abc';
    if (backend.addresses.isEmpty) backend.addresses.add(FakeBackend.home);

    return Success(
      AuthSession(
        customer: backend._profile,
        token: backend.token!,
        address: backend.addresses.first,
      ),
    );
  }

  @override
  Future<Result<RestoredSession>> restore() async {
    backend.calls.add('restore');

    if (backend.restoreNetworkFailures > 0) {
      backend.restoreNetworkFailures--;
      return const Failure(
        ApiFailure(code: ApiErrorCode.network, message: 'No connection.'),
      );
    }

    if (backend.token == null) {
      return const Failure(
        ApiFailure(code: ApiErrorCode.unauthenticated, message: 'Not signed in.'),
      );
    }

    return Success(
      RestoredSession(customer: backend._profile, addresses: List.of(backend.addresses)),
    );
  }

  @override
  Future<Result<bool>> refreshTokenIfDue() async {
    if (!backend.tokenRefreshDue || backend.token == null) return const Success(false);
    backend.calls.add('refreshToken');
    backend.tokenRefreshDue = false;
    backend.token = 'token-refreshed';
    return const Success(true);
  }

  @override
  Future<Result<void>> logout() async {
    backend.calls.add('logout');
    backend.token = null;
    return const Success<void>(null);
  }

  @override
  Future<Result<String?>> requestDeletionCode() async {
    backend.calls.add('requestDeletionCode');
    return const Success('123456');
  }

  @override
  Future<Result<void>> deleteAccount({required String code}) async {
    backend.calls.add('deleteAccount:$code');

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    backend.token = null;
    return const Success<void>(null);
  }

  @override
  Future<Result<List<InboxNotification>>> notifications() async =>
      Success(List.of(backend.inbox));

  @override
  Future<Result<void>> markNotificationsRead({String? id}) async {
    backend.calls.add('markRead:${id ?? 'all'}');
    backend.inbox = [
      for (final n in backend.inbox)
        (id == null || n.id == id)
            ? InboxNotification(
                id: n.id,
                type: n.type,
                title: n.title,
                body: n.body,
                read: true,
                createdAt: n.createdAt,
                orderId: n.orderId,
                supportCaseId: n.supportCaseId,
                imageUrl: n.imageUrl,
                link: n.link,
              )
            : n,
    ];
    return const Success<void>(null);
  }

  @override
  Future<Result<NotificationSettings>> notificationSettings() async => Success(backend.notificationSettings);

  @override
  Future<Result<NotificationSettings>> updateNotificationSettings({bool? orderUpdates, bool? offers}) async {
    backend.notificationSettings = NotificationSettings(
      orderUpdates: orderUpdates ?? backend.notificationSettings.orderUpdates,
      offers: offers ?? backend.notificationSettings.offers,
    );
    return Success(backend.notificationSettings);
  }

  @override
  Future<Result<List<String>>> favourites() async {
    backend.calls.add('favourites');
    return Success(backend.favourites.toList());
  }

  @override
  Future<Result<void>> setFavourite(String restaurantId, {required bool favourite}) async {
    backend.calls.add('setFavourite:$restaurantId:$favourite');
    favourite ? backend.favourites.add(restaurantId) : backend.favourites.remove(restaurantId);
    return const Success<void>(null);
  }

  @override
  Future<Result<CustomerProfile>> updateProfile({required String firstName, required String lastName, String? email}) async {
    backend.calls.add('updateProfile');
    final name = [firstName, lastName].where((p) => p.isNotEmpty).join(' ');
    backend._profile = CustomerProfile(
      id: backend._profile.id,
      firstName: firstName,
      lastName: lastName,
      name: name,
      phone: backend._profile.phone,
      phoneVerified: backend._profile.phoneVerified,
      email: email,
    );
    return Success(backend._profile);
  }

  @override
  Future<Result<Map<String, dynamic>>> exportData() async {
    backend.calls.add('exportData');
    return const Success({'profile': {'name': 'Test'}, 'orders': [], 'addresses': [], 'loyalty': []});
  }

  @override
  Future<Result<List<CustomerAddress>>> addresses() async =>
      Success(List.of(backend.addresses));

  @override
  Future<Result<CustomerAddress>> createAddress(
    AddressDraft draft, {
    bool makeDefault = false,
  }) async {
    final address = CustomerAddress(
      id: 'address-${backend.addresses.length + 1}',
      label: draft.label,
      address: draft.address,
      lat: draft.lat,
      lng: draft.lng,
      instructions: draft.instructions,
      isDefault: makeDefault,
    );

    // As the API does: a new default takes the flag off the old one.
    if (makeDefault) {
      for (var i = 0; i < backend.addresses.length; i++) {
        final a = backend.addresses[i];
        if (!a.isDefault) continue;
        backend.addresses[i] = CustomerAddress(
          id: a.id,
          label: a.label,
          address: a.address,
          lat: a.lat,
          lng: a.lng,
          instructions: a.instructions,
        );
      }
    }

    backend.addresses.add(address);
    return Success(address);
  }

  @override
  Future<Result<CustomerAddress>> updateAddress(
    String addressId, {
    String? address,
    String? label,
    double? lat,
    double? lng,
    String? instructions,
  }) async {
    final index = backend.addresses.indexWhere((a) => a.id == addressId);
    if (index == -1) {
      return const Failure(ApiFailure(code: ApiErrorCode.notFound, message: 'Not found.'));
    }

    final existing = backend.addresses[index];
    final updated = CustomerAddress(
      id: existing.id,
      label: label ?? existing.label,
      address: address ?? existing.address,
      lat: lat ?? existing.lat,
      lng: lng ?? existing.lng,
      instructions: instructions ?? existing.instructions,
      isDefault: existing.isDefault,
    );

    backend.addresses[index] = updated;
    return Success(updated);
  }

  @override
  Future<Result<CustomerAddress>> makeDefault(String addressId) async {
    backend.calls.add('makeDefault');
    if (!backend.addresses.any((a) => a.id == addressId)) {
      return const Failure(ApiFailure(code: ApiErrorCode.notFound, message: 'Not found.'));
    }

    // As the API does: the flag moves, it is not added.
    for (var i = 0; i < backend.addresses.length; i++) {
      final a = backend.addresses[i];
      backend.addresses[i] = CustomerAddress(
        id: a.id,
        label: a.label,
        address: a.address,
        lat: a.lat,
        lng: a.lng,
        instructions: a.instructions,
        isDefault: a.id == addressId,
      );
    }

    return Success(backend.addresses.firstWhere((a) => a.id == addressId));
  }

  @override
  Future<Result<void>> deleteAddress(String addressId) async {
    backend.calls.add('deleteAddress');
    backend.addresses.removeWhere((a) => a.id == addressId);
    return const Success<void>(null);
  }
}

class FakeDiscoveryRepository implements DiscoveryRepository {
  FakeDiscoveryRepository(this.backend);

  final FakeBackend backend;

  @override
  Future<Result<AppUpdate>> versionCheck(String version) async => Success(
        backend.updateRequired
            ? AppUpdate.required
            : backend.updateAvailable
                ? AppUpdate.available
                : AppUpdate.none,
      );

  @override
  Future<Result<Serviceability>> serviceability({
    required double lat,
    required double lng,
  }) async {
    final list = backend.restaurantsFor(lat, lng);
    return Success(Serviceability(serviceable: list.isNotEmpty, branchCount: list.length));
  }

  @override
  Future<Result<List<ServiceableRestaurant>>> restaurants({
    required double lat,
    required double lng,
  }) async {
    backend.calls.add('restaurants');

    // Lets a test hold one answer back while a newer question is answered.
    final hold = backend.holdNextRestaurants;
    if (hold != null) {
      backend.holdNextRestaurants = null;
      await hold.future;
    }

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    return Success(backend.withBrowseExtras(backend.restaurantsFor(lat, lng)));
  }

  @override
  Future<Result<List<SearchDish>>> search({
    required String query,
    required double lat,
    required double lng,
    Set<String> avoid = const {},
  }) async {
    backend.calls.add(avoid.isEmpty ? 'search:$query' : 'search:$query avoid:${(avoid.toList()..sort()).join(',')}');
    return Success(backend.searchResults);
  }

  @override
  Future<Result<List<RestaurantDeal>>> deals({
    required double lat,
    required double lng,
  }) async {
    // Not recorded in calls: it is asked alongside the restaurant list, and
    // tests count those calls.
    return Success([
      for (final deal in backend.deals)
        if (backend.restaurantsFor(lat, lng).any((r) => r.branchId == deal.branchId)) deal,
    ]);
  }

  @override
  Future<Result<String?>> branchSellingDish({
    required String itemId,
    required double lat,
    required double lng,
  }) async {
    backend.calls.add('dish:$itemId');
    return Success(backend.dishBranches[itemId]);
  }

  @override
  Future<Result<BranchMenu>> menu({
    required String branchId,
    required double lat,
    required double lng,
  }) async {
    backend.calls.add('menu');

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    return Success(
      BranchMenu(
        restaurantId: 'r-burger',
        restaurantName: 'Burger Lab',
        branchId: branchId,
        branchName: 'Gombe',
        categories: [
          MenuCategoryDto(id: 'cat-1', name: 'Burgers', items: List.of(backend.menuItems)),
          ...backend.moreCategories,
        ],
        combos: List.of(backend.combos),
        address: backend.branchAddress,
        phone: backend.branchPhone,
        openingHours: List.of(backend.openingHours),
        minimumOrderCentimes: backend.minimumOrderCentimes,
        deliveryFeeFromCentimes: backend.deliveryFeeFromCentimes,
        popularItemIds: List.of(backend.popularItemIds),
        offers: backend.menuOffers,
        deals: [for (final deal in backend.deals) if (deal.branchId == branchId) deal],
      ),
    );
  }

  @override
  Future<Result<RestaurantRatings>> ratings(String restaurantId) async {
    backend.calls.add('ratings:$restaurantId');

    final hold = backend.holdNextRatings;
    if (hold != null) {
      backend.holdNextRatings = null;
      await hold.future;
    }

    final failure = backend.ratingsFailure;
    if (failure != null) {
      backend.ratingsFailure = null;
      return Failure(failure);
    }

    return Success(backend.ratingsByRestaurant[restaurantId] ?? const RestaurantRatings(average: null, count: 0));
  }
}

/// The Offers list and "Your usual", from the fake's own answers.
class FakeBrowseRepository implements BrowseRepository {
  FakeBrowseRepository(this.backend);

  final FakeBackend backend;

  @override
  Future<Result<List<ServiceableRestaurant>>> offers({required double lat, required double lng}) async {
    backend.calls.add('offers');
    final rows = backend.offerRows ??
        backend
            .restaurantsFor(lat, lng)
            .where((r) => r.offers.isNotEmpty || r.freeDelivery || r.promoted)
            .toList();
    return Success(rows);
  }

  @override
  Future<Result<List<UsualDish>>> usualDishes() async {
    backend.calls.add('usual');
    if (backend.token == null) {
      return const Failure(ApiFailure(code: ApiErrorCode.unauthenticated, message: 'Not signed in.'));
    }
    return Success(List.of(backend.usualDishes));
  }
}

class FakeOrderingRepository implements OrderingRepository {
  FakeOrderingRepository(this.backend);

  final FakeBackend backend;

  @override
  Future<Result<CartValidation>> validateCart({
    required String branchId,
    required List<CartLineRequest> lines,
    double? lat,
    double? lng,
    String? addressId,
    int? clientSubtotalCentimes,
    String fulfilment = 'delivery',
    int loyaltyPoints = 0,
    String? discountCode,
    String? scheduledFor,
    int tipCentimes = 0,
  }) async {
    backend.calls.add('validateCart');
    backend.lastFulfilment = fulfilment;
    backend.lastQuotedScheduledFor = scheduledFor;
    backend.lastQuotedTipCentimes = tipCentimes;
    backend.lastQuotedLoyaltyPoints = loyaltyPoints;
    backend.lastQuotedDiscountCode = discountCode;

    final override = backend.cartAnswer;
    if (override != null) return Success(override(lines));

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    final subtotal = lines.fold<int>(
      0,
      (sum, line) => sum + backend.priceOfLine(line) * line.quantity,
    );
    final total = subtotal + (fulfilment == 'pickup' ? 0 : 150000);

    // As many orders on the way as allowed: said by the price check, before
    // Confirm (HungerStation pass). An order for later does not count.
    final atLimit = scheduledFor == null && backend.activeOrderCount >= backend.maxActiveOrders;

    // The API's rules, small: a code takes a fixed amount off the food, and
    // points (100 centimes each) take off what food is left.
    final code = discountCode?.trim();
    final codeAmount = backend.discountFor(code);
    final discount = code == null || code.isEmpty
        ? null
        : DiscountPreview(
            code: code.toUpperCase(),
            valid: codeAmount != null,
            amountCentimes: codeAmount ?? 0,
            reason: codeAmount == null ? 'unknown' : null,
            message: codeAmount == null ? 'That discount code does not exist.' : null,
          );
    final balance = backend.loyaltyPoints;
    final enough = loyaltyPoints <= balance;
    final pointsOff = enough
        ? ((loyaltyPoints * 100).clamp(0, subtotal - (codeAmount ?? 0)) ~/ 100) * 100
        : 0;
    final loyalty = LoyaltyPreview(
      balance: balance,
      valueCentimes: balance * 100,
      requestedPoints: loyaltyPoints,
      pointsApplied: pointsOff ~/ 100,
      discountCentimes: pointsOff,
      valid: enough,
      reason: enough ? null : 'insufficient_points',
      message: enough ? null : 'You have $balance points available.',
    );

    return Success(
      CartValidation(
        discount: discount,
        loyalty: loyalty,
        payableTotalCentimes: total - (codeAmount ?? 0) - pointsOff + tipCentimes,
        tipCentimes: tipCentimes,
        tips: backend.tipOptions,
        schedule: scheduledFor == null
            ? null
            : ScheduleCheck(scheduledFor: scheduledFor, bookable: backend.slots.byStart(scheduledFor) != null),
        branchId: branchId,
        lines: lines
            .map(
              (l) => PricedLine(
                itemId: l.itemId,
                name: backend.nameOfLine(l),
                quantity: l.quantity,
                unitPriceCentimes: backend.priceOfLine(l),
                lineTotalCentimes: backend.priceOfLine(l) * l.quantity,
                modifiers: const [],
              ),
            )
            .toList(),
        subtotalCentimes: subtotal,
        // A pickup has no delivery fee (audit G-131).
        deliveryFeeCentimes: fulfilment == 'pickup' ? 0 : 150000,
        totalCentimes: total,
        deliveryFeeBasis: 'h3_grid_rings_demo_placeholder',
        changes: [
          if (atLimit)
            CartChange(type: 'active_order_limit', item: '', detail: backend.activeLimitMessage),
        ],
        orderable: !atLimit,
        quoteId: atLimit ? null : 'quote-${backend.calls.length}',
        quoteExpiresAt: DateTime.now().add(const Duration(minutes: 10)),
        fulfilment: fulfilment,
      ),
    );
  }

  @override
  Future<Result<DeliverySlots>> deliverySlots({
    required String branchId,
    String fulfilment = 'delivery',
    String? addressId,
    double? lat,
    double? lng,
  }) async {
    backend.calls.add('deliverySlots');
    return Success(backend.slots);
  }

  @override
  Future<Result<PaymentAttempt>> tipAfterDelivery(
    String orderId, {
    required int amountCentimes,
    required String method,
    required String phone,
    required String idempotencyKey,
  }) async {
    backend.calls.add('tipAfterDelivery');
    backend.lastTipMethod = method;

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    final payment = PaymentAttempt(
      id: 'payment-${backend.payments.length + 1}',
      orderId: orderId,
      status: 'processing',
      method: method,
      amountCentimes: amountCentimes,
      payer: '••••${phone.length >= 4 ? phone.substring(phone.length - 4) : phone}',
    );
    backend.payments.add(payment);
    backend.tipPayments.add(payment);

    return Success(payment);
  }

  @override
  Future<Result<PaymentOptions>> paymentOptions() async {
    backend.calls.add('paymentOptions');
    return Success(backend.paymentOptions);
  }

  @override
  Future<Result<PaymentAttempt>> startPayment(
    String orderId, {
    required String phone,
    required String idempotencyKey,
  }) async {
    backend.calls.add('startPayment');
    backend.startPaymentCalls++;
    backend.lastPaymentPhone = phone;

    final existing = backend.paymentsByKey[idempotencyKey];
    if (existing != null) return Success(existing);

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    final order = backend.orders.firstWhere((o) => o.id == orderId);
    final payment = PaymentAttempt(
      id: 'payment-${backend.payments.length + 1}',
      orderId: orderId,
      status: 'processing',
      method: backend.lastPaymentMethod ?? 'mpesa',
      amountCentimes: order.totalCentimes,
      payer: '••••${phone.length >= 4 ? phone.substring(phone.length - 4) : phone}',
      simulated: backend.paymentOptions.simulated,
    );
    backend.payments.add(payment);
    backend.paymentsByKey[idempotencyKey] = payment;

    return Success(payment);
  }

  @override
  Future<Result<PaymentAttempt>> payment(String paymentId) async {
    backend.calls.add('payment');

    final index = backend.payments.indexWhere((p) => p.id == paymentId);
    if (index < 0) {
      return const Failure(ApiFailure(code: ApiErrorCode.notFound, message: 'Not found.'));
    }

    // The provider has answered by the first time the app asks.
    final old = backend.payments[index];
    final failed = backend.nextPaymentOutcome == 'failed';
    final answered = PaymentAttempt(
      id: old.id,
      orderId: old.orderId,
      status: backend.nextPaymentOutcome,
      method: old.method,
      amountCentimes: old.amountCentimes,
      payer: old.payer,
      failureReason: failed ? 'The payment was declined on the phone.' : null,
      simulated: old.simulated,
    );
    backend.payments[index] = answered;

    return Success(answered);
  }

  @override
  Future<Result<CustomerOrder>> placeOrder({
    required String branchId,
    required String addressId,
    required List<CartLineRequest> lines,
    required String idempotencyKey,
    int loyaltyPoints = 0,
    String? deliveryInstructions,
    int? clientSubtotalCentimes,
    int? clientTotalCentimes,
    String? quoteId,
    String fulfilment = 'delivery',
    String paymentMethod = 'cash',
    String? discountCode,
    int? clientPayableCentimes,
    String? scheduledFor,
    int tipCentimes = 0,
    bool leaveAtDoor = false,
    int walletCentimes = 0,
  }) async {
    backend.calls.add('placeOrder');
    backend.lastWalletCentimes = walletCentimes;
    backend.lastScheduledFor = scheduledFor;
    backend.lastTipCentimes = tipCentimes;
    backend.lastLeaveAtDoor = leaveAtDoor;
    backend.lastClientTotalCentimes = clientTotalCentimes;
    backend.lastQuoteId = quoteId;
    backend.lastFulfilment = fulfilment;
    backend.lastPaymentMethod = paymentMethod;
    backend.lastDiscountCode = discountCode;
    backend.lastClientPayableCentimes = clientPayableCentimes;
    backend.lastLoyaltyPoints = loyaltyPoints;
    backend.placeOrderCalls++;

    // The guarantee the real backend provides through a unique index: the same
    // key is the same order, however many times it arrives.
    final existing = backend.ordersByKey[idempotencyKey];
    if (existing != null) return Success(existing);

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    if (scheduledFor == null && backend.activeOrderCount >= backend.maxActiveOrders) {
      return Failure(ApiFailure(
        code: ApiErrorCode.orderAlreadyActive,
        message: backend.activeLimitMessage,
        details: {'order_id': backend.orders.lastWhere((o) => o.isActive).id, 'limit': backend.maxActiveOrders},
      ));
    }

    backend.lastOrderLines = List.of(lines);
    backend.lastIdempotencyKey = idempotencyKey;
    backend.lastDeliveryInstructions = deliveryInstructions;
    backend.lastAddressId = addressId;

    final subtotal = lines.fold<int>(
      0,
      (sum, line) => sum + backend.priceOfLine(line) * line.quantity,
    );

    // A code the rules refuse is refused here too, as the API does.
    final codeAmount = backend.discountFor(discountCode);
    if (discountCode != null && codeAmount == null) {
      return const Failure(ApiFailure(
        code: ApiErrorCode.discountCodeInvalid,
        message: 'That discount code does not exist.',
        details: {'reason': 'unknown'},
      ));
    }
    final pointsOff = ((loyaltyPoints * 100).clamp(0, subtotal - (codeAmount ?? 0)) ~/ 100) * 100;
    final fee = fulfilment == 'pickup' ? 0 : 150000;
    final payable = subtotal + fee - (codeAmount ?? 0) - pointsOff;

    // Any other amount to pay is refused (tracker RM-22); a tip is paid
    // with the order (tracker #54).
    if (clientPayableCentimes != null && clientPayableCentimes != payable + tipCentimes) {
      return Failure(ApiFailure(
        code: ApiErrorCode.priceChanged,
        message: 'The amount to pay has changed since you last saw it. Check the new total before confirming.',
        details: {'hint': 'confirm_changes', 'payable_centimes': payable + tipCentimes},
      ));
    }

    final scheduled = scheduledFor == null ? null : DateTime.tryParse(scheduledFor)?.toLocal();
    final order = CustomerOrder(
      id: 'order-${backend.orders.length + 1}',
      reference: 'TL-${1000 + backend.orders.length}',
      // An order for later waits as scheduled (G-124).
      status: scheduled == null ? 'placed' : 'scheduled',
      isActive: scheduled == null,
      isScheduled: scheduled != null,
      scheduledFor: scheduled,
      canCancel: true,
      tipCentimes: tipCentimes,
      amountDueCentimes: payable + tipCentimes,
      // The wallet part, as the server takes it (docs/ops/wallet.md).
      walletPaidCentimes: walletCentimes,
      leftToPayCentimes: payable + tipCentimes - walletCentimes,
      leaveAtDoor: leaveAtDoor,
      restaurant: 'Burger Lab',
      branch: 'Gombe',
      itemCount: lines.fold(0, (s, l) => s + l.quantity),
      totalCentimes: payable,
      placedAt: DateTime.now(),
      totals: OrderTotals(
        subtotalCentimes: subtotal,
        deliveryFeeCentimes: fee,
        discountCentimes: (codeAmount ?? 0) + pointsOff,
        loyaltyPointsRedeemed: pointsOff ~/ 100,
        totalCentimes: payable,
        deliveryFeeBasis: 'h3_grid_rings_demo_placeholder',
      ),
      items: lines
          .map(
            (l) => OrderLine(
              itemId: l.isCombo ? null : l.itemId,
              comboId: l.comboId,
              modifiers: [for (final id in l.modifierIds) PricedModifier(id: id, name: id, priceDeltaCentimes: 0)],
              name: backend.nameOfLine(l),
              quantity: l.quantity,
              unitPriceCentimes: backend.priceOfLine(l),
              lineTotalCentimes: backend.priceOfLine(l) * l.quantity,
            ),
          )
          .toList(),
    );

    backend.ordersByKey[idempotencyKey] = order;
    backend.orders.add(order);

    if (backend.loseNextResponse) {
      backend.loseNextResponse = false;
      // Written, then silence. Exactly what a dropped connection looks like
      // from the app's side.
      return const Failure(
        ApiFailure(code: ApiErrorCode.network, message: 'No connection.'),
      );
    }

    return Success(order);
  }

  @override
  Future<Result<Paged<CustomerOrder>>> history({int page = 1, int perPage = 20}) async {
    backend.calls.add('history');

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    // Pages of a set size, for the Orders tab's "Load more" (plan §2.12).
    final size = backend.historyPageSize;
    if (size != null) {
      final all = backend.orders.reversed.toList();
      return Success(Paged(
        items: all.skip((page - 1) * size).take(size).toList(),
        page: page,
        perPage: size,
        total: all.length,
      ));
    }

    return Success(
      Paged(items: List.of(backend.orders.reversed), page: page, perPage: perPage,
          total: backend.orders.length),
    );
  }

  @override
  Future<Result<CustomerOrder>> cancelOrder(String orderId, {required String idempotencyKey}) async {
    backend.calls.add('cancelOrder');

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    final index = backend.orders.indexWhere((o) => o.id == orderId);
    if (index < 0) {
      return const Failure(ApiFailure(code: ApiErrorCode.notFound, message: 'Not found.'));
    }

    final old = backend.orders[index];

    // A very late order cancelled for a full refund (plan S4): the reason
    // says so, the money follows the payment, and tracking agrees.
    if (old.lateCancel != null && old.status != 'placed' && old.status != 'scheduled') {
      final late = CustomerOrder(
        id: old.id,
        reference: old.reference,
        status: 'cancelled',
        isActive: false,
        totalCentimes: old.totalCentimes,
        itemCount: old.itemCount,
        restaurant: old.restaurant,
        branch: old.branch,
        placedAt: old.placedAt,
        items: old.items,
        totals: old.totals,
        address: old.address,
        paymentMethod: old.paymentMethod,
        paidAt: old.paidAt,
        amountDueCentimes: old.amountDueCentimes,
        cancellationCode: 'late_order',
        cancellationReason: 'You cancelled this order because it was late.',
        cancelledAt: DateTime.now(),
      );
      backend.orders[index] = late;
      backend.orderStatus = 'cancelled';
      backend.trackingActive = false;
      return Success(late);
    }

    final cancelled = CustomerOrder(
      id: old.id,
      reference: old.reference,
      status: 'cancelled',
      isActive: false,
      totalCentimes: old.totalCentimes,
      itemCount: old.itemCount,
      restaurant: old.restaurant,
      branch: old.branch,
      placedAt: old.placedAt,
      items: old.items,
      totals: old.totals,
      address: old.address,
      cancellationReason: 'You cancelled this order.',
    );
    backend.orders[index] = cancelled;

    return Success(cancelled);
  }

  @override
  Future<Result<CustomerOrder?>> activeOrder() async {
    backend.calls.add('activeOrder');

    for (final order in backend.orders.reversed) {
      if (order.isActive) return Success<CustomerOrder?>(order);
    }

    return const Success<CustomerOrder?>(null);
  }

  @override
  Future<Result<List<CustomerOrder>>> activeOrders() async {
    backend.calls.add('activeOrders');

    final failure = backend.activeOrdersFailure;
    if (failure != null) return Failure<List<CustomerOrder>>(failure);

    return Success<List<CustomerOrder>>([
      for (final order in backend.orders.reversed)
        if (order.isActive) order,
    ]);
  }

  @override
  Future<Result<CustomerOrder>> order(String orderId) async {
    for (final order in backend.orders) {
      if (order.id == orderId) return Success(order);
    }

    return const Failure(ApiFailure(code: ApiErrorCode.notFound, message: 'Not found.'));
  }

  @override
  Future<Result<OrderTracking>> tracking(String orderId) async {
    backend.calls.add('tracking');

    final lasting = backend.trackingFailure;
    if (lasting != null) return Failure(lasting);

    final failure = backend.nextFailure;
    if (failure != null) {
      backend.nextFailure = null;
      return Failure(failure);
    }

    return Success(backend.trackingFor(orderId));
  }

  @override
  Future<Result<HandoverAvailability>> handoverCodeAvailability(String orderId) async {
    backend.calls.add('handoverAvailability');

    final ready = backend.handoverStageReady;

    return Success(
      HandoverAvailability(
        available: ready,
        reason: ready ? null : 'Your code appears once a driver has collected your order.',
        deliveryStage: backend.deliveryStage,
      ),
    );
  }

  @override
  Future<Result<HandoverCode>> issueHandoverCode(String orderId) async {
    backend.calls.add('issueHandoverCode');

    if (!backend.handoverStageReady) {
      return const Failure(
        ApiFailure(
          code: ApiErrorCode.invalidStageTransition,
          message: 'Your code appears once a driver has collected your order.',
          details: {'hint': 'no_delivery_yet'},
        ),
      );
    }

    // Rotates, like the real one: the previous code stops working.
    backend.issuedHandoverCodes.add('${100000 + backend.issuedHandoverCodes.length}');

    return Success(
      HandoverCode(
        code: backend.issuedHandoverCodes.last,
        expiresAt: DateTime.now().add(const Duration(minutes: 30)),
        attemptsRemaining: 5,
      ),
    );
  }
}

class FakeLoyaltyRepository implements LoyaltyRepository {
  FakeLoyaltyRepository(this.backend);

  final FakeBackend backend;

  @override
  Future<Result<LoyaltyBalance>> balance() async {
    backend.calls.add('loyaltyBalance');

    return Success(
      LoyaltyBalance(
        points: backend.loyaltyPoints,
        valueCentimes: backend.loyaltyPoints * 100,
        centimesPerPoint: 100,
        tierName: 'Bronze',
      ),
    );
  }

  @override
  Future<Result<Paged<LoyaltyEntry>>> ledger({int page = 1, int perPage = 20}) async {
    backend.calls.add('loyaltyLedger');

    return Success(
      Paged(
        items: [
          if (backend.loyaltyPoints > 0)
            LoyaltyEntry(
              id: 'l1',
              reason: 'earned',
              points: backend.loyaltyPoints,
              orderReference: backend.loyaltyOrderReference,
              occurredAt: DateTime.now(),
            ),
          ...backend.loyaltyEntries,
        ],
        page: page,
        perPage: perPage,
        total: (backend.loyaltyPoints > 0 ? 1 : 0) + backend.loyaltyEntries.length,
      ),
    );
  }

  @override
  Future<Result<List<MyDiscountCode>>> discountCodes({String? branchId}) async {
    backend.calls.add('myCodes');
    backend.lastMyCodesBranchId = branchId;

    final failure = backend.myCodesFailure;
    if (failure != null) return Failure(failure);

    return Success(backend.myCodes);
  }
}

/// Build a session wired to the fake backend and install it as the app's.
///
/// Returns the session so a test can drive it directly as well as through the
/// UI. Always call [teardownFakeBackend] afterwards, or the next test inherits
/// this one's customer.
CustomerSession installFakeBackend(
  FakeBackend backend, {
  LocationProvider? location,
  bool signedIn = false,
  LocalStore? memory,
  List<Duration>? restoreRetryDelays,
}) {
  // A half-finished sign-in from another test must not be picked up here.
  SignInProgressStore.instance = SignInProgressStore(store: MemoryLocalStore());

  if (signedIn) {
    backend.token = 'token-abc';
    if (backend.addresses.isEmpty) backend.addresses.add(FakeBackend.home);
  }

  final session = CustomerSession(
    auth: FakeAuthRepository(backend),
    discovery: FakeDiscoveryRepository(backend),
    ordering: FakeOrderingRepository(backend),
    loyalty: FakeLoyaltyRepository(backend),
    location: location ?? const FixedLocationProvider(
      LocationResult.problem(LocationProblem.servicesDisabled),
    ),
    memory: memory,
    restoreRetryDelays: restoreRetryDelays ?? const [Duration(seconds: 10)],
  );

  CustomerServices.install(
    CustomerServices(
      config: const AppConfig(
        apiBaseUrl: 'https://fake.test/api/v1',
        showSimulatedOtp: true,
        developmentTools: true,
      ),
      session: session,
      browseRepository: FakeBrowseRepository(backend),
    ),
  );

  AppState.instance.attachSession(session);

  return session;
}

void teardownFakeBackend() {
  CustomerServices.reset();
}

/// A signed-in customer with one saved address, already bootstrapped.
///
/// The shortcut most screen tests want: they are about what happens *after*
/// somebody has an account, and re-running the sign-in flow in each of them
/// would test the same four calls forty times.
Future<CustomerSession> signedInSession(
  FakeBackend backend, {
  String addressLine = '12 Avenue du Commerce, Gombe',
  String label = 'Home',
  LocationProvider? location,
}) async {
  backend.addresses
    ..clear()
    ..add(
      CustomerAddress(
        id: 'address-1',
        label: label,
        address: addressLine,
        lat: -4.3167,
        lng: 15.3000,
        isDefault: true,
      ),
    );

  final session = installFakeBackend(backend, signedIn: true, location: location);
  await session.bootstrap();

  // Bootstrap kicks discovery off without awaiting it; screens that render the
  // restaurant list need it to have landed.
  await session.refreshDiscovery();

  return session;
}

/// A guest who has chosen a location, so Home has a list to render.
Future<CustomerSession> guestBrowsingSession(
  FakeBackend backend, {
  double lat = -4.3167,
  double lng = 15.3000,
}) async {
  final session = installFakeBackend(backend);
  await session.bootstrap();
  await session.useTemporaryPoint(lat: lat, lng: lng, label: 'Gombe');

  return session;
}
