import 'package:flutter/foundation.dart';

import 'owner_branch_store.dart';
import 'owner_models.dart';
import 'owner_repository.dart';

/// Per-item state of an immediate (availability) write.
enum WriteState { idle, saving, saved, failed }

/// Sentinel branch id for the read-only aggregate view.
const String kAllBranches = '__all__';

/// State for the restaurant-owner portal.
///
/// Two edit paths, deliberately different and deliberately distinguishable in
/// the UI:
///
/// * **Immediate** — availability. Applied optimistically, rolled back on
///   failure, with Saving / Saved / Retry surfaced per item.
/// * **Staged** — name, price, description, category. Held in [draftFor] until
///   [saveAll], guarded by [isDirty].
///
/// Writes are never queued offline (v1 decision); [canWrite] gates every write
/// control instead.
class OwnerController extends ChangeNotifier {
  OwnerController({
    required OwnerRepository repository,
    required this.accountId,
    OwnerBranchSelectionStore? branchStore,
    String? persistedBranchId,
  })  : _repo = repository,
        _store = branchStore,
        _persistedBranchId = persistedBranchId,
        // A silent default would let two different owners share one
        // preference key on a shared device.
        assert(
          accountId.length > 0,
          'accountId must be explicit — a persisted controller cannot be '
          'created without one.',
        );

  final OwnerRepository _repo;

  /// Scopes the stored branch so switching accounts on a shared device never
  /// restores someone else's branch.
  final String accountId;

  /// Optional: without a store the selection simply lives for the session.
  final OwnerBranchSelectionStore? _store;

  /// Test/eager override, used when the caller already knows the value.
  final String? _persistedBranchId;

  List<Branch> _branches = const [];
  List<Branch> get branches => _branches;

  String? _branchId;
  String? get branchId => _branchId;

  bool _loading = true;
  bool get loading => _loading;

  /// Set when a persisted branch could not be restored, so the UI can explain
  /// why the owner is somewhere else than they left off.
  String? branchRestoreNotice;

  List<MenuItem> _items = const [];
  List<StaffMember> _staff = const [];
  List<StaffMember> get staff => _staff;

  final Map<String, WriteState> _writeStates = {};
  final Map<String, String> _writeErrors = {};
  final Map<String, ItemDraft> _drafts = {};
  final Set<String> _selection = {};
  bool _selectionMode = false;

  bool get isAllBranches => _branchId == kAllBranches;

  /// Aggregate mode is read-only, and so is being offline.
  bool get canWrite => !isAllBranches && _repo.isOnline;
  bool get isOnline => _repo.isOnline;

  bool get selectionMode => _selectionMode;
  Set<String> get selection => Set.unmodifiable(_selection);

  bool get isDirty => _drafts.values.any((d) => !d.isEmpty);
  int get dirtyCount => _drafts.values.where((d) => !d.isEmpty).length;

  Branch? get branch =>
      _branches.where((b) => b.id == _branchId).cast<Branch?>().firstOrNull;

  /// Items with any staged edits applied, so the list shows what the owner
  /// typed rather than what the server still holds.
  List<MenuItem> get items => [
        for (final item in _items)
          if (_drafts[item.id] case final d?) d.applyTo(item) else item,
      ];

  WriteState writeState(String itemId) => _writeStates[itemId] ?? WriteState.idle;
  String? writeError(String itemId) => _writeErrors[itemId];
  ItemDraft draftFor(String itemId) => _drafts[itemId] ?? const ItemDraft();
  bool hasDraft(String itemId) => !(draftFor(itemId).isEmpty);

  Future<void> load() async {
    _loading = true;
    notifyListeners();

    _branches = await _repo.branches();

    // Validate the persisted branch: the owner may have lost access, or the
    // branch may no longer exist. A storage failure must not block the portal,
    // so [OwnerBranchSelectionStore.read] yields null rather than throwing.
    final persisted = _persistedBranchId ?? await _readStoredBranch();
    if (persisted == kAllBranches) {
      _branchId = kAllBranches;
    } else if (persisted != null &&
        _branches.any((b) => b.id == persisted)) {
      _branchId = persisted;
    } else {
      if (persisted != null) {
        branchRestoreNotice =
            'That branch is no longer available. Showing ${_branches.isEmpty ? "no branches" : _branches.first.name}.';
      }
      _branchId = _branches.isEmpty ? null : _branches.first.id;
      if (persisted != null) {
        if (_branchId != null) {
          // Replace the invalid stored value so the fallback sticks.
          await _persist(_branchId!);
        } else {
          // No accessible branches at all — drop the stale value rather than
          // keep pointing at something this owner can never reach again.
          await forgetStoredBranch();
        }
      }
    }

    await _loadBranchData();
    _loading = false;
    notifyListeners();
  }

  Future<void> _loadBranchData() async {
    final id = _branchId;
    if (id == null || id == kAllBranches) {
      _items = const [];
      _staff = const [];
      return;
    }
    _items = await _repo.menuItems(id);
    _staff = await _repo.staff(id);
  }

  /// Aggregates for the read-only all-branches view.
  ({int liveOrders, double revenue, int openBranches}) get aggregate => (
        liveOrders: _branches.fold(0, (s, b) => s + b.liveOrders),
        revenue: _branches.fold(0.0, (s, b) => s + b.revenueTodayUsd),
        openBranches: _branches.where((b) => b.isOpen).length,
      );

