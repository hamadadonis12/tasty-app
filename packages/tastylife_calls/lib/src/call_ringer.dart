import 'call_models.dart';

/// The phone's own call screens: CallKit on iPhones, the full-screen
/// incoming call on Android ([CallKitRinger]). Tests use a fake.
abstract class CallRinger {
  /// What the person did on those screens.
  Stream<RingerAction> get actions;

  /// Shows an incoming call (rings, even on the lock screen).
  Future<void> showIncoming(CallInfo call);

  /// Tells the system a call this phone made has started, so it keeps the
  /// sound going in the background like a phone call.
  Future<void> startOutgoing(CallInfo call);

  Future<void> connected(String callId);

  /// Takes the call off the system's screens.
  Future<void> end(String callId);

  /// Calls answered on the system screen before the app was running.
  Future<List<String>> answeredCalls();

  /// The iPhone's PushKit token for incoming calls, or null.
  Future<String?> voipToken();
}

enum RingerActionType { accepted, declined, ended, timedOut, muted, unmuted }

class RingerAction {
  const RingerAction(this.type, this.callId);
  final RingerActionType type;
  final String callId;
}
