import '../../app/locale_controller.dart';

/// The backend-controlled delivery lifecycle.
///
/// These mirror the API's values exactly. The app renders whichever one the
/// server sent and never advances one on its own - there is deliberately no
/// method here that returns "the next stage" for the app to apply optimistically.
enum DeliveryStage {
  offline('offline'),
  idle('idle'),
  offerPending('offerPending'),
  assigned('assigned'),
  toRestaurant('toRestaurant'),
  atRestaurant('atRestaurant'),
  pickedUp('pickedUp'),
  toCustomer('toCustomer'),
  arrived('arrived'),
  handover('handover'),
  delivered('delivered'),
  cancelled('cancelled'),
  reassigned('reassigned');

  const DeliveryStage(this.wireValue);

  final String wireValue;

  static DeliveryStage fromWire(String? value) {
    for (final stage in DeliveryStage.values) {
      if (stage.wireValue == value) return stage;
    }
    return DeliveryStage.idle;
  }

  bool get isTerminal =>
      this == DeliveryStage.delivered ||
      this == DeliveryStage.cancelled ||
      this == DeliveryStage.reassigned;

  bool get isWorking => !isTerminal && this != DeliveryStage.offline && this != DeliveryStage.idle;

  /// Whether the driver is carrying the customer's order.
  ///
  /// The backend only releases the delivery address at this point, so the UI
  /// uses it to decide what it can even ask for.
  bool get hasCustomerOrder =>
      this == DeliveryStage.pickedUp ||
      this == DeliveryStage.toCustomer ||
      this == DeliveryStage.arrived ||
      this == DeliveryStage.handover;
}

enum KycStatus {
  pending('pending'),
  approved('approved'),
  rejected('rejected'),
  suspended('suspended');

  const KycStatus(this.wireValue);

  final String wireValue;

  static KycStatus fromWire(String? value) {
    for (final status in KycStatus.values) {
      if (status.wireValue == value) return status;
    }
    return KycStatus.pending;
  }

  bool get permitsWork => this == KycStatus.approved;
}

class DriverVehicle {
  const DriverVehicle({required this.type, required this.label, this.plate});

  final String type;
  final String label;
  final String? plate;

  factory DriverVehicle.fromJson(Map<String, dynamic> json) => DriverVehicle(
    type: json['type'] as String? ?? 'moto',
    label: json['label'] as String? ?? LocaleController.strings().vehicle,
    plate: json['plate'] as String?,
  );
}

class DriverLocationStatus {
  const DriverLocationStatus({
    required this.recordedAt,
    required this.isFresh,
    required this.h3Cell,
  });

  final DateTime? recordedAt;
  final bool isFresh;
  final String? h3Cell;

  factory DriverLocationStatus.fromJson(Map<String, dynamic> json) => DriverLocationStatus(
    recordedAt: DateTime.tryParse(json['recorded_at'] as String? ?? ''),
    isFresh: json['is_fresh'] as bool? ?? false,
    h3Cell: json['h3_cell'] as String?,
  );
}

/// The delivery company a driver works for: its name and number, and
/// whether it paused the driver (`company` on `GET /driver/profile`).
class DriverCompany {
  const DriverCompany({required this.name, this.phone, this.contactName, this.paused = false, this.pausedReason, this.shiftsRequired = false});

  final String name;
  final String? phone;
  final String? contactName;

  /// The company stopped sending this driver orders, for now.
  final bool paused;
  final String? pausedReason;
  final bool shiftsRequired;

  factory DriverCompany.fromJson(Map<String, dynamic> json) => DriverCompany(
    name: json['name'] as String? ?? '',
    phone: json['phone'] as String?,
    contactName: json['contact_name'] as String?,
    paused: json['paused'] == true,
    pausedReason: json['paused_reason'] as String?,
    shiftsRequired: json['shifts_required'] == true,
  );
}

