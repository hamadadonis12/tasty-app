import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../api/api_client.dart';
import '../api/result.dart';

/// Trust and safety in the customer app (enterprise gaps B4).
///
/// - App integrity: at sign-in and at checkout, asks the phone's system to
///   vouch for the app (Play Integrity on Android, App Attest or DeviceCheck
///   on iPhones) and sends the answer to the server. Off until the server
///   has the keys: it then says "not wanted" and nothing else happens. Never
///   holds up the customer: any problem is ignored, and the server's rules
///   decide what a missing check means.
/// - "Confirm it is you": a code to the customer's own phone when a risk
///   rule asks for one at checkout (STEP_UP_REQUIRED), and the one-order
///   pass that lets the retry through.
/// - Signed-in devices: the phones the account is signed in on, and signing
///   the others out.
class TrustSafety {
  TrustSafety({
    required ApiClient client,
    required Future<({String installId, String platform})?> Function() device,
    AppIntegrityBridge? bridge,
    this.timeout = const Duration(seconds: 8),
  })  : _client = client,
        _device = device,
        _bridge = bridge ?? const AppIntegrityBridge();

  final ApiClient _client;
  final Future<({String installId, String platform})?> Function() _device;
  final AppIntegrityBridge _bridge;

  /// The longest an integrity check may take before the customer goes on
  /// without it.
  final Duration timeout;

  Future<void>? _checking;

  /// Run the integrity check, at most one at a time. Never throws.
  Future<void> checkIntegrity() {
    final running = _checking;
    if (running != null) return running;

    final started = _checkIntegrity().timeout(timeout, onTimeout: () {}).catchError((Object _) {}).whenComplete(() {
      _checking = null;
    });
    _checking = started;
    return started;
  }

  Future<void> _checkIntegrity() async {
    final me = await _device();
    if (me == null || (me.platform != 'android' && me.platform != 'ios')) return;

    final challenge = await _challenge(me);
    if (challenge == null) return;

    final methods = challenge.methods;
    final body = <String, dynamic>{
      'install_id': me.installId,
      'app': 'customer',
      'platform': me.platform,
    };

    if (me.platform == 'android' && methods.contains('play_integrity')) {
      final token = await _bridge.playIntegrityToken(challenge.value);
      if (token == null) return;
      await _client.post('/integrity/verify', body: {...body, 'method': 'play_integrity', 'challenge': challenge.value, 'token': token});
      return;
    }

    if (me.platform == 'ios' && methods.contains('app_attest') && await _bridge.appAttestSupported()) {
      var keyId = await _bridge.storedAppAttestKey();

      if (keyId == null) {
        // Once per install: make the key and have Apple vouch for it.
        keyId = await _bridge.generateAppAttestKey();
        if (keyId == null) return;
        final attestation = await _bridge.attestAppAttestKey(keyId, challenge.value);
        if (attestation == null) return;
        final attested = await _client.post('/integrity/attest', body: {
          'install_id': me.installId,
          'app': 'customer',
          'key_id': keyId,
          'challenge': challenge.value,
          'attestation': attestation,
        });
        if ((attested.valueOrNull?['data'] as Map?)?['passed'] != true) return;
        await _bridge.storeAppAttestKey(keyId);

        // The challenge was used for the attestation: a new one for the check.
        final next = await _challenge(me);
        if (next == null) return;
        return _assert(body, keyId, next.value);
      }

      return _assert(body, keyId, challenge.value);
    }

    if (me.platform == 'ios' && methods.contains('device_check')) {
      final token = await _bridge.deviceCheckToken();
      if (token == null) return;
      await _client.post('/integrity/verify', body: {...body, 'method': 'device_check', 'challenge': challenge.value, 'token': token});
    }
  }

  Future<void> _assert(Map<String, dynamic> body, String keyId, String challenge) async {
    final assertion = await _bridge.assertAppAttestKey(keyId, challenge);
    if (assertion == null) return;
    final result = await _client.post('/integrity/verify', body: {
      ...body,
      'method': 'app_attest',
      'challenge': challenge,
      'key_id': keyId,
      'assertion': assertion,
    });

    // A key the server does not know (the server's data was reset, or the
    // app was restored onto another phone): made again next time.
    final reasons = ((result.valueOrNull?['data'] as Map?)?['reasons'] as List?) ?? const [];
    if (reasons.contains('unknown_key')) await _bridge.forgetAppAttestKey();
  }

  Future<({String value, List<String> methods})?> _challenge(({String installId, String platform}) me) async {
    final result = await _client.post('/integrity/challenge', body: {
      'install_id': me.installId,
      'app': 'customer',
      'platform': me.platform,
    });
    final data = result.valueOrNull?['data'];
    if (data is! Map || data['wanted'] != true || data['challenge'] is! String) return null;

    return (
      value: data['challenge'] as String,
      methods: ((data['methods'] as List?) ?? const []).whereType<String>().toList(),
    );
  }

  // --- "Confirm it is you" ----------------------------------------------------

