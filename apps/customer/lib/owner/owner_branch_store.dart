import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Persists **only** the owner's selected branch id.
///
/// Deliberately its own interface rather than part of `OwnerRepository`:
/// the repository is the backend seam, this is a local UI preference, and
/// `OwnerController` must not import a storage plugin.
///
/// Nothing else belongs here. Branch permissions, restaurant data, schedules
/// and inventory are server truth and must be fetched, never cached in
/// preferences where they would go stale and could be tampered with.
abstract class OwnerBranchSelectionStore {
  /// Selected branch id for [accountId], or null if nothing is stored.
  /// Returns null rather than throwing when storage is unavailable — a
  /// preference must never block the portal.
  Future<String?> read(String accountId);

  /// Stores [branchId] (which may be the all-branches sentinel) for
  /// [accountId]. Failures are swallowed; the session keeps its selection.
  Future<void> write(String accountId, String branchId);

  /// Clears the stored selection — on logout or account switch.
  Future<void> clear(String accountId);
}

/// `shared_preferences` implementation using the newer async API.
///
/// Keys are scoped per account so switching accounts on a shared device never
/// restores someone else's branch.
class SharedPrefsOwnerBranchStore implements OwnerBranchSelectionStore {
  SharedPrefsOwnerBranchStore({SharedPreferencesAsync? prefs}) : _injected = prefs;

  final SharedPreferencesAsync? _injected;

  /// Built lazily and inside the try blocks below.
  ///
  /// `SharedPreferencesAsync()` throws from its *constructor* when no platform
  /// implementation is registered — in a widget test, or on a platform without
  /// the plugin. Constructing it eagerly therefore took the whole portal down
  /// at build time. A preference must never do that.
  SharedPreferencesAsync get _prefs => _injected ?? SharedPreferencesAsync();

  static String keyFor(String accountId) => 'owner.selected_branch.$accountId';

  @override
  Future<String?> read(String accountId) async {
    try {
      return await _prefs.getString(keyFor(accountId));
    } catch (e) {
      debugPrint('Branch preference unreadable, continuing without it: $e');
      return null;
    }
  }

  @override
  Future<void> write(String accountId, String branchId) async {
    try {
      await _prefs.setString(keyFor(accountId), branchId);
    } catch (e) {
      // Non-fatal: the selection still applies for this session.
      debugPrint('Could not persist branch selection: $e');
    }
  }

  @override
  Future<void> clear(String accountId) async {
    try {
      await _prefs.remove(keyFor(accountId));
    } catch (e) {
      debugPrint('Could not clear branch selection: $e');
    }
  }
}

/// In-memory store for tests and the gallery.
class InMemoryOwnerBranchStore implements OwnerBranchSelectionStore {
  InMemoryOwnerBranchStore([Map<String, String>? seed])
      : _values = {...?seed};

  final Map<String, String> _values;

  /// When true, every operation throws — used to prove storage failure never
  /// blocks the portal.
  bool failing = false;

  int writes = 0;

  @override
  Future<String?> read(String accountId) async {
    if (failing) throw StateError('storage unavailable');
    return _values[accountId];
  }

  @override
  Future<void> write(String accountId, String branchId) async {
    writes++;
    if (failing) throw StateError('storage unavailable');
    _values[accountId] = branchId;
  }

  @override
  Future<void> clear(String accountId) async {
    if (failing) throw StateError('storage unavailable');
    _values.remove(accountId);
  }
}