class DriverProfile {
  const DriverProfile({
    required this.id,
    required this.name,
    required this.kycStatus,
    required this.kycMessage,
    required this.isOnline,
    required this.hasActiveDelivery,
    this.phone,
    this.vehicle,
    this.location,
    this.expiredDocuments = const [],
    this.expiringSoon = false,
    this.mustAcceptAgreement = false,
    this.payoutAccount,
    this.rating,
    this.photoUrl,
    this.company,
  });

  final String id;

  /// The delivery company the driver works for, or null for a TastyLife
  /// driver (logistics portal redesign).
  final DriverCompany? company;

  /// What customers gave the driver, when the server sends it (`rating`:
  /// average and count, as the restaurant ratings are sent). Null when the
  /// server does not send it; a count of zero means nobody has rated yet.
  final DriverRating? rating;

  /// The driver's profile photo, when the server sends one (`photo_url`).
  /// The initials stand in for it otherwise.
  final String? photoUrl;

  /// Terms are in force that the driver has not accepted yet (tracker
  /// G-121): the server refuses to put them online until they do.
  final bool mustAcceptAgreement;

  /// Where earnings are paid, masked ("M-Pesa ••• 4521"); null until an
  /// account is checked by TastyLife (tracker G-121).
  final String? payoutAccount;
  final String name;
  final String? phone;
  final KycStatus kycStatus;

  /// Required documents that have run out and keep the driver offline until
  /// a renewal is approved (audit G-121).
  final List<String> expiredDocuments;

  /// A document in force expires within 30 days: time to send the renewal.
  final bool expiringSoon;

  /// Whether to offer the documents screen to an approved driver.
  bool get needsDocumentRenewal => expiredDocuments.isNotEmpty || expiringSoon;

  /// The backend's own sentence for the driver.
  ///
  /// Not re-written here: the server knows why the account is in this state
  /// and already phrases it for the person reading it.
  final String kycMessage;

  final bool isOnline;
  final bool hasActiveDelivery;
  final DriverVehicle? vehicle;
  final DriverLocationStatus? location;

  /// The same profile with the freshness the server just reported.
  DriverProfile withLocation(DriverLocationStatus status) => DriverProfile(
    id: id,
    name: name,
    kycStatus: kycStatus,
    kycMessage: kycMessage,
    isOnline: isOnline,
    hasActiveDelivery: hasActiveDelivery,
    phone: phone,
    vehicle: vehicle,
    location: status,
    expiredDocuments: expiredDocuments,
    expiringSoon: expiringSoon,
    mustAcceptAgreement: mustAcceptAgreement,
    payoutAccount: payoutAccount,
    rating: rating,
    photoUrl: photoUrl,
    company: company,
  );

  factory DriverProfile.fromJson(Map<String, dynamic> json) {
    final kyc = json['kyc'] as Map<String, dynamic>? ?? const {};
    final expiry = json['document_expiry'] as Map<String, dynamic>? ?? const {};
    final documents = (expiry['documents'] as List<dynamic>? ?? const [])
        .whereType<Map<String, dynamic>>()
        .toList();
    final agreement = json['agreement'] as Map<String, dynamic>? ?? const {};

    return DriverProfile(
      company: json['company'] is Map ? DriverCompany.fromJson((json['company'] as Map).cast<String, dynamic>()) : null,
      mustAcceptAgreement: agreement['must_accept'] as bool? ?? false,
      payoutAccount: json['payout_account'] as String?,
      rating: json['rating'] is Map ? DriverRating.fromJson((json['rating'] as Map).cast<String, dynamic>()) : null,
      photoUrl: switch (json['photo_url']) {
        final String url when url.startsWith('https://') => url,
        _ => null,
      },
      expiredDocuments: (expiry['expired'] as List<dynamic>? ?? const []).whereType<String>().toList(),
      expiringSoon: documents.any((d) {
        final days = d['days_left'];
        return days is int && days <= 30 && d['renewal_pending'] != true;
      }),
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      phone: json['phone'] as String?,
      kycStatus: KycStatus.fromWire(kyc['status'] as String?),
      kycMessage: kyc['message'] as String? ?? '',
      isOnline: json['is_online'] as bool? ?? false,
      hasActiveDelivery: json['has_active_delivery'] as bool? ?? false,
      vehicle: json['vehicle'] == null
          ? null
          : DriverVehicle.fromJson(json['vehicle'] as Map<String, dynamic>),
      location: json['location'] == null
          ? null
          : DriverLocationStatus.fromJson(json['location'] as Map<String, dynamic>),
    );
  }
}

