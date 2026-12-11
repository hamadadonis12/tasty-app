import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:tastylife_calls/tastylife_calls.dart';
import 'package:tastylife_push/tastylife_push.dart' show RemoteMessage;

import '../../api/api_client.dart';
import '../../api/api_error.dart';
import '../../l10n/tr.dart';
import '../../services/customer_live_updates.dart';
import '../../services/order_push_update.dart';
import '../session/customer_services.dart';
import '../session/customer_session.dart';

/// In-app calls for the customer (docs/ops/in-app-calls.md): "Call driver" on
/// the tracking screen calls the driver inside the app, over the internet,
/// and the driver's calls ring here. No phone number changes hands.
///
/// Started once in main.dart ([start]); [current] stays null in tests and in
/// a demo build without an API client, and the tracking screen then shows no
/// in-app call button.
class CustomerCalls with WidgetsBindingObserver {
  CustomerCalls._(this.controller, this._client, this._session);

  static CustomerCalls? current;

  final CallController controller;
  final ApiClient _client;
  final CustomerSession _session;
  String? _sentVoipToken;

  /// iPhone call pushes (PushKit), switched on per build once the app has
  /// the Voice over IP capability and the push service has
  /// APNS_VOIP_ENABLED. Off: an iPhone gets an ordinary alert for a call
  /// while the app is closed.
  static const pushKit = bool.fromEnvironment('CALLS_PUSHKIT');

  static CustomerCalls? start() {
    final services = CustomerServices.instance;
    final client = services.client;
    if (client == null) return null;

    final controller = CallController(
      api: CallApi(transportFor(client)),
      media: WebRtcCallMedia.new,
      ringer: CallKitRinger(appName: 'TastyLife'),
    );
    final calls = CustomerCalls._(controller, client, services.session);
    current = calls;

    WidgetsBinding.instance.addObserver(calls);
    // The live-update socket: a call ringing, answered, ended, or a message
    // from the driver's phone waiting.
    CustomerLiveUpdates.onCallEvent = (type, data) {
      final id = data['call_id'];
      if (type == 'call.ringing') unawaited(controller.checkForIncoming());
      controller.wake(id is String ? id : null);
    };
    final devices = services.devices;
    if (devices != null) {
      devices.notices.listen((notice) {
        final type = notice.data['type'];
        if (type == 'call.incoming') unawaited(controller.checkForIncoming());
        if (type == 'call.ended') controller.wake(notice.data['call_id']);
      });
      devices.opened.listen((notice) {
        if ((notice.data['type'] ?? '').startsWith('call.')) unawaited(controller.checkForIncoming());
      });
    }
    services.session.addListener(calls._onSession);
    calls._onSession();

    return calls;
  }

  /// The customer app's API client, as the calls code needs it.
  static CallTransport transportFor(ApiClient client) => (method, path, {body, query}) async {
        final result = method == 'GET' ? await client.get(path, query: query) : await client.post(path, body: body);
        return result.fold(
          (json) => CallResponse.ok(json['data']),
          (failure) => CallResponse.failed(
            message: failure.message,
            details: failure.details,
            status: failure.status,
            network: failure.code == ApiErrorCode.network,
          ),
        );
      };

  bool _wasSignedIn = false;

  void _onSession() {
    final signedIn = _session.isAuthenticated;
    if (signedIn == _wasSignedIn) return;
    _wasSignedIn = signedIn;

    if (signedIn) {
      unawaited(controller.checkForIncoming());
      unawaited(_registerVoipToken());
    } else if (controller.busy) {
      unawaited(controller.hangUp());
    }
  }

