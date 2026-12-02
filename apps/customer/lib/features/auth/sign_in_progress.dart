import 'dart:convert';

import 'package:flutter/foundation.dart';

import '../../domain/repositories/customer_repositories.dart';
import '../../state/local_store.dart';

/// How far a sign-in got before Android closed the app (audit CA-20).
///
/// The code arrives by text message. Reading it means leaving the app, and a
/// phone short of memory closes the app in the background - so the customer
/// came back to an empty sign-in sheet and had to ask for another code, which
/// the server then made them wait for. What is kept is enough to land them
/// back on "Enter your code" for the same number: the number, which step, the
/// sign-up's registration id, and when the code runs out. Never the code.
@immutable
class SignInProgress {
  const SignInProgress({
    required this.signUp,
    required this.phone,
    required this.savedAt,
    this.registrationId,
    this.expiresAt,
    this.resendAfter,
    this.simulated = false,
  });

  /// True while creating an account, false while signing in.
  final bool signUp;

  /// The number as the customer typed it.
  final String phone;

  final String? registrationId;
  final DateTime? expiresAt;
  final DateTime? resendAfter;
  final bool simulated;
  final DateTime savedAt;

  /// How long a sign-in is kept when the server gave no expiry.
  static const fallbackLifetime = Duration(minutes: 10);

  /// Whether the code it waits for can still be used.
  bool isCurrent(DateTime now) => now.isBefore(expiresAt ?? savedAt.add(fallbackLifetime));

  /// The challenge to show again. The code itself is not kept.
  OtpChallenge get challenge => OtpChallenge(
        sent: true,
        simulated: simulated,
        expiresAt: expiresAt,
        resendAfter: resendAfter,
        registrationId: registrationId,
      );

  Map<String, dynamic> toJson() => {
        'sign_up': signUp,
        'phone': phone,
        'registration_id': registrationId,
        'expires_at': expiresAt?.toUtc().toIso8601String(),
        'resend_after': resendAfter?.toUtc().toIso8601String(),
        'simulated': simulated,
        'saved_at': savedAt.toUtc().toIso8601String(),
      };

  static SignInProgress? fromJson(Object? json) {
    if (json is! Map) return null;
    final phone = json['phone'];
    final savedAt = DateTime.tryParse(json['saved_at'] as String? ?? '');
    if (phone is! String || phone.isEmpty || savedAt == null) return null;
    DateTime? time(String key) => DateTime.tryParse(json[key] as String? ?? '')?.toLocal();
    return SignInProgress(
      signUp: json['sign_up'] == true,
      phone: phone,
      registrationId: json['registration_id'] as String?,
      expiresAt: time('expires_at'),
      resendAfter: time('resend_after'),
      simulated: json['simulated'] == true,
      savedAt: savedAt.toLocal(),
    );
  }
}

/// Where [SignInProgress] is kept.
class SignInProgressStore {
  SignInProgressStore({LocalStore? store, DateTime Function()? clock})
      : _store = store ?? PreferencesLocalStore(),
        _clock = clock ?? DateTime.now;

  /// The app's own. Tests install one backed by memory.
  static SignInProgressStore instance = SignInProgressStore();

  static const _key = 'tastylife.sign_in_progress';

  final LocalStore _store;
  final DateTime Function() _clock;

  DateTime now() => _clock();

  /// The sign-in to pick up again, or null when there is none or its code
  /// has run out.
  Future<SignInProgress?> read() async {
    try {
      final raw = await _store.getString(_key);
      final progress = raw == null ? null : SignInProgress.fromJson(jsonDecode(raw));
      if (progress == null) return null;
      if (!progress.isCurrent(_clock())) {
        await clear();
        return null;
      }
      return progress;
    } catch (_) {
      return null;
    }
  }

  Future<void> save(SignInProgress progress) async {
    try {
      await _store.setString(_key, jsonEncode(progress.toJson()));
    } catch (_) {
      // Not kept; the customer asks for a new code after a restart.
    }
  }

  Future<void> clear() async {
    try {
      await _store.remove(_key);
    } catch (_) {
      // Nothing was kept.
    }
  }
}