/// The driver's average rating from customers, and how many gave one.
class DriverRating {
  const DriverRating({required this.average, required this.count});

  /// Null while nobody has rated: never a made-up figure.
  final double? average;
  final int count;

  factory DriverRating.fromJson(Map<String, dynamic> json) => DriverRating(
    average: (json['average'] as num?)?.toDouble(),
    count: (json['count'] as num?)?.toInt() ?? 0,
  );
}

class OfferPickup {
  const OfferPickup({
    required this.restaurant,
    required this.branch,
    required this.address,
    this.preparationMinutes,
    this.foodReady = false,
    this.readyAt,
    this.lat,
    this.lng,
  });

  final String restaurant;
  final String branch;
  final String address;

  /// Minutes the kitchen still needs; null once the food is ready (staging
  /// report D4: the offer said "Kitchen needs about 20 min" for food that
  /// was already waiting).
  final int? preparationMinutes;

  /// The food is ready and waiting at the counter.
  final bool foodReady;

  /// When it was ready, or when the kitchen says it will be.
  final DateTime? readyAt;
  final double? lat;
  final double? lng;

  factory OfferPickup.fromJson(Map<String, dynamic> json) => OfferPickup(
    restaurant: json['restaurant'] as String? ?? '',
    branch: json['branch'] as String? ?? '',
    address: json['address'] as String? ?? '',
    preparationMinutes: (json['preparation_minutes'] as num?)?.toInt(),
    foodReady: json['food_ready'] as bool? ?? false,
    readyAt: DateTime.tryParse(json['ready_at'] as String? ?? ''),
    lat: (json['lat'] as num?)?.toDouble(),
    lng: (json['lng'] as num?)?.toDouble(),
  );
}

class DispatchOffer {
  const DispatchOffer({
    required this.id,
    required this.expiresAt,
    required this.payoutCentimes,
    required this.pickup,
    required this.dropoffArea,
    this.dropoffGridDistance,
    this.dropoffEtaAt,
    this.orderReference,
    this.itemCount,
    this.groupedWithReference,
    this.groupExtraMinutes,
    this.payoutCurrency = 'CDF',
    this.tipCentimes = 0,
    this.tipCurrency = 'CDF',
  });

  final String id;

  /// The deadline, on this phone's clock.
  ///
  /// Worked out from the server's `seconds_remaining` when the offer arrives
  /// (audit DA-03). Comparing the server's own timestamp with the phone clock
  /// hid every offer from a phone running 45 seconds fast, because offers only
  /// last 45 seconds. The server still decides: accepting late is refused
  /// there, whatever this says.
  final DateTime expiresAt;

  final int payoutCentimes;
  final OfferPickup pickup;

  /// An area, not an address. The backend withholds the customer's exact
  /// address until the driver is actually carrying the order.
  final String dropoffArea;

  final int? dropoffGridDistance;
  final DateTime? dropoffEtaAt;
  final String? orderReference;
  final int? itemCount;

  /// A second order for a driver already on their way (tracker G-124): the
  /// reference of the order it joins. Null for an ordinary offer.
  final String? groupedWithReference;

  /// How much longer, in minutes, that first customer waits.
  final int? groupExtraMinutes;

  /// What the payout is in (audit NF-050).
  final String payoutCurrency;

  /// The customer's tip, all of it the driver's (staging report D5): shown
  /// beside the fee so the whole pay is known before accepting.
  final int tipCentimes;
  final String tipCurrency;

  /// Offered on top of a delivery the driver already holds.
  bool get isGrouped => groupedWithReference != null;

