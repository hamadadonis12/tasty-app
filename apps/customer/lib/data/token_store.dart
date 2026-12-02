import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Where the bearer token lives.
///
/// An interface so tests can substitute an in-memory store, and so the
/// platform dependency does not reach into the repositories.
abstract class TokenStore {
  Future<String?> read();

  Future<void> write(String token);

  Future<void> clear();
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
              iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock),
            );

  static const _key = 'tastylife.customer.token';

  final FlutterSecureStorage _storage;

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String token) => _storage.write(key: _key, value: token);

  @override
  Future<void> clear() => _storage.delete(key: _key);
}

/// For tests and widget previews.
class InMemoryTokenStore implements TokenStore {
  InMemoryTokenStore([this._token]);

  String? _token;

  @override
  Future<String?> read() async => _token;

  @override
  Future<void> write(String token) async => _token = token;

  @override
  Future<void> clear() async => _token = null;
}