  /// Send a code to the account's phone. The masked number it went to, and
  /// the code itself only where codes are simulated (demo builds).
  Future<Result<StepUpCode>> requestStepUpCode() async {
    final result = await _client.post('/customer/step-up/request');
    return result.fold<Result<StepUpCode>>(
      (json) {
        final data = (json['data'] as Map?) ?? const {};
        return Success<StepUpCode>((phone: data['phone'] as String? ?? '', code: data['code'] as String?));
      },
      (failure) => Failure<StepUpCode>(failure),
    );
  }

  /// Check the code; on success the next order carries the pass.
  Future<Result<void>> confirmStepUp(String code) async {
    final result = await _client.post('/customer/step-up/verify', body: {'code': code.trim()});
    return result.fold<Result<void>>(
      (json) {
        final pass = (json['data'] as Map?)?['step_up_token'];
        if (pass is String && pass.isNotEmpty) _client.useStepUpPass(pass);
        return const Success<void>(null);
      },
      (failure) => Failure<void>(failure),
    );
  }

  // --- Signed-in devices ------------------------------------------------------

  Future<Result<List<SignedInDevice>>> devices() async {
    final result = await _client.get('/customer/sessions');
    return result.fold<Result<List<SignedInDevice>>>(
      (json) => Success<List<SignedInDevice>>(
        ((json['data'] as List?) ?? const [])
            .whereType<Map>()
            .map((row) => SignedInDevice.fromJson(row.cast<String, dynamic>()))
            .toList(),
      ),
      (failure) => Failure<List<SignedInDevice>>(failure),
    );
  }

  Future<Result<void>> signOut(String deviceId) async {
    final result = await _client.delete('/customer/sessions/$deviceId');
    return result.fold<Result<void>>((_) => const Success<void>(null), (f) => Failure<void>(f));
  }

  /// Sign out every phone but this one. How many were signed out.
  Future<Result<int>> signOutOthers() async {
    final result = await _client.post('/customer/sessions/sign-out-others');
    return result.fold<Result<int>>(
      (json) => Success<int>(((json['data'] as Map?)?['signed_out'] as num?)?.toInt() ?? 0),
      (failure) => Failure<int>(failure),
    );
  }
}

/// Where a "confirm it is you" code went, masked, and the code itself only
/// where codes are simulated.
typedef StepUpCode = ({String phone, String? code});

/// One phone the account is signed in on.
class SignedInDevice {
  const SignedInDevice({
    required this.id,
    required this.name,
    required this.current,
    this.platform,
    this.signedInAt,
    this.lastUsedAt,
  });

  factory SignedInDevice.fromJson(Map<String, dynamic> json) => SignedInDevice(
        id: json['id']?.toString() ?? '',
        name: json['name'] as String? ?? '',
        current: json['current'] == true,
        platform: json['platform'] as String?,
        signedInAt: DateTime.tryParse(json['signed_in_at'] as String? ?? '')?.toLocal(),
        lastUsedAt: DateTime.tryParse(json['last_used_at'] as String? ?? '')?.toLocal(),
      );

  final String id;
  final String name;
  final bool current;
  final String? platform;
  final DateTime? signedInAt;
  final DateTime? lastUsedAt;
}

/// The phone's own integrity APIs, through the native side of the app
/// (channel "tastylife/app_integrity"; docs/security/app-integrity.md says
/// what the Android and iOS code must answer). Every call answers null or
/// false when the native side is missing or fails, so an app built before
/// the native part exists simply sends no check.
class AppIntegrityBridge {
  const AppIntegrityBridge({MethodChannel channel = const MethodChannel('tastylife/app_integrity')}) : _channel = channel;

  final MethodChannel _channel;

  Future<T?> _call<T>(String method, [Map<String, dynamic>? arguments]) async {
    if (kIsWeb) return null;
    try {
      return await _channel.invokeMethod<T>(method, arguments);
    } on MissingPluginException {
      return null;
    } on PlatformException {
      return null;
    }
  }

  /// Android: a Play Integrity token with [nonce] in it.
  Future<String?> playIntegrityToken(String nonce) => _call<String>('playIntegrityToken', {'nonce': nonce});

  /// iPhone: whether App Attest works on this phone (iOS 14+, not the Simulator).
  Future<bool> appAttestSupported() async => await _call<bool>('appAttestSupported') ?? false;

  /// iPhone: the App Attest key id this install already made, if any.
  Future<String?> storedAppAttestKey() => _call<String>('storedAppAttestKey');

  Future<void> storeAppAttestKey(String keyId) => _call<void>('storeAppAttestKey', {'keyId': keyId});

  Future<void> forgetAppAttestKey() => _call<void>('forgetAppAttestKey');

  Future<String?> generateAppAttestKey() => _call<String>('generateAppAttestKey');

  /// iPhone: Apple's attestation of the key over the challenge, base64.
  Future<String?> attestAppAttestKey(String keyId, String challenge) =>
      _call<String>('attestAppAttestKey', {'keyId': keyId, 'challenge': challenge});

  /// iPhone: the key's signature over the challenge, base64.
  Future<String?> assertAppAttestKey(String keyId, String challenge) =>
      _call<String>('assertAppAttestKey', {'keyId': keyId, 'challenge': challenge});

  /// iPhone without App Attest: a DeviceCheck token, base64.
  Future<String?> deviceCheckToken() => _call<String>('deviceCheckToken');
}