  factory DispatchOffer.fromJson(Map<String, dynamic> json, {DateTime Function()? clock}) {
    final dropoff = json['dropoff'] as Map<String, dynamic>? ?? const {};
    final order = json['order'] as Map<String, dynamic>? ?? const {};
    final grouped = json['grouped_with'] is Map ? (json['grouped_with'] as Map).cast<String, dynamic>() : null;
    final now = (clock ?? DateTime.now)().toUtc();
    final seconds = (json['seconds_remaining'] as num?)?.toInt();

    return DispatchOffer(
      id: json['id'] as String? ?? '',
      // Relative time first: immune to a wrong phone clock (DA-03). The
      // absolute time is only for older servers that do not send it.
      expiresAt: seconds != null
          ? now.add(Duration(seconds: seconds < 0 ? 0 : seconds))
          : DateTime.tryParse(json['expires_at'] as String? ?? '')?.toUtc() ?? now,
      payoutCentimes: json['payout_centimes'] as int? ?? 0,
      pickup: OfferPickup.fromJson(json['pickup'] as Map<String, dynamic>? ?? const {}),
      dropoffArea: dropoff['area'] as String? ?? LocaleController.strings().customerAddress,
      dropoffGridDistance: dropoff['grid_distance'] as int?,
      dropoffEtaAt: DateTime.tryParse(dropoff['eta_at'] as String? ?? ''),
      orderReference: order['reference'] as String?,
      itemCount: order['item_count'] as int?,
      groupedWithReference: grouped == null ? null : (grouped['order_reference'] as String? ?? ''),
      groupExtraMinutes: (grouped?['extra_minutes'] as num?)?.toInt(),
      payoutCurrency: json['payout_currency'] as String? ?? 'CDF',
      tipCentimes: (json['tip_centimes'] as num?)?.toInt() ?? 0,
      tipCurrency: json['tip_currency'] as String? ?? json['payout_currency'] as String? ?? 'CDF',
    );
  }

  /// Time left, measured against the supplied clock.
  ///
  /// Takes a `now` so tests can be exact and so nothing here reaches for the
  /// system clock implicitly.
  Duration remaining(DateTime now) {
    final left = expiresAt.difference(now.toUtc());
    return left.isNegative ? Duration.zero : left;
  }

  bool hasExpired(DateTime now) => remaining(now) == Duration.zero;
}

/// One identity document the driver has sent (audit DA-20).
class DriverDocumentStatus {
  const DriverDocumentStatus({
    required this.id,
    required this.type,
    required this.status,
    this.reviewNote,
    this.expiresOn,
  });

  factory DriverDocumentStatus.fromJson(Map<String, dynamic> json) => DriverDocumentStatus(
    id: json['id'] as String? ?? '',
    type: json['type'] as String? ?? '',
    status: json['status'] as String? ?? 'pending',
    reviewNote: json['review_note'] as String?,
    expiresOn: json['expires_on'] as String?,
  );

  /// The date it runs out, as YYYY-MM-DD (audit G-121); null when it does
  /// not expire or nobody has entered the date yet.
  final String? expiresOn;

  /// id_card, licence, insurance or photo.
  final String type;
  final String id;

  /// pending, approved or rejected.
  final String status;
  final String? reviewNote;
}

/// What a new driver fills in to apply (audit DA-20).
class DriverApplication {
  const DriverApplication({
    required this.name,
    required this.phone,
    required this.password,
    required this.vehicleType,
    this.email,
    this.plate,
    this.model,
  });

  final String name;
  final String phone;
  final String password;
  final String vehicleType;
  final String? email;
  final String? plate;
  final String? model;

  Map<String, dynamic> toJson() => {
    'name': name,
    'phone': phone,
    'email': ?email,
    'password': password,
    'password_confirmation': password,
    'vehicle': {'type': vehicleType, 'plate': ?plate, 'model': ?model},
  };
}

/// What the server said after a failed delivery was reported (audit G-131).
class FailedDeliveryReport {
  const FailedDeliveryReport({required this.foodInstruction, required this.message});

  factory FailedDeliveryReport.fromJson(Map<String, dynamic> json) => FailedDeliveryReport(
    foodInstruction: json['food_instruction'] as String? ?? 'return',
    message: json['message'] as String? ?? '',
  );

