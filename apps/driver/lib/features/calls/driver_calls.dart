import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:tastylife_calls/tastylife_calls.dart';
import 'package:tastylife_push/tastylife_push.dart';

import '../../core/api_error.dart';
import '../../data/api_client.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// In-app calls for the driver (docs/ops/in-app-calls.md): the driver calls
/// the customer inside the app, over the internet, and the customer can call
/// the driver. No phone number changes hands; the phone call stays as a
/// fallback when an in-app call cannot be made.
///
/// Made once in main.dart ([start]); [current] is null in tests and in a
/// build where calls are not set up, and the app then offers the phone call
/// only, as before.
class DriverCalls with WidgetsBindingObserver {
  DriverCalls._(this.controller, this._client, this._devices, this._session);

  static DriverCalls? current;

  final CallController controller;
  final ApiClient _client;
  final DeviceRegistrar _devices;
  final DriverSession _session;

  /// The number of the delivery being called, for "Call by phone instead".
  String? _fallbackNumber;
  String? _sentVoipToken;

  /// iPhone call pushes (PushKit) are switched on per build once the app has
  /// the Voice over IP capability and the push service has
  /// APNS_VOIP_ENABLED (docs/ops/in-app-calls.md). Off: an iPhone gets an
  /// ordinary alert for a call while the app is closed.
  static const pushKit = bool.fromEnvironment('CALLS_PUSHKIT');

  static DriverCalls start({required ApiClient client, required DeviceRegistrar devices, required DriverSession session}) {
    final ringer = CallKitRinger(appName: 'TastyLife Driver');
    final controller = CallController(
      api: CallApi(transportFor(client)),
      media: WebRtcCallMedia.new,
      ringer: ringer,
    );
    final calls = DriverCalls._(controller, client, devices, session);
    current = calls;

    WidgetsBinding.instance.addObserver(calls);
    // Call events on the realtime feed: a call ringing for me, or a change
    // in the one I am in.
    DriverSession.onCallEvents = () {
      unawaited(controller.checkForIncoming());
      controller.wake();
    };
    // A push while the app is open.
    devices.notices.listen((notice) => calls._onPush(notice.data));
    // The notification of a call, tapped.
    devices.opened.listen((notice) {
      if ((notice.data['type'] ?? '').startsWith('call.')) unawaited(controller.checkForIncoming());
    });
    session.addListener(calls._onSession);
    calls._onSession();

    return calls;
  }

  /// The driver's app's API client, as the calls code needs it.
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

  /// "Call" on the delivery sheet: the customer, in the app. [phoneNumber],
  /// when the delivery has one, is offered if the call cannot be made.
  Future<void> callCustomer(String deliveryId, {String? phoneNumber}) {
    _fallbackNumber = (phoneNumber ?? '').isEmpty ? null : phoneNumber;
    return controller.callCustomerOfDelivery(deliveryId);
  }

  /// "Call" before the pickup: the restaurant, in the app (its branch
  /// rings in the portal). [phoneNumber] is offered if the call cannot be made.
  Future<void> callRestaurant(String deliveryId, {String? phoneNumber}) {
    _fallbackNumber = (phoneNumber ?? '').isEmpty ? null : phoneNumber;
    return controller.callRestaurantOfDelivery(deliveryId);
  }

  String? get fallbackNumber => controller.call?.outgoing == true ? _fallbackNumber : null;

  void _onPush(Map<String, String> data) {
    final type = data['type'];
    final id = data['call_id'];
    if (type == 'call.incoming') unawaited(controller.checkForIncoming());
    if (type == 'call.ended' && id != null) controller.wake(id);
  }

  bool _wasSignedIn = false;

  /// Signing in or out only; the session also changes for every poll.
  void _onSession() {
    final signedIn = _session.authState == AuthState.signedIn;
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
    if (!pushKit || defaultTargetPlatform != TargetPlatform.iOS) return;
    try {
      final token = await CallKitRinger(appName: 'TastyLife Driver').voipToken();
      if (token == null || token == _sentVoipToken) return;
      final me = await _devices.identity();
      // The phone's usual record with only the call token added: the
      // ordinary push token the server holds is kept.
      final body = me.toJson()
        ..['app'] = 'driver'
        ..['voip_token'] = token;
      if ((await _client.post('/devices', body: body)).isSuccess) _sentVoipToken = token;
    } catch (_) {
      // Not logged: the request carries this phone's call push credential.
      // Tried again at the next sign-in; calls still ring with the app open.
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed && _session.authState == AuthState.signedIn) {
      unawaited(controller.checkForIncoming());
      controller.wake();
    }
  }
}

/// The call screen over the whole app (put in MaterialApp.builder).
class DriverCallOverlay extends StatelessWidget {
  const DriverCallOverlay({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    final calls = DriverCalls.current;
    if (calls == null) return child;

    return CallOverlay(
      controller: calls.controller,
      words: driverCallWords,
      phoneFallback: () {
        final number = calls.fallbackNumber;
        return number == null ? null : () => unawaited(callNumber(context, number));
      },
      child: child,
    );
  }
}

/// The call screen's words, in the driver's language.
CallWords driverCallWords(BuildContext context) {
  final l = AppLocalizations.of(context);
  return CallWords(
    calling: l.callCalling,
    isCalling: l.callIsCalling,
    connecting: l.callConnecting,
    reconnecting: l.callReconnecting,
    poorNetwork: l.callPoorNetwork,
    noRelay: l.callNoRelay,
    privateNote: l.callPrivateNote,
    answer: l.callAnswer,
    decline: l.callDecline,
    mute: l.callMute,
    unmute: l.callUnmute,
    speaker: l.callSpeaker,
    hangUp: l.callHangUp,
    close: l.callClose,
    callByPhone: l.callByPhone,
    someone: l.callTheCustomer,
    ended: (reason, refusal) => switch (reason) {
      CallEnd.hungUp || CallEnd.other => l.callEndedHungUp,
      CallEnd.remoteHungUp => l.callEndedByOther,
      CallEnd.declined => l.callEndedDeclined,
      CallEnd.remoteDeclined => l.callEndedRemoteDeclined,
      CallEnd.noAnswer => l.callEndedNoAnswer,
      CallEnd.missed => l.callEndedMissed,
      CallEnd.cancelled => l.callEndedCancelled,
      CallEnd.failed => l.callEndedFailed,
      // The server's own sentence says why (busy, too late after delivery).
      CallEnd.notAllowed => refusal ?? l.callEndedUnavailable,
      CallEnd.unavailable => refusal ?? l.callEndedUnavailable,
      CallEnd.microphoneDenied => l.callEndedMicrophone,
    },
  );
}

/// Firebase runs this for a push that arrives while the app is in the
/// background or closed (Android; registered in main.dart): a ringing call
/// shows the phone's full-screen incoming call, a call that stopped ringing
/// takes it down. Everything else is left to the phone, as before.
@pragma('vm:entry-point')
Future<void> driverBackgroundMessage(RemoteMessage message) async {
  try {
    await showIncomingCallFromPush(message.data, appName: 'TastyLife Driver');
  } catch (_) {
    // Not logged: the push carries the call and the caller's details. The
    // call still shows when the app is next opened.
  }
}