  /// The iPhone's PushKit token, so a call rings with the app closed.
  Future<void> _registerVoipToken() async {
    final devices = CustomerServices.instance.devices;
    if (!pushKit || defaultTargetPlatform != TargetPlatform.iOS || devices == null) return;
    try {
      final token = await CallKitRinger(appName: 'TastyLife').voipToken();
      if (token == null || token == _sentVoipToken) return;
      // The phone's usual record with the call token added: the ordinary
      // push token the server holds is kept.
      final body = (await devices.identity()).toJson()
        ..['app'] = 'customer'
        ..['voip_token'] = token;
      if ((await _client.post('/devices', body: body)).isSuccess) _sentVoipToken = token;
    } catch (e) {
      // Only the kind of error: the request it failed on carries this
      // phone's call push credential.
      debugPrint('Calls: this phone is not registered for incoming calls (${e.runtimeType})');
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && _session.isAuthenticated) {
      unawaited(controller.checkForIncoming());
      controller.wake();
    }
  }
}

/// The call screen over the whole app (put in MaterialApp.builder).
class CustomerCallOverlay extends StatelessWidget {
  const CustomerCallOverlay({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    final calls = CustomerCalls.current;
    if (calls == null) return child;

    return CallOverlay(controller: calls.controller, words: customerCallWords, child: child);
  }
}

/// "Call" beside the driver's name on the tracking screen: an in-app call,
/// free, with no number exchanged. Nothing when calls are not set up.
class CallDriverButton extends StatelessWidget {
  const CallDriverButton({super.key, required this.orderId});

  final String orderId;

  @override
  Widget build(BuildContext context) {
    final calls = CustomerCalls.current;
    if (calls == null) return const SizedBox.shrink();

    return IconButton.filledTonal(
      key: const Key('tracking-call-driver-in-app'),
      icon: const Icon(Icons.call),
      tooltip: tr('Call your driver in the app (free)'),
      onPressed: () => unawaited(calls.controller.callDriverOfOrder(orderId)),
    );
  }
}

/// The call screen's words, in the customer's language.
CallWords customerCallWords(BuildContext context) => CallWords(
      calling: (name) => tr('Calling {name}…', {'name': name}),
      isCalling: (name) => tr('{name} is calling', {'name': name}),
      connecting: tr('Connecting…'),
      reconnecting: tr('Reconnecting…'),
      poorNetwork: tr('Poor connection: the sound may cut out.'),
      noRelay: tr('Calls may not connect on mobile data right now.'),
      privateNote: tr('Free call over the internet. Phone numbers stay private.'),
      answer: tr('Answer'),
      decline: tr('Decline'),
      mute: tr('Mute'),
      unmute: tr('Unmute'),
      speaker: tr('Speaker'),
      hangUp: tr('End call'),
      close: tr('Close'),
      callByPhone: tr('Call by phone instead'),
      someone: tr('Your driver'),
      ended: (reason, refusal) => switch (reason) {
        CallEnd.hungUp || CallEnd.other => tr('Call ended'),
        CallEnd.remoteHungUp => tr('Your driver hung up.'),
        CallEnd.declined => tr('Call declined'),
        CallEnd.remoteDeclined => tr('Your driver could not answer. Try again in a moment.'),
        CallEnd.noAnswer => tr('No answer. Your driver may be on the road.'),
        CallEnd.missed => tr('Missed call'),
        CallEnd.cancelled => tr('Your driver hung up.'),
        CallEnd.failed => tr('The call could not connect. Check your signal and try again.'),
        // The server's own sentence says why (busy, too late after delivery).
        CallEnd.notAllowed => refusal ?? tr('Calls are not available right now.'),
        CallEnd.unavailable => refusal ?? tr('Calls are not available right now.'),
        CallEnd.microphoneDenied => tr('Allow the microphone in your phone settings to make calls.'),
      },
    );

/// Firebase runs this for a push that arrives while the app is in the
/// background or closed (Android; registered in main.dart): a call shows the
/// phone's full-screen incoming call or takes it down; anything else goes on
/// to the order card as before.
@pragma('vm:entry-point')
Future<void> customerBackgroundMessageWithCalls(RemoteMessage message) async {
  try {
    if (await showIncomingCallFromPush(message.data, appName: 'TastyLife')) return;
  } catch (e) {
    debugPrint('Background call push failed: $e');
    return;
  }
  await customerBackgroundMessage(message);
}
