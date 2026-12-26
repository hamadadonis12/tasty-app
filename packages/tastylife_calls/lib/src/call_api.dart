import 'call_models.dart';

/// One answer from the TastyLife API, as an app's own client gives it.
///
/// Each app talks to the API through its own client (tokens, language,
/// retries); it hands the calls code this small shape instead, so the calls
/// code is the same in both apps.
class CallResponse {
  const CallResponse.ok(this.data)
      : ok = true,
        network = false,
        message = null,
        details = const {},
        status = null;

  const CallResponse.failed({
    required this.message,
    this.details = const {},
    this.status,
    this.network = false,
  })  : ok = false,
        data = null;

  final bool ok;

  /// The envelope's `data`.
  final Object? data;

  /// No answer at all (no signal, timeout).
  final bool network;

  /// The server's sentence, already in the person's language.
  final String? message;
  final Map<String, dynamic> details;
  final int? status;

  /// CALL_NOT_ALLOWED's details.reason: busy, window_closed, no_driver,
  /// not_party, not_callee, not_ringing, ended, too_many_signals.
  String? get reason => details['reason'] is String ? details['reason'] as String : null;
}

/// Sends one request: GET with [query], or POST with [body]; [path] is
/// relative to /api/v1.
typedef CallTransport = Future<CallResponse> Function(
  String method,
  String path, {
  Map<String, dynamic>? body,
  Map<String, String>? query,
});

/// A call request that did not work.
class CallApiException implements Exception {
  const CallApiException(this.response);

  final CallResponse response;

  @override
  String toString() => 'CallApiException(${response.status} ${response.reason ?? ''})';
}

/// The calls API (docs/ops/in-app-calls.md).
class CallApi {
  CallApi(this._send);

  final CallTransport _send;

  /// The customer calls the driver of their order.
  Future<CallInfo> callDriverOfOrder(String orderId) => _call('POST', '/customer/orders/$orderId/calls');

  /// The driver calls the customer of their delivery.
  Future<CallInfo> callCustomerOfDelivery(String deliveryId) => _call('POST', '/driver/delivery/$deliveryId/calls');

  /// The driver calls the restaurant the order comes from: its branch rings.
  Future<CallInfo> callRestaurantOfDelivery(String deliveryId) =>
      _call('POST', '/driver/delivery/$deliveryId/calls/restaurant');

  /// The call ringing for me, or the one I am in.
  Future<CallInfo?> current() async {
    final response = await _send('GET', '/calls/current');
    if (!response.ok) throw CallApiException(response);
    return CallInfo.fromJson(response.data);
  }

  Future<CallInfo> show(String callId) => _call('GET', '/calls/$callId');

  Future<CallInfo> accept(String callId) => _call('POST', '/calls/$callId/accept');

  Future<CallInfo> decline(String callId) => _call('POST', '/calls/$callId/decline');

  /// [reason]: hangup, failed (could not connect) or network (lost).
  Future<CallInfo> end(String callId, {String reason = 'hangup'}) =>
      _call('POST', '/calls/$callId/end', body: {'reason': reason});

  /// Sends offer, answer or candidates, in order, at most 30 at a time.
  Future<void> send(String callId, List<({String kind, String payload})> signals) async {
    for (var i = 0; i < signals.length; i += 30) {
      final batch = signals.sublist(i, i + 30 > signals.length ? signals.length : i + 30);
      final response = await _send('POST', '/calls/$callId/signals', body: {
        'signals': [
          for (final s in batch) {'kind': s.kind, 'payload': s.payload},
        ],
      });
      if (!response.ok) throw CallApiException(response);
    }
  }

  /// The call as it stands, and what the other phone sent after [after].
  Future<({CallInfo call, List<CallSignal> signals, int lastId})> read(String callId, int after) async {
    final response = await _send('GET', '/calls/$callId/signals', query: {'after': '$after'});
    if (!response.ok) throw CallApiException(response);

    final data = response.data is Map ? response.data as Map : const {};
    final call = CallInfo.fromJson(data['call']);
    if (call == null) throw CallApiException(const CallResponse.failed(message: null));

    final signals = <CallSignal>[];
    final list = data['signals'];
    if (list is List) {
      for (final s in list.whereType<Map>()) {
        final id = s['id'];
        final kind = s['kind'];
        final payload = s['payload'];
        if (id is num && kind is String && payload is String) {
          signals.add(CallSignal(id: id.toInt(), kind: kind, payload: payload));
        }
      }
    }
    final last = data['last_id'];

    return (call: call, signals: signals, lastId: last is num ? last.toInt() : after);
  }

  Future<CallInfo> _call(String method, String path, {Map<String, dynamic>? body}) async {
    final response = await _send(method, path, body: body);
    final call = response.ok ? CallInfo.fromJson(response.data) : null;
    if (call == null) throw CallApiException(response);
    return call;
  }
}
