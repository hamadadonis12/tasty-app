import 'package:flutter/foundation.dart';

/// One call, as the API shows it to one of its two people
/// (GET /calls/{call}; docs/ops/in-app-calls.md).
@immutable
class CallInfo {
  const CallInfo({
    required this.id,
    required this.status,
    required this.outgoing,
    required this.me,
    required this.otherRole,
    required this.otherFirstName,
    required this.orderReference,
    this.orderId,
    this.deliveryId,
    this.ringingUntil,
    this.answeredAt,
    this.endedAt,
    this.endReason,
    this.durationSeconds,
    this.connection,
  });

  final String id;

  /// ringing, active, ended, declined, missed, cancelled or failed.
  final String status;

  /// True when this phone started the call.
  final bool outgoing;

  /// 'customer' or 'driver': this side.
  final String me;

  /// 'customer', 'driver' or 'restaurant': the other side. For the
  /// restaurant, [otherFirstName] is its branch's name.
  final String otherRole;

  /// The other person's first name, all the API ever gives ('' when unknown).
  final String otherFirstName;
  final String orderReference;
  final String? orderId;
  final String? deliveryId;
  final DateTime? ringingUntil;
  final DateTime? answeredAt;
  final DateTime? endedAt;
  final String? endReason;
  final int? durationSeconds;

  /// Where to connect through, with an expiring password; only while live.
  final CallConnection? connection;

  bool get isLive => status == 'ringing' || status == 'active';

  static CallInfo? fromJson(Object? json) {
    if (json is! Map) return null;
    final id = json['id'];
    final status = json['status'];
    if (id is! String || id.isEmpty || status is! String) return null;
    final other = json['other'] is Map ? json['other'] as Map : const {};

    return CallInfo(
      id: id,
      status: status,
      outgoing: json['direction'] == 'outgoing',
      me: json['me'] == 'driver' ? 'driver' : 'customer',
      otherRole: switch (other['role']) {
        'driver' => 'driver',
        // The restaurant calls the driver or the customer, or the driver calls it.
        'restaurant' => 'restaurant',
        _ => 'customer',
      },
      otherFirstName: other['first_name'] is String ? other['first_name'] as String : '',
      orderReference: json['order_reference'] is String ? json['order_reference'] as String : '',
      orderId: json['order_id'] is String ? json['order_id'] as String : null,
      deliveryId: json['delivery_id'] is String ? json['delivery_id'] as String : null,
      ringingUntil: _date(json['ringing_until']),
      answeredAt: _date(json['answered_at']),
      endedAt: _date(json['ended_at']),
      endReason: json['end_reason'] is String ? json['end_reason'] as String : null,
      durationSeconds: json['duration_seconds'] is num ? (json['duration_seconds'] as num).toInt() : null,
      connection: CallConnection.fromJson(json['connection']),
    );
  }

  /// The same call with a newer status, keeping what the newer answer left out.
  CallInfo merge(CallInfo newer) => CallInfo(
        id: id,
        status: newer.status,
        outgoing: outgoing,
        me: me,
        otherRole: otherRole,
        otherFirstName: newer.otherFirstName.isNotEmpty ? newer.otherFirstName : otherFirstName,
        orderReference: newer.orderReference.isNotEmpty ? newer.orderReference : orderReference,
        orderId: newer.orderId ?? orderId,
        deliveryId: newer.deliveryId ?? deliveryId,
        ringingUntil: newer.ringingUntil ?? ringingUntil,
        answeredAt: newer.answeredAt ?? answeredAt,
        endedAt: newer.endedAt ?? endedAt,
        endReason: newer.endReason ?? endReason,
        durationSeconds: newer.durationSeconds ?? durationSeconds,
        connection: newer.connection ?? connection,
      );

  static DateTime? _date(Object? value) => value is String ? DateTime.tryParse(value) : null;
}

/// STUN and relay (TURN) servers for one call, in WebRTC's own shape.
@immutable
class CallConnection {
  const CallConnection({required this.iceServers, required this.relay, this.expiresAt});

  final List<Map<String, dynamic>> iceServers;

  /// Whether our relay is available. Without it, phones on mobile data often
  /// cannot reach each other: the app warns before ringing.
  final bool relay;
  final DateTime? expiresAt;

  static CallConnection? fromJson(Object? json) {
    if (json is! Map) return null;
    final servers = json['ice_servers'];

    return CallConnection(
      iceServers: servers is List ? servers.whereType<Map>().map((s) => s.cast<String, dynamic>()).toList() : const [],
      relay: json['relay'] == true,
      expiresAt: json['expires_at'] is String ? DateTime.tryParse(json['expires_at'] as String) : null,
    );
  }
}

/// A technical message from the other phone (offer, answer or candidate).
@immutable
class CallSignal {
  const CallSignal({required this.id, required this.kind, required this.payload});

  final int id;
  final String kind;
  final String payload;
}

/// Where a call is, as the screens show it.
enum CallPhase {
  /// No call.
  idle,

  /// Asking the server to start a call.
  starting,

  /// I called; the other phone is ringing.
  ringingOut,

  /// Someone is calling me.
  ringingIn,

  /// Answered; the phones are connecting.
  connecting,

  /// Talking.
  connected,

  /// The connection dropped for a moment; trying to get it back.
  reconnecting,

  /// Over: see [CallEnd].
  ended,
}

/// Why a call is over, from this phone's side.
enum CallEnd {
  /// I hung up.
  hungUp,

  /// The other person hung up.
  remoteHungUp,

  /// I declined.
  declined,

  /// The other person declined.
  remoteDeclined,

  /// I called and nobody answered.
  noAnswer,

  /// Someone called me and I did not answer in time.
  missed,

  /// The caller hung up before I answered.
  cancelled,

  /// The phones could not connect, or the connection was lost.
  failed,

  /// The server refused the call (busy, outside the delivery's window, no
  /// driver yet): see [CallController.refusal].
  notAllowed,

  /// No answer from TastyLife (no signal), or calls are switched off.
  unavailable,

  /// The microphone was not allowed.
  microphoneDenied,

  /// The call was ended for being too long, or anything else.
  other,
}
