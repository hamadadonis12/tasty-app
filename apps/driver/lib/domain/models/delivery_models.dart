import 'driver_models.dart';
import 'driver_ops_models.dart';
import '../../app/locale_controller.dart';

class DeliveryParty {
  const DeliveryParty({
    required this.title,
    required this.subtitle,
    this.address,
    this.instructions,
    this.phone,
    this.lat,
    this.lng,
  });

  final String title;
  final String subtitle;
  final String? address;
  final String? instructions;
  final String? phone;
  final double? lat;
  final double? lng;
}

class DeliveryOrderLine {
  const DeliveryOrderLine({required this.name, required this.quantity, this.notes});

  final String name;
  final int quantity;
  final String? notes;

  factory DeliveryOrderLine.fromJson(Map<String, dynamic> json) => DeliveryOrderLine(
    name: json['name'] as String? ?? '',
    quantity: json['quantity'] as int? ?? 1,
    notes: json['notes'] as String?,
  );
}

class HandoverState {
  const HandoverState({
    required this.required_,
    required this.attemptsRemaining,
    required this.locked,
  });

  final bool required_;

  /// How many tries are left, as the backend counts them.
  ///
  /// The app displays this and does not maintain its own tally: the limit is
  /// enforced server-side and a local counter would only ever disagree.
  final int attemptsRemaining;

  final bool locked;

  factory HandoverState.fromJson(Map<String, dynamic> json) => HandoverState(
    required_: json['required'] as bool? ?? true,
    attemptsRemaining: json['attempts_remaining'] as int? ?? 0,
    locked: json['locked'] as bool? ?? false,
  );
}

/// A delivery, as its assigned driver sees it.
///
/// There is no field for the handover code and no constructor argument that
/// could carry one. The device verifying the code is never told what it is.
class ActiveDelivery {
  const ActiveDelivery({
    required this.id,
    required this.stage,
    required this.stageLabel,
    required this.payoutCentimes,
    required this.pickup,
    required this.handover,
    required this.orderLines,
    this.primaryAction,
    this.nextStage,
    this.pickupEtaAt,
    this.dropoffEtaAt,
    this.dropoff,
    this.dropoffArea,
    this.orderReference,
    this.pickupCode,
    this.cashToCollectCentimes = 0,
    this.canReportFailure = false,
    this.unreachableAfter,
    this.tipCentimes = 0,
    this.proof = ProofState.none,
    this.currency = 'CDF',
    this.chatAvailable = false,
    this.chatUnread = 0,
  });

  /// The chat with the customer can be opened now, and how many of their
  /// messages are unread (package "After ordering"). The server decides.
  final bool chatAvailable;
  final int chatUnread;

  /// The order's currency: the cash to collect and the tip are in it.
  final String currency;

  /// The customer's tip, all of it the driver's (tracker #54). Part of
  /// [cashToCollectCentimes] when it is collected at the door.
  final int tipCentimes;

  /// The photo of the hand-over (feature #41), as the server sees it.
  final ProofState proof;

  /// Whether the server accepts a failed-delivery report now - once the food
  /// is collected (audit G-131). Off unless the server says so.
  final bool canReportFailure;

  /// "Customer not reachable" is accepted from this time: after the wait at
  /// the door. Null before the driver has arrived.
  final DateTime? unreachableAfter;

  final String id;
  final DeliveryStage stage;
  final String stageLabel;

  /// The single action this stage offers, as the backend names it.
  ///
  /// One per stage, by design: a screen with two filled buttons makes a rider
  /// in traffic choose, and that is where mistakes come from.
  final String? primaryAction;

  /// The stage that action moves to. Sent by the server so the app is not
  /// holding its own copy of the state machine.
  final DeliveryStage? nextStage;

  final int payoutCentimes;
  final DateTime? pickupEtaAt;
  final DateTime? dropoffEtaAt;
  final DeliveryParty pickup;

  /// Null until the driver is carrying the order - the backend withholds it.
  final DeliveryParty? dropoff;

