import 'dart:math';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Where the bearer token lives.
///
/// An interface so tests can substitute an in-memory store, and so the
/// platform dependency does not reach into the repositories.
abstract class TokenStore {
  Future<String?> read();

  Future<void> write(String token);

  Future<void> clear();

  /// When the stored token was written, or null if that is not known (a
  /// token kept by an older version of the app). Used to swap the token for
  /// a new one before its thirty days run out (RM-41).
  Future<DateTime?> writtenAt();

  /// A random name for this install, made once and kept (audit NF-086).
  /// Every phone sent "customer-app", so signing in on one phone signed the
  /// customer out of every other.
  Future<String> installId();
}

/// Keychain on iOS, EncryptedSharedPreferences on Android.
///
/// Not SharedPreferences. A bearer token is a credential that works until it
/// is revoked, and plain preferences are readable on a rooted or jailbroken
/// handset. Nothing else about the customer is stored here either: an address
/// or a phone number written to ordinary preferences outlives the session and
/// is readable by anything that can read the app's sandbox.
class SecureTokenStore implements TokenStore {
  SecureTokenStore({FlutterSecureStorage? storage})
      : _storage = storage ??
            const FlutterSecureStorage(
              aOptions: AndroidOptions(),
              // This device only (audit NF-091): with plain first_unlock the
              // token went into iCloud and encrypted backups and came back
              // signed in on a new phone.
              iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock_this_device),
            );

  static const _key = 'tastylife.customer.token';

  final FlutterSecureStorage _storage;

  @override
  Future<String?> read() => _storage.read(key: _key);

  static const _writtenKey = 'tastylife.customer.token_written_at';

  @override
  Future<void> write(String token) async {
    await _storage.write(key: _key, value: token);
    await _storage.write(key: _writtenKey, value: DateTime.now().toUtc().toIso8601String());
  }

  @override
  Future<void> clear() async {
    await _storage.delete(key: _key);
    await _storage.delete(key: _writtenKey);
  }

  @override
  Future<DateTime?> writtenAt() async {
    final value = await _storage.read(key: _writtenKey);
    return value == null ? null : DateTime.tryParse(value);
  }

  static const _installKey = 'tastylife.customer.install';

  @override
  Future<String> installId() async {
    final existing = await _storage.read(key: _installKey);
    if (existing != null && existing.isNotEmpty) return existing;
    final random = Random.secure();
    final id = List.generate(16, (_) => random.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
    await _storage.write(key: _installKey, value: id);
    return id;
  }
}

/// For tests and widget previews.
class InMemoryTokenStore implements TokenStore {
  InMemoryTokenStore([this._token, this._writtenAt]);

  String? _token;
  DateTime? _writtenAt;

  @override
  Future<String?> read() async => _token;

  @override
  Future<void> write(String token) async {
    _token = token;
    _writtenAt = DateTime.now();
  }

  @override
  Future<void> clear() async {
    _token = null;
    _writtenAt = null;
  }

  @override
  Future<DateTime?> writtenAt() async => _writtenAt;

  @override
  Future<String> installId() async => 'test-install';
}
