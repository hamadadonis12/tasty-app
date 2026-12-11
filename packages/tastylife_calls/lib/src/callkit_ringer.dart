import 'package:flutter/foundation.dart';
import 'package:flutter_callkit_incoming/entities/entities.dart' as ck;
import 'package:flutter_callkit_incoming/flutter_callkit_incoming.dart' as ck;

import 'call_models.dart';
import 'call_ringer.dart';

/// The phone's own call screens through flutter_callkit_incoming: CallKit on
/// iPhones (the system incoming call screen, also on the lock screen and
/// with the app closed, woken by PushKit in AppDelegate.swift), and a
/// full-screen incoming call with ringtone on Android.
///
/// What the system screen shows: the other person's first name, and as the
/// "number" the order reference. Never a phone number.
class CallKitRinger implements CallRinger {
  CallKitRinger({required this.appName, this.accentColor = '#F5A623'});

  /// "TastyLife" or "TastyLife Driver".
  final String appName;
  final String accentColor;

  @override
  Stream<RingerAction> get actions => ck.FlutterCallkitIncoming.onEvent
      .map(_action)
      .where((action) => action != null)
      .cast<RingerAction>();

  /// flutter_callkit_incoming 3 sends typed events: the call's id is in the
  /// event's CallKitParams, or on the event itself for timeouts and mute.
  static RingerAction? _action(ck.CallEvent? event) {
    final (RingerActionType, String)? action = switch (event) {
      ck.CallEventActionCallAccept(:final callKitParams) => (RingerActionType.accepted, callKitParams.id),
      ck.CallEventActionCallDecline(:final callKitParams) => (RingerActionType.declined, callKitParams.id),
      ck.CallEventActionCallEnded(:final callKitParams) => (RingerActionType.ended, callKitParams.id),
      ck.CallEventActionCallTimeout(:final id) => (RingerActionType.timedOut, id),
      ck.CallEventActionCallToggleMute(:final id, :final isMuted) => (isMuted ? RingerActionType.muted : RingerActionType.unmuted, id),
      _ => null,
    };
    if (action == null || action.$2.isEmpty) return null;

    return RingerAction(action.$1, action.$2);
  }

  @override
  Future<void> showIncoming(CallInfo call) => ck.FlutterCallkitIncoming.showCallkitIncoming(
        params(
          id: call.id,
          name: call.otherFirstName,
          orderReference: call.orderReference,
          appName: appName,
          accentColor: accentColor,
          ringFor: call.ringingUntil?.difference(DateTime.now()),
        ),
      );

  @override
  Future<void> startOutgoing(CallInfo call) => ck.FlutterCallkitIncoming.startCall(
        params(id: call.id, name: call.otherFirstName, orderReference: call.orderReference, appName: appName, accentColor: accentColor),
      );

  @override
  Future<void> connected(String callId) => ck.FlutterCallkitIncoming.setCallConnected(callId);

  @override
  Future<void> end(String callId) => ck.FlutterCallkitIncoming.endCall(callId);

  @override
  Future<List<String>> answeredCalls() async {
    try {
      final calls = await ck.FlutterCallkitIncoming.activeCalls();
      return [
        for (final call in calls)
          if (call.id.isNotEmpty && call.isAccepted) call.id,
      ];
    } catch (_) {
      return const [];
    }
  }

  @override
  Future<String?> voipToken() async {
    if (defaultTargetPlatform != TargetPlatform.iOS) return null;
    try {
      final token = await ck.FlutterCallkitIncoming.getDevicePushTokenVoIP();
      return token is String && token.isNotEmpty ? token : null;
    } catch (_) {
      return null;
    }
  }

  /// The settings of one system call screen. Also used by the background
  /// push handler ([showIncomingCallFromPush]), which has no app around it.
  static ck.CallKitParams params({
    required String id,
    required String name,
    required String orderReference,
    required String appName,
    String accentColor = '#F5A623',
    Duration? ringFor,
  }) {
    final words = SystemCallWords.forDevice();
    final ring = ringFor == null || ringFor.inSeconds < 5 ? const Duration(seconds: 45) : ringFor;

    return ck.CallKitParams(
      id: id,
      nameCaller: name.isEmpty ? appName : name,
      appName: appName,
      handle: orderReference,
      type: 0,
      duration: ring.inMilliseconds,
      missedCallNotification: ck.NotificationParams(
        showNotification: true,
        isShowCallback: false,
        subtitle: words.missed,
      ),
      extra: <String, dynamic>{'call_id': id, 'order_reference': orderReference},
      android: ck.AndroidParams(
        isCustomNotification: true,
        isShowLogo: false,
        ringtonePath: 'system_ringtone_default',
        backgroundColor: '#1F1F1F',
        actionColor: accentColor,
        textColor: '#FFFFFF',
        incomingCallNotificationChannelName: words.incomingChannel,
        missedCallNotificationChannelName: words.missedChannel,
        isShowCallID: false,
        // The buttons of Android's full-screen call; iPhones label their own.
        textAccept: words.answer,
        textDecline: words.decline,
      ),
      ios: ck.IOSParams(
        handleType: 'generic',
        supportsVideo: false,
        maximumCallGroups: 1,
        maximumCallsPerCallGroup: 1,
        audioSessionMode: 'voiceChat',
        audioSessionActive: true,
        supportsDTMF: false,
        supportsHolding: false,
        supportsGrouping: false,
        supportsUngrouping: false,
        ringtonePath: 'system_ringtone_default',
      ),
    );
  }
}

/// The few words on the system call screen, in the phone's language: French
/// (also for Lingala and Kikongo phones), English otherwise. Chosen here
/// because a call pushed to a closed app is shown before the app has loaded
/// its own translations.
class SystemCallWords {
  const SystemCallWords({
    required this.answer,
    required this.decline,
    required this.missed,
    required this.incomingChannel,
    required this.missedChannel,
  });

  final String answer;
  final String decline;
  final String missed;
  final String incomingChannel;
  final String missedChannel;

  static const english = SystemCallWords(
    answer: 'Answer',
    decline: 'Decline',
    missed: 'Missed call',
    incomingChannel: 'Incoming calls',
    missedChannel: 'Missed calls',
  );

  static const french = SystemCallWords(
    answer: 'Répondre',
    decline: 'Refuser',
    missed: 'Appel manqué',
    incomingChannel: 'Appels entrants',
    missedChannel: 'Appels manqués',
  );

  static SystemCallWords forLanguage(String languageCode) =>
      languageCode == 'en' ? english : french;

  static SystemCallWords forDevice() => forLanguage(PlatformDispatcher.instance.locale.languageCode);
}

/// For an app's background push handler (Android: a Firebase data message
/// while the app is closed or in the background). Shows the system incoming
/// call screen for "call.incoming" and takes it down for "call.ended".
/// Returns true when the message was about a call.
Future<bool> showIncomingCallFromPush(Map<String, dynamic> data, {required String appName}) async {
  final type = data['type'];
  final id = data['call_id'];
  if (id is! String || id.isEmpty) return false;

  if (type == 'call.incoming') {
    await ck.FlutterCallkitIncoming.showCallkitIncoming(CallKitRinger.params(
      id: id,
      name: data['caller_name'] is String ? data['caller_name'] as String : '',
      orderReference: data['order_reference'] is String ? data['order_reference'] as String : '',
      appName: appName,
    ));
    return true;
  }

  if (type == 'call.ended') {
    // Answered calls carry on: "active" means answered on this person's
    // other phone, or here.
    if (data['status'] != 'active') await ck.FlutterCallkitIncoming.endCall(id);
    return true;
  }

  return false;
}
