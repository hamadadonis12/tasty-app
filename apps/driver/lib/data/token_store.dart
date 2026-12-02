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

  /// This install's own random id, made once and kept on the phone. Tells
  /// the API which phone a sign-in and its push token belong to.
  Future<String> installId();
}

/// Keychain on iOS, EncryptedSharedPreferences on Android.
///
/// Not SharedPreferences. A bearer token is a credential that works until it
/// is revoked, and plain preferences are readable on a rooted or jailbroken
/// handset - which, for a fleet of delivery drivers on their own phones, is
/// not a hypothetical.
class SecureTokenStore implements TokenStore {
  SecureTokenStore({FlutterSecureStorage? storage})
    : _storage =
          storage ??
          const FlutterSecureStorage(
            // Android's defaults here are already AES-GCM with RSA key
            // wrapping through the KeyStore.
            aOptions: AndroidOptions(),
            // first_unlock rather than the stricter
            // first_unlock_this_device_only: a driver restoring to a
            // replacement handset should not be locked out of the app, and
            // the token is revocable from the admin side anyway.
            iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock),
          );

  static const _key = 'tastylife.driver.token';

  final FlutterSecureStorage _storage;

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String token) => _storage.write(key: _key, value: token);

  @override
  Future<void> clear() => _storage.delete(key: _key);

  static const _installKey = 'tastylife.driver.install';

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

/// For tests and for the widget previews.
class InMemoryTokenStore implements TokenStore {
  InMemoryTokenStore([this._token]);

  String? _token;

  @override
  Future<String?> read() async => _token;

  @override
  Future<void> write(String token) async => _token = token;

  @override
  Future<void> clear() async => _token = null;

  @override
  Future<String> installId() async => 'test-install';
}
