import 'package:shared_preferences/shared_preferences.dart';

/// A few small values kept on the phone between launches (audit CA-20).
///
/// Android closes apps in the background whenever it needs the memory, so
/// anything that lives only in memory - the basket, where the customer wants
/// their food, the half-finished sign-in - is lost the moment they switch to
/// their messages to read a code. What is kept here is what it takes to pick
/// up where they left off, and nothing more.
///
/// Every read and write can fail (no preference store in a widget test, a
/// platform error); callers treat a failure as "nothing saved".
abstract class LocalStore {
  Future<String?> getString(String key);
  Future<void> setString(String key, String value);
  Future<void> remove(String key);
}

/// The phone's own preferences. Created on first use, so that building one
/// never throws where there is no preference store at all.
class PreferencesLocalStore implements LocalStore {
  SharedPreferencesAsync? _prefs;

  SharedPreferencesAsync get _store => _prefs ??= SharedPreferencesAsync();

  @override
  Future<String?> getString(String key) => _store.getString(key);

  @override
  Future<void> setString(String key, String value) => _store.setString(key, value);

  @override
  Future<void> remove(String key) => _store.remove(key);
}

/// For tests: the same contract, in memory.
class MemoryLocalStore implements LocalStore {
  final Map<String, String> values = {};

  @override
  Future<String?> getString(String key) async => values[key];

  @override
  Future<void> setString(String key, String value) async => values[key] = value;

  @override
  Future<void> remove(String key) async => values.remove(key);
}
