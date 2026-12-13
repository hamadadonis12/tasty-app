import 'driver_models.dart';

/// What a driver tapped while the phone had no signal (audit DA-17).
enum PendingActionKind {
  /// Move the delivery to the next stage: arrived, picked up, and so on.
  advance('advance'),

  /// The code the customer read out.
  handover('handover'),

  /// Ask operations for help.
  help('help');

  const PendingActionKind(this.wireValue);

  final String wireValue;

  static PendingActionKind? fromWire(String? value) {
    for (final kind in PendingActionKind.values) {
      if (kind.wireValue == value) return kind;
    }
    return null;
  }
}

/// One action waiting on the phone to be sent.
///
/// It is a request, not a result: the screen keeps showing the stage the
/// server last confirmed, and this only says what will be asked for when the
/// signal returns. [key] is the idempotency key the action was given when it
/// was tapped and is sent with every attempt, so an action whose first answer
/// was lost is recognised by the server instead of being carried out twice.
class PendingAction {
  const PendingAction({
    required this.key,
    required this.kind,
    required this.deliveryId,
    required this.queuedAt,
    this.toStage,
    this.code,
    this.cashCollectedCentimes,
    this.reason,
    this.label,
  });

  final String key;
  final PendingActionKind kind;
  final String deliveryId;
  final DateTime queuedAt;

  /// For [PendingActionKind.advance].
  final DeliveryStage? toStage;

  /// For [PendingActionKind.handover]. Kept only until it is sent, and only in
  /// the phone's secure storage.
  final String? code;

  /// For [PendingActionKind.handover] on a cash order: the cash the driver
  /// confirmed taking (staging report D3).
  final int? cashCollectedCentimes;

  /// For [PendingActionKind.help].
  final String? reason;

  /// The server's own words for the action when it was tapped ("I have
  /// collected the order"), so the waiting list reads like the button did.
  final String? label;

  Map<String, dynamic> toJson() => {
    'key': key,
    'kind': kind.wireValue,
    'delivery_id': deliveryId,
    'queued_at': queuedAt.toUtc().toIso8601String(),
    'to_stage': ?toStage?.wireValue,
    'code': ?code,
    'cash_collected_centimes': ?cashCollectedCentimes,
    'reason': ?reason,
    'label': ?label,
  };

  /// Null for anything this build cannot read back, which is dropped rather
  /// than sent half-understood.
  static PendingAction? fromJson(Map<String, dynamic> json) {
    final kind = PendingActionKind.fromWire(json['kind'] as String?);
    final key = json['key'] as String?;
    final deliveryId = json['delivery_id'] as String?;
    final queuedAt = DateTime.tryParse(json['queued_at'] as String? ?? '');

    if (kind == null || key == null || key.isEmpty || deliveryId == null || queuedAt == null) {
      return null;
    }

    final stage = json['to_stage'] as String?;
    final code = json['code'] as String?;

    if (kind == PendingActionKind.advance && stage == null) return null;
    if (kind == PendingActionKind.handover && (code == null || code.isEmpty)) return null;

    return PendingAction(
      key: key,
      kind: kind,
      deliveryId: deliveryId,
      queuedAt: queuedAt,
      toStage: stage == null ? null : DeliveryStage.fromWire(stage),
      code: code,
      cashCollectedCentimes: (json['cash_collected_centimes'] as num?)?.toInt(),
      reason: json['reason'] as String?,
      label: json['label'] as String?,
    );
  }
}