  /// Reads the stored branch, tolerating a broken store. The interface says
  /// implementations should return null rather than throw, but the portal must
  /// not depend on every implementation honouring that.
  Future<String?> _readStoredBranch() async {
    try {
      return await _store?.read(accountId);
    } catch (e) {
      debugPrint('Branch preference unreadable, continuing without it: $e');
      return null;
    }
  }

  /// Writes the selection through the store, swallowing failures: a
  /// preference must never block the portal.
  Future<void> _persist(String branchId) async {
    try {
      await _store?.write(accountId, branchId);
    } catch (_) {
      // Selection still applies for this session.
    }
  }

  /// Forgets the stored branch. Call on logout or account switch so the next
  /// owner on this device does not inherit it.
  Future<void> forgetStoredBranch() async {
    try {
      await _store?.clear(accountId);
    } catch (_) {
      // Nothing to do — the value is per-account and will be revalidated.
    }
  }

  /// Caller is responsible for resolving unsaved edits first — [isDirty] is
  /// the gate, enforced by the UI prompt. The selection is only persisted once
  /// that guard has been passed, so a cancelled navigation stores nothing.
  Future<void> selectBranch(String id) async {
    if (id == _branchId) return;
    _branchId = id;
    branchRestoreNotice = null;
    _selection.clear();
    _selectionMode = false;
    _writeStates.clear();
    _writeErrors.clear();
    _drafts.clear();
    notifyListeners();
    await _persist(id);
    await _loadBranchData();
    notifyListeners();
  }

  // ─── Immediate path: availability ──────────────────────────────────────

  /// Applies [next] optimistically and rolls back if the repository rejects
  /// it, leaving a Retry available.
  Future<void> setAvailability(String itemId, Availability next) async {
    if (!canWrite) return;
    final index = _items.indexWhere((m) => m.id == itemId);
    if (index == -1) return;

    final previous = _items[index].availability;
    _items = [..._items]..[index] = _items[index].copyWith(availability: next);
    _writeStates[itemId] = WriteState.saving;
    _writeErrors.remove(itemId);
    notifyListeners();

    try {
      await _repo.setAvailability(itemId, next);
      _writeStates[itemId] = WriteState.saved;
    } on OwnerWriteException catch (e) {
      // Roll back to exactly what the server still believes.
      final i = _items.indexWhere((m) => m.id == itemId);
      if (i != -1) {
        _items = [..._items]..[i] = _items[i].copyWith(availability: previous);
      }
      _writeStates[itemId] = WriteState.failed;
      _writeErrors[itemId] = e.message;
      _lastFailed[itemId] = next;
    }
    notifyListeners();
  }

  final Map<String, Availability> _lastFailed = {};

  /// Retries the availability write that failed for [itemId].
  Future<void> retryAvailability(String itemId) async {
    final target = _lastFailed[itemId];
    if (target == null) return;
    await setAvailability(itemId, target);
    if (_writeStates[itemId] == WriteState.saved) _lastFailed.remove(itemId);
  }

  // ─── Staged path: item fields ──────────────────────────────────────────

  void stageEdit(String itemId, ItemDraft draft) {
    if (!canWrite) return;
    _drafts[itemId] = draftFor(itemId).merge(draft);
    notifyListeners();
  }

  void discardDrafts() {
    _drafts.clear();
    notifyListeners();
  }

  Future<bool> saveAll() async {
    if (!canWrite) return false;
    final entries = _drafts.entries.where((e) => !e.value.isEmpty).toList();
    for (final e in entries) {
      try {
        await _repo.saveItem(e.key, e.value);
        _drafts.remove(e.key);
      } on OwnerWriteException catch (err) {
        _writeStates[e.key] = WriteState.failed;
        _writeErrors[e.key] = err.message;
        notifyListeners();
        return false;
      }
    }
    await _loadBranchData();
    notifyListeners();
    return true;
  }

  // ─── Selection / bulk ──────────────────────────────────────────────────

  void enterSelection() {
    if (!canWrite) return;
    _selectionMode = true;
    notifyListeners();
  }

  void exitSelection() {
    _selectionMode = false;
    _selection.clear();
    notifyListeners();
  }

  void toggleSelected(String itemId) {
    if (!_selection.remove(itemId)) _selection.add(itemId);
    notifyListeners();
  }

  void selectAll() {
    _selection
      ..clear()
      ..addAll(_items.map((m) => m.id));
    notifyListeners();
  }

  /// Bulk availability. Reversible, so the UI offers Undo — unlike the
  /// destructive/financial actions, which confirm up front instead.
  Future<Map<String, Availability>> bulkSetAvailability(
    Availability next,
  ) async {
    final previous = <String, Availability>{};
    for (final id in _selection.toList()) {
      final i = _items.indexWhere((m) => m.id == id);
      if (i == -1) continue;
      previous[id] = _items[i].availability;
      await setAvailability(id, next);
    }
    exitSelection();
    return previous;
  }

  /// Restores a prior availability map — the Undo for [bulkSetAvailability].
  Future<void> restoreAvailability(Map<String, Availability> previous) async {
    for (final entry in previous.entries) {
      await setAvailability(entry.key, entry.value);
    }
  }
}