  /// 'return' (take it back to the restaurant) or 'discard'.
  final String foodInstruction;

  /// The server's sentence for the driver, in their language.
  final String message;
}

/// The terms drivers work under, as the server sends them (tracker G-121).
class DriverAgreement {
  const DriverAgreement({
    required this.version,
    required this.title,
    required this.body,
    required this.accepted,
    required this.mustAccept,
  });

  /// Null when no terms have been published: there is nothing to accept.
  static DriverAgreement? fromJson(Map<String, dynamic> json) {
    final agreement = json['agreement'] as Map<String, dynamic>?;
    if (agreement == null) return null;

    return DriverAgreement(
      version: agreement['version'] as String? ?? '',
      title: agreement['title'] as String? ?? '',
      body: agreement['body'] as String? ?? '',
      accepted: json['accepted'] as bool? ?? false,
      mustAccept: json['must_accept'] as bool? ?? false,
    );
  }

  /// Sent back when accepting, so a newer version published meanwhile is
  /// never accepted unseen.
  final String version;
  final String title;
  final String body;
  final bool accepted;
  final bool mustAccept;
}

/// One payout account as the driver sees it: masked, never the full number.
class PayoutAccountView {
  const PayoutAccountView({
    required this.label,
    required this.state,
    this.usableFrom,
    this.reason,
  });

  factory PayoutAccountView.fromJson(Map<String, dynamic> json) => PayoutAccountView(
    label: json['label'] as String? ?? '',
    state: json['state'] as String? ?? 'pending',
    usableFrom: DateTime.tryParse(json['usable_from'] as String? ?? '')?.toLocal(),
    reason: json['reason'] as String?,
  );

  /// "M-Pesa ••• 4521".
  final String label;

  /// in_use, pending, verified_waiting or rejected.
  final String state;

  /// Not paid there before this, even once checked (24 hours after the change).
  final DateTime? usableFrom;

  /// Why TastyLife refused it.
  final String? reason;
}

class PayoutNetwork {
  const PayoutNetwork({required this.code, required this.name});

  final String code;
  final String name;
}

/// Where the driver is paid, and any change waiting (tracker G-121).
class PayoutAccountSummary {
  const PayoutAccountSummary({
    this.inUse,
    this.waiting,
    this.rejected,
    this.networks = const [],
    this.holdHours = 24,
  });

  factory PayoutAccountSummary.fromJson(Map<String, dynamic> json) {
    PayoutAccountView? view(String key) {
      final value = json[key];
      return value is Map<String, dynamic> ? PayoutAccountView.fromJson(value) : null;
    }

    return PayoutAccountSummary(
      inUse: view('in_use'),
      waiting: view('waiting'),
      rejected: view('rejected'),
      networks: (json['networks'] as List<dynamic>? ?? const [])
          .whereType<Map<String, dynamic>>()
          .map((n) => PayoutNetwork(code: n['code'] as String? ?? '', name: n['name'] as String? ?? ''))
          .where((n) => n.code.isNotEmpty)
          .toList(),
      holdHours: json['hold_hours'] as int? ?? 24,
    );
  }

  final PayoutAccountView? inUse;
  final PayoutAccountView? waiting;
  final PayoutAccountView? rejected;
  final List<PayoutNetwork> networks;
  final int holdHours;
}

/// A new payout account, as the driver typed it.
class PayoutAccountInput {
  const PayoutAccountInput.mobileMoney({
    required String this.network,
    required String this.phone,
    required this.holderName,
  }) : method = 'mobile_money',
       bankName = null,
       accountNumber = null;

  const PayoutAccountInput.bank({
    required String this.bankName,
    required String this.accountNumber,
    required this.holderName,
  }) : method = 'bank',
       network = null,
       phone = null;

  final String method;
  final String? network;
  final String? phone;
  final String? bankName;
  final String? accountNumber;
  final String holderName;

  Map<String, dynamic> toJson() => {
    'method': method,
    'network': ?network,
    'phone': ?phone,
    'bank_name': ?bankName,
    'account_number': ?accountNumber,
    'holder_name': holderName,
  };
}
