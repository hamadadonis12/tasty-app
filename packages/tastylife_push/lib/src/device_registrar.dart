import 'dart:async';

import 'package:flutter/foundation.dart';

import 'device_identity.dart';
import 'firebase_push_provider.dart';
import 'huawei_push_provider.dart';
import 'push_provider.dart';

/// Sends POST /devices with this body; true when the API accepted it.
typedef RegisterDevice = Future<bool> Function(Map<String, dynamic> body);

/// Sends DELETE /devices for this install.
typedef UnregisterDevice = Future<void> Function(String installId);

/// Picks the push provider for this phone.
typedef PushProviderFactory = Future<PushProvider> Function(DeviceIdentity identity);

/// The phone's record with the API, for one app.
///
/// - [deviceBlock] goes into every sign-up and sign-in request, so the
///   account knows from the start which phone and system it is on.
/// - [activate], once signed in: asks to allow notifications, sends the push
///   token, and sends it again whenever Firebase or Huawei replaces it.
/// - [deactivate], at sign-out: the phone stops receiving this account's
///   notifications.
///
/// Nothing here ever fails a sign-in or blocks the app: a phone that cannot
/// get a token is still recorded, and is updated on the next launch.
class DeviceRegistrar {
  DeviceRegistrar({
    required this.app,
    required Future<String> Function() installId,
    required this.appVersion,
    required RegisterDevice register,
    required UnregisterDevice unregister,
    DeviceInfoReader? info,
    PushProviderFactory? providerFor,
    this.tokenWait = const Duration(seconds: 3),
  })  : _installId = installId,
        _register = register,
        _unregister = unregister,
        _info = info ?? PluginDeviceInfoReader(),
        _providerFor = providerFor ?? defaultProviderFor;

  /// `customer` or `driver`.
  final String app;
  final String appVersion;

  /// How long a sign-in waits for the push token before going without it.
  final Duration tokenWait;

  final Future<String> Function() _installId;
  final RegisterDevice _register;
  final UnregisterDevice _unregister;
  final DeviceInfoReader _info;
  final PushProviderFactory _providerFor;

  Future<DeviceIdentity>? _identity;
  Future<PushProvider>? _provider;
  StreamSubscription<String>? _refreshes;
  bool _active = false;
  String? _lastToken;

  /// What push is doing on this phone, once [activate] has run: null before
  /// then. Shown in the log in plain words (staging QA P13, S8), so a build
  /// without Firebase is spotted on the first launch instead of after
  /// testers wonder why nothing arrives.
  PushStatus? get status => _status;
  PushStatus? _status;

  void _report(PushStatus status) {
    _status = status;
    debugPrint('[push] ${status.message}');
  }

  /// Firebase where this build has its settings, Huawei Push Kit on Huawei
  /// phones where it has a Huawei app id; otherwise no push.
  static Future<PushProvider> defaultProviderFor(DeviceIdentity identity) async {
    if (identity.isHuawei) {
      final huawei = HuaweiPushProvider.fromEnvironment();
      if (huawei != null) return huawei;
    }
    return await FirebasePushProvider.start(FirebaseSettings.fromEnvironment()) ?? const NoPushProvider();
  }

  Future<DeviceIdentity> identity() => _identity ??= () async {
        final details = await _info.read();
        return DeviceIdentity(
          installId: await _installId(),
          platform: details.platform,
          model: details.model,
          osVersion: details.osVersion,
          appVersion: appVersion,
        );
      }();

  Future<PushProvider> provider() => _provider ??= () async {
        try {
          return await _providerFor(await identity());
        } catch (e) {
          debugPrint('Push unavailable: $e');
          return const NoPushProvider();
        }
      }();

  /// The `device` block for a sign-up or sign-in request, or null if even
  /// the phone's details could not be read.
  Future<Map<String, dynamic>?> deviceBlock() async {
    try {
      final me = await identity();
      final push = await provider();
      final token = await push.token().timeout(tokenWait, onTimeout: () => null);
      return me.toJson(pushToken: token, pushService: push.service);
    } catch (e) {
      debugPrint('Device details not sent: $e');
      return null;
    }
  }

  /// After sign-in, or on launch with a saved session.
  Future<void> activate() async {
    if (_active) return;
    _active = true;

    try {
      final push = await provider();
      if (push.service == null) {
        _report(PushStatus.noSettings);
      } else if (!await push.requestPermission()) {
        _report(PushStatus.refused);
      }
      final token = await push.token();
      if (push.service != null && _status == null) {
        _report(token == null || token.isEmpty ? PushStatus.noToken : PushStatus.on);
      }
      await _send(token);

      _refreshes ??= push.tokenRefreshes.listen((token) {
        if (_active) unawaited(_send(token));
      });
    } catch (e) {
      debugPrint('Device registration failed: $e');
    }
  }

  /// At sign-out, while the session is still valid.
  Future<void> deactivate() async {
    if (!_active) return;
    _active = false;
    _lastToken = null;
    await _refreshes?.cancel();
    _refreshes = null;

    try {
      await _unregister((await identity()).installId);
    } catch (e) {
      debugPrint('Device unregistration failed: $e');
    }
  }

  /// The session ended without a sign-out (expired, revoked, suspended):
  /// stop here without calling the API, which would refuse anyway. The next
  /// sign-in moves the phone to whoever signs in.
  Future<void> forget() async {
    _active = false;
    _lastToken = null;
    await _refreshes?.cancel();
    _refreshes = null;
  }

  /// Notifications that arrive while the app is open.
  Stream<PushNotice> get notices async* {
    yield* (await provider()).notices;
  }

  /// Notifications the person tapped to open the app.
  Stream<PushNotice> get opened async* {
    yield* (await provider()).opened;
  }

  Future<void> _send(String? token) async {
    if (token != null && token == _lastToken) return;
    final push = await provider();
    final body = (await identity()).toJson(pushToken: token, pushService: push.service)..['app'] = app;

    try {
      if (await _register(body)) _lastToken = token;
    } catch (e) {
      debugPrint('Device registration failed: $e');
    }
  }
}

/// Whether this phone can get push notifications, and why not (staging QA
/// P13, S8).
enum PushStatus {
  /// Allowed, and the phone has a push token.
  on('ON: notifications allowed and a push token was sent with this phone.'),

  /// The build has no Firebase (or Huawei) settings: the app never even asks.
  noSettings('OFF: this build has no Firebase settings, so the app does not ask to send notifications '
      'and no push token reaches the server. Build with the Firebase files for its environment '
      '(scripts/mobile/firebase-config.sh, docs/ops/mobile-release.md).'),

  /// The person said no, or turned notifications off in the phone's settings.
  refused('OFF: notifications are not allowed for this app on this phone.'),

  /// Allowed, but no token came back (no Google services, no network, or on
  /// an iPhone the Apple push key is not in the Firebase project).
  noToken('OFF: notifications are allowed but the phone got no push token. On an iPhone, check that the '
      'Apple push key (.p8) is uploaded in the Firebase project; on Android, that Google Play services work.');

  const PushStatus(this.message);

  /// The line written to the log.
  final String message;
}