  final String? dropoffArea;
  final HandoverState handover;
  final List<DeliveryOrderLine> orderLines;
  final String? orderReference;

  /// The code shown at the restaurant counter. The restaurant sees the same
  /// four digits on its order page; null once the food is collected.
  final String? pickupCode;

  /// Cash to take at the door; 0 when the customer already paid (G-109).
  final int cashToCollectCentimes;

  factory ActiveDelivery.fromJson(Map<String, dynamic> json) {
    final pickup = json['pickup'] as Map<String, dynamic>? ?? const {};
    final dropoff = json['dropoff'] as Map<String, dynamic>? ?? const {};
    final order = json['order'] as Map<String, dynamic>? ?? const {};
    final failure = json['failure'] as Map<String, dynamic>? ?? const {};
    final chat = json['chat'] is Map ? (json['chat'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
    final stage = DeliveryStage.fromWire(json['stage'] as String?);

    // The dropoff block changes shape with the stage: an area before pickup,
    // a full address after. Reading it by shape rather than by stage means a
    // backend that widens the rule does not need a matching change here.
    final hasAddress = dropoff['address'] != null;

    return ActiveDelivery(
      id: json['id'] as String? ?? '',
      stage: stage,
      stageLabel: json['stage_label'] as String? ?? '',
      primaryAction: json['primary_action'] as String?,
      nextStage: json['next_stage'] == null
          ? null
          : DeliveryStage.fromWire(json['next_stage'] as String?),
      payoutCentimes: json['payout_centimes'] as int? ?? 0,
      pickupEtaAt: DateTime.tryParse(json['pickup_eta_at'] as String? ?? ''),
      dropoffEtaAt: DateTime.tryParse(json['dropoff_eta_at'] as String? ?? ''),
      pickup: DeliveryParty(
        title: pickup['restaurant'] as String? ?? '',
        subtitle: pickup['branch'] as String? ?? '',
        address: pickup['address'] as String?,
        phone: pickup['phone'] as String?,
        lat: (pickup['lat'] as num?)?.toDouble(),
        lng: (pickup['lng'] as num?)?.toDouble(),
      ),
      dropoff: hasAddress
          ? DeliveryParty(
              title: dropoff['name'] as String? ?? LocaleController.strings().customer,
              subtitle: dropoff['address'] as String? ?? '',
              address: dropoff['address'] as String?,
              instructions: dropoff['instructions'] as String?,
              phone: dropoff['phone'] as String?,
              lat: (dropoff['lat'] as num?)?.toDouble(),
              lng: (dropoff['lng'] as num?)?.toDouble(),
            )
          : null,
      dropoffArea: dropoff['area'] as String?,
      handover: HandoverState.fromJson(json['handover'] as Map<String, dynamic>? ?? const {}),
      orderLines: (order['items'] as List<dynamic>? ?? const [])
          .map((e) => DeliveryOrderLine.fromJson(e as Map<String, dynamic>))
          .toList(),
      orderReference: order['reference'] as String?,
      pickupCode: pickup['code'] as String?,
      cashToCollectCentimes: (order['cash_to_collect_centimes'] as num?)?.toInt() ?? 0,
      canReportFailure: failure['can_report'] as bool? ?? false,
      unreachableAfter: DateTime.tryParse(failure['unreachable_after'] as String? ?? ''),
      tipCentimes: (order['tip_centimes'] as num?)?.toInt() ?? 0,
      currency: order['currency'] as String? ?? 'CDF',
      chatAvailable: chat['available'] as bool? ?? false,
      chatUnread: (chat['unread'] as num?)?.toInt() ?? 0,
      proof: json['proof'] is Map<String, dynamic>
          ? ProofState.fromJson(json['proof'] as Map<String, dynamic>)
          : ProofState.none,
    );
  }
}

/// A photo of the hand-over (feature #41), as the server reports it.
///
/// The server decides whether one is needed - by city, or everywhere - and
/// whether the customer asked for the order to be left at the door, which
/// the driver may then do with a photo instead of the code.
class ProofState {
  const ProofState({
    required this.photoRequired,
    required this.photoTaken,
    required this.leaveAtDoor,
    required this.canLeaveAtDoor,
  });

  static const none = ProofState(photoRequired: false, photoTaken: false, leaveAtDoor: false, canLeaveAtDoor: false);

  /// A photo is needed before the customer's code is accepted.
  final bool photoRequired;
  final bool photoTaken;

  /// The customer asked for it to be left at the door.
  final bool leaveAtDoor;

  /// The server would accept it being left at the door now (nothing to
  /// collect in cash).
  final bool canLeaveAtDoor;

  factory ProofState.fromJson(Map<String, dynamic> json) => ProofState(
    photoRequired: json['photo_required'] as bool? ?? false,
    photoTaken: json['photo_taken'] as bool? ?? false,
    leaveAtDoor: json['leave_at_door'] as bool? ?? false,
    canLeaveAtDoor: json['can_leave_at_door'] as bool? ?? false,
  );
}

/// What the driver is doing right now, straight from the server.
///
/// The stage is present even when there is no delivery, so the app always has
/// a server-supplied state to render and never has to decide for itself
/// whether "no delivery" means offline or idle.
class DriverActivity {
  const DriverActivity({
    required this.stage,
    required this.stageLabel,
    this.delivery,
    this.ended,
    this.alsoCarrying = const [],
    this.groupedOffersPossible = false,
  });

  final DeliveryStage stage;
  final String stageLabel;
  final ActiveDelivery? delivery;

  /// A delivery taken away in the last few minutes, and why (audit DA-08).
  final EndedDelivery? ended;

  /// The other orders carried on this trip (grouped deliveries, G-124).
  /// [delivery] is always the one to act on now.
  final List<CarriedDelivery> alsoCarrying;

  /// The server may still offer a second order during [delivery], so the
  /// app keeps asking for offers.
  final bool groupedOffersPossible;

  factory DriverActivity.fromJson(Map<String, dynamic> json) => DriverActivity(
    stage: DeliveryStage.fromWire(json['stage'] as String?),
    stageLabel: json['stage_label'] as String? ?? '',
    delivery: json['delivery'] == null
        ? null
        : ActiveDelivery.fromJson(json['delivery'] as Map<String, dynamic>),
    ended: json['ended'] is Map<String, dynamic>
        ? EndedDelivery.fromJson(json['ended'] as Map<String, dynamic>)
        : null,
    alsoCarrying: (json['also_carrying'] as List<dynamic>? ?? const [])
        .whereType<Map>()
        .map((e) => CarriedDelivery.fromJson(e.cast<String, dynamic>()))
        .toList(),
    groupedOffersPossible: json['grouped_offers_possible'] as bool? ?? false,
  );
}

/// Another order on the same trip (grouped deliveries, tracker G-124). It
/// keeps its own hand-over code; it becomes the delivery on screen when its
/// turn comes.
class CarriedDelivery {
  const CarriedDelivery({
    required this.id,
    required this.stageLabel,
    this.orderReference,
    this.restaurant,
    this.dropoffArea,
  });

  final String id;
  final String stageLabel;
  final String? orderReference;
  final String? restaurant;
  final String? dropoffArea;

  factory CarriedDelivery.fromJson(Map<String, dynamic> json) => CarriedDelivery(
    id: json['id'] as String? ?? '',
    stageLabel: json['stage_label'] as String? ?? '',
    orderReference: json['order_reference'] as String?,
    restaurant: json['restaurant'] as String?,
    dropoffArea: json['dropoff_area'] as String?,
  );
}

/// A delivery operations or the customer cancelled or moved to someone else.
class EndedDelivery {
  const EndedDelivery({
    required this.id,
    required this.reassigned,
    required this.hadFood,
    this.reason,
    this.orderReference,
  });

  final String id;

  /// Moved to another driver, rather than cancelled.
  final bool reassigned;

  /// The driver had collected the food: they need an instruction.
  final bool hadFood;
  final String? reason;
  final String? orderReference;

  factory EndedDelivery.fromJson(Map<String, dynamic> json) => EndedDelivery(
    id: json['id'] as String? ?? '',
    reassigned: json['outcome'] == 'reassigned',
    hadFood: json['had_food'] as bool? ?? false,
    reason: json['reason'] as String?,
    orderReference: json['order_reference'] as String?,
  );
}

/// One delivery's earning, as the ledger recorded it.
///
/// [baseCentimes] and [distanceCentimes] are the fee as dispatch priced it.
/// The customer's tip (tracker #54) is apart, in [tipCentimes], all of it the
/// driver's; [tipInCash] when it was collected at the door.
class EarningEntry {
  const EarningEntry({
    required this.id,
    required this.amountCentimes,
    required this.earnedAt,
    this.currency = 'CDF',
    this.deliveryId,
    this.reference,
    this.restaurant,
    this.baseCentimes,
    this.distanceCentimes,
    this.tipCentimes = 0,
    this.tipCurrency,
    this.tipInCash = false,
  });

  final int tipCentimes;

  /// The tip's currency, the order's; null when there is no tip.
  final String? tipCurrency;
  final bool tipInCash;

  final String id;
  final int amountCentimes;
  final DateTime? earnedAt;
  final String currency;
  final String? deliveryId;
  final String? reference;
  final String? restaurant;
  final int? baseCentimes;
  final int? distanceCentimes;

  factory EarningEntry.fromJson(Map<String, dynamic> json) {
    final breakdown = json['breakdown'] is Map<String, dynamic> ? json['breakdown'] as Map<String, dynamic> : const {};

    return EarningEntry(
      id: json['id'] as String? ?? '',
      amountCentimes: json['amount_centimes'] as int? ?? 0,
      earnedAt: DateTime.tryParse(json['earned_at'] as String? ?? ''),
      currency: json['currency'] as String? ?? 'CDF',
      deliveryId: json['delivery_id'] as String?,
      reference: json['reference'] as String?,
      restaurant: json['restaurant'] as String?,
      baseCentimes: breakdown['base_centimes'] as int?,
      distanceCentimes: breakdown['distance_centimes'] as int?,
      tipCentimes: json['tip_centimes'] as int? ?? 0,
      tipCurrency: json['tip_currency'] as String?,
      tipInCash: json['tip_in_cash'] as bool? ?? false,
    );
  }
}

/// A bonus, penalty or correction finance recorded for the driver: positive
/// is owed to them, negative is taken back. [label] is in the language the
/// request asked for.
class EarningAdjustment {
  const EarningAdjustment({
    required this.id,
    required this.amountCentimes,
    required this.currency,
    required this.label,
    this.createdAt,
  });

  final String id;
  final int amountCentimes;
  final String currency;
  final String label;
  final DateTime? createdAt;

  factory EarningAdjustment.fromJson(Map<String, dynamic> json) => EarningAdjustment(
    id: json['id'] as String? ?? '',
    amountCentimes: json['amount_centimes'] as int? ?? 0,
    currency: json['currency'] as String? ?? 'CDF',
    label: json['reason_label'] as String? ?? '',
    createdAt: DateTime.tryParse(json['created_at'] as String? ?? ''),
  );
}

/// What a period came to in one currency. Francs and dollars are never added
/// together.
class EarningsTotal {
  const EarningsTotal({
    required this.currency,
    required this.totalCentimes,
    this.earnedCentimes,
    this.adjustmentsCentimes = 0,
    this.deliveryCount = 0,
    this.tipsCentimes = 0,
  });

  final String currency;
  final int totalCentimes;

  /// Customers' tips in the period (tracker #54), part of [totalCentimes].
  final int tipsCentimes;

  /// From deliveries alone. Defaults to [totalCentimes] less adjustments.
  final int? earnedCentimes;
  final int adjustmentsCentimes;
  final int deliveryCount;

  int get fromDeliveries => earnedCentimes ?? totalCentimes - adjustmentsCentimes - tipsCentimes;

  factory EarningsTotal.fromJson(Map<String, dynamic> json) => EarningsTotal(
    currency: json['currency'] as String? ?? 'CDF',
    totalCentimes: json['total_centimes'] as int? ?? 0,
    earnedCentimes: json['earned_centimes'] as int?,
    adjustmentsCentimes: json['adjustments_centimes'] as int? ?? 0,
    deliveryCount: json['delivery_count'] as int? ?? 0,
    tipsCentimes: json['tips_centimes'] as int? ?? 0,
  );
}

class EarningsSummary {
  const EarningsSummary({
    required this.period,
    required this.totalCentimes,
    required this.deliveryCount,
    required this.entries,
    this.currency = 'CDF',
    List<EarningsTotal>? totals,
    this.adjustments = const [],
    this.cashHeld = const {},
    this.since,
    this.onlineSeconds,
    this.acceptanceRate,
    this.nextPayout,
  }) : _totals = totals;

  /// When pay is next worked out, and any statement still to be paid
  /// (`next_payout`, enterprise gaps B2). Null from an older server: the
  /// earnings screen then only says how pay is sent.
  final NextPayout? nextPayout;

  /// Time spent online in the period, when the server sends it
  /// (`online_seconds`). Null otherwise, and then not shown.
  final int? onlineSeconds;

  /// Share of offers accepted over the last seven days, 0 to 100, when the
  /// server sends it (`acceptance_rate`, whatever the period). Null with no
  /// offers in that time, and then not shown.
  final double? acceptanceRate;

  final String period;

  /// When the period began: midnight in the driver's city, today, on Monday
  /// or on the 1st. Used to lay out the earnings chart by day.
  final DateTime? since;

  /// The headline figure, in [currency].
  final int totalCentimes;
  final int deliveryCount;
  final List<EarningEntry> entries;
  final String currency;
  final List<EarningAdjustment> adjustments;
  final List<EarningsTotal>? _totals;

  /// Cash taken from customers that the driver still holds for TastyLife,
  /// currency => centimes (review F4). Not tied to the period: it is what
  /// they hold now, until handed in or taken off their next statement.
  final Map<String, int> cashHeld;

  /// One line per currency, the headline's first. An API from before RM-49
  /// sent only the headline, so that is the one line.
  List<EarningsTotal> get totals =>
      _totals ??
      [EarningsTotal(currency: currency, totalCentimes: totalCentimes, deliveryCount: deliveryCount)];

  /// The headline line: what [totalCentimes] is made of.
  EarningsTotal get headline => totals.firstWhere((t) => t.currency == currency, orElse: () => totals.first);

  /// The other currencies the period has money in.
  List<EarningsTotal> get otherTotals => totals.where((t) => t.currency != headline.currency).toList();

  bool get isEmpty => entries.isEmpty && adjustments.isEmpty;

  factory EarningsSummary.fromJson(Map<String, dynamic> json) {
    final totals = json['totals'] as List<dynamic>?;

    return EarningsSummary(
      period: json['period'] as String? ?? 'today',
      totalCentimes: json['total_centimes'] as int? ?? 0,
      deliveryCount: json['delivery_count'] as int? ?? 0,
      currency: json['currency'] as String? ?? 'CDF',
      totals: totals == null || totals.isEmpty
          ? null
          : totals.map((t) => EarningsTotal.fromJson(t as Map<String, dynamic>)).toList(),
      entries: (json['entries'] as List<dynamic>? ?? const [])
          .map((e) => EarningEntry.fromJson(e as Map<String, dynamic>))
          .toList(),
      adjustments: (json['adjustments'] as List<dynamic>? ?? const [])
          .map((e) => EarningAdjustment.fromJson(e as Map<String, dynamic>))
          .toList(),
      cashHeld: _cashHeld(json),
      since: DateTime.tryParse(json['since'] as String? ?? ''),
      onlineSeconds: (json['online_seconds'] as num?)?.toInt(),
      acceptanceRate: (json['acceptance_rate'] as num?)?.toDouble(),
      nextPayout: NextPayout.fromJson(json['next_payout']),
    );
  }

  static Map<String, int> _cashHeld(Map<String, dynamic> json) {
    final held = <String, int>{};
    for (final row in json['cash_held'] as List<dynamic>? ?? const []) {
      final map = row as Map<String, dynamic>;
      final amount = (map['held_centimes'] as num?)?.toInt() ?? 0;
      if (amount > 0) held[map['currency'] as String? ?? 'CDF'] = amount;
    }
    // An answer with only the headline figure.
    final headline = (json['cash_held_centimes'] as num?)?.toInt() ?? 0;
    if (held.isEmpty && headline > 0) held[json['currency'] as String? ?? 'CDF'] = headline;
    return held;
  }
}

class DeliveryHistoryEntry {
  const DeliveryHistoryEntry({
    required this.id,
    required this.stage,
    required this.stageLabel,
    required this.restaurant,
    this.branch,
    this.reference,
    this.deliveredAt,
    this.payoutCentimes,
    this.payoutCurrency = 'CDF',
  });

  final String id;
  final DeliveryStage stage;
  final String stageLabel;
  final String restaurant;
  final String? branch;
  final String? reference;
  final DateTime? deliveredAt;
  final int? payoutCentimes;
  final String payoutCurrency;

  factory DeliveryHistoryEntry.fromJson(Map<String, dynamic> json) => DeliveryHistoryEntry(
    id: json['id'] as String? ?? '',
    stage: DeliveryStage.fromWire(json['stage'] as String?),
    stageLabel: json['stage_label'] as String? ?? '',
    restaurant: json['restaurant'] as String? ?? '',
    branch: json['branch'] as String?,
    reference: json['reference'] as String?,
    deliveredAt: DateTime.tryParse(json['delivered_at'] as String? ?? ''),
    payoutCentimes: json['payout_centimes'] as int?,
    payoutCurrency: json['payout_currency'] as String? ?? 'CDF',
  );
}

/// One realtime event.
///
/// A notification that something changed, carrying identifiers rather than the
/// resource itself. The app refetches on receipt, which is what makes a missed
/// or replayed event harmless.
class RealtimeEvent {
  const RealtimeEvent({
    required this.id,
    required this.eventId,
    required this.type,
    required this.payload,
  });

  final int id;
  final String eventId;
  final String type;
  final Map<String, dynamic> payload;

  factory RealtimeEvent.fromJson(Map<String, dynamic> json) => RealtimeEvent(
    id: json['id'] as int? ?? 0,
    eventId: json['event_id'] as String? ?? '',
    type: json['type'] as String? ?? '',
    payload: json['payload'] as Map<String, dynamic>? ?? const {},
  );
}

class RealtimeBatch {
  const RealtimeBatch({
    required this.events,
    required this.cursor,
    required this.hasMore,
    required this.pollAfterSeconds,
    this.channels = const [],
    this.socket,
  });

  final List<RealtimeEvent> events;
  final int cursor;
  final bool hasMore;

  /// The server states the interval, so three clients do not each hard-code
  /// their own guess.
  final int pollAfterSeconds;

  /// The live-update channels this account may join (G-20), named by the
  /// server. Empty when the server pushes nothing.
  final List<String> channels;

  /// Where the live-update socket is ("key", "path", "url"), or null when
  /// the server offers none and the app only checks the feed.
  final Map<String, dynamic>? socket;

  factory RealtimeBatch.fromJson(Map<String, dynamic> json) => RealtimeBatch(
    events: (json['events'] as List<dynamic>? ?? const [])
        .map((e) => RealtimeEvent.fromJson(e as Map<String, dynamic>))
        .toList(),
    cursor: json['cursor'] as int? ?? 0,
    hasMore: json['has_more'] as bool? ?? false,
    pollAfterSeconds: json['poll_after_seconds'] as int? ?? 3,
    channels: (json['channels'] as List<dynamic>? ?? const []).whereType<String>().toList(),
    socket: (json['socket'] as Map?)?.cast<String, dynamic>(),
  );
}
