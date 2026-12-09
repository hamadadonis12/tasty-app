import 'dart:convert';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../domain/models/pending_action.dart';

/// Where actions waiting for a signal are kept (audit DA-17).
///
/// On the phone rather than in memory, so an action tapped in a dead zone is
/// still sent if the app is closed or the phone restarts before the signal
/// returns. Each saved queue names the driver it belongs to: a queue is never
/// sent under somebody else's sign-in on a shared phone.
abstract class PendingActionStore {
  /// The actions saved for [driverId], oldest first. Empty for anyone else.
  Future<List<PendingAction>> read(String driverId);

  Future<void> write(String driverId, List<PendingAction> actions);

  Future<void> clear();
}

/// Keychain on iOS, encrypted preferences on Android - the same place as the
/// sign-in token. A queued handover code is the customer's, and a delivery
/// address can be worked out from the delivery it belongs to.
class SecurePendingActionStore implements PendingActionStore {
  SecurePendingActionStore({FlutterSecureStorage? storage})
    : _storage =
          storage ??
          const FlutterSecureStorage(
            aOptions: AndroidOptions(),
            iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock),
          );

  static const _key = 'tastylife.driver.pending-actions';

  final FlutterSecureStorage _storage;

  @override
  Future<List<PendingAction>> read(String driverId) async {
    try {
      return decodePendingActions(await _storage.read(key: _key), driverId);
    } catch (_) {
      // Storage that cannot be read must not stop the driver working.
      return const [];
    }
  }

  @override
  Future<void> write(String driverId, List<PendingAction> actions) async {
    try {
      if (actions.isEmpty) {
        await _storage.delete(key: _key);
      } else {
        await _storage.write(key: _key, value: encodePendingActions(driverId, actions));
      }
    } catch (_) {
      // The queue still works for as long as the app stays open.
    }
  }

  @override
  Future<void> clear() async {
    try {
      await _storage.delete(key: _key);
    } catch (_) {
      // Nothing more to do: signing out goes ahead regardless.
    }
  }
}

/// For tests, and for when nothing should outlive the app.
class InMemoryPendingActionStore implements PendingActionStore {
  String? _saved;

  /// What would be on disk, so a test can check what was kept.
  String? get saved => _saved;

  @override
  Future<List<PendingAction>> read(String driverId) async => decodePendingActions(_saved, driverId);

  @override
  Future<void> write(String driverId, List<PendingAction> actions) async {
    _saved = actions.isEmpty ? null : encodePendingActions(driverId, actions);
  }

  @override
  Future<void> clear() async => _saved = null;
}

String encodePendingActions(String driverId, List<PendingAction> actions) => jsonEncode({
  'driver': driverId,
  'actions': actions.map((a) => a.toJson()).toList(),
});

List<PendingAction> decodePendingActions(String? raw, String driverId) {
  if (raw == null || raw.isEmpty) return const [];

  try {
    final decoded = jsonDecode(raw);
    if (decoded is! Map || decoded['driver'] != driverId) return const [];

    final list = decoded['actions'];
    if (list is! List) return const [];

    return list
        .whereType<Map>()
        .map((e) => PendingAction.fromJson(e.cast<String, dynamic>()))
        .whereType<PendingAction>()
        .toList();
  } catch (_) {
    return const [];
  }
}
