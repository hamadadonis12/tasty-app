import 'owner_models.dart';

/// The seam between the owner portal UI and the backend.
///
/// Group 5 ships against [MockOwnerRepository]; the real implementation lands
/// with the orders/menu API (see docs/qa/backend-blockers.md). Nothing in the
/// UI may reach past this interface.
///
/// Writes either succeed or throw [OwnerWriteException]. They are **not**
/// queued while offline — see [isOnline] and the offline decision in the
/// design doc. Queue-and-sync waits for server-side idempotency, versioning
/// and conflict resolution.
abstract class OwnerRepository {
  /// Branches this owner can act on. Used to validate a persisted selection.
  Future<List<Branch>> branches();

  Future<List<MenuItem>> menuItems(String branchId);

  Future<List<StaffMember>> staff(String branchId);

  /// Applies immediately in the UI (optimistically) and is rolled back if this
  /// throws.
  Future<void> setAvailability(String itemId, Availability availability);

  /// Commits staged edits for one item.
  Future<void> saveItem(String itemId, ItemDraft draft);

  /// True when writes are possible. The UI disables write controls and shows a
  /// persistent banner when false.
  bool get isOnline;
}

/// In-memory repository with seeded data, used until the API exists.
///
/// [failNextWrite] and [isOnline] are test hooks: they let the rollback,
/// retry and offline paths be exercised without a network.
class MockOwnerRepository implements OwnerRepository {
  MockOwnerRepository({
    DateTime? now,
    this.latency = const Duration(milliseconds: 120),
  }) : _now = now ?? DateTime.now() {
    _seed();
  }

  final DateTime _now;
  final Duration latency;

  /// When set, the next write throws this and then clears — so a Retry can
  /// succeed, which is what the retry test needs.
  OwnerWriteException? failNextWrite;

  @override
  bool isOnline = true;

  late List<Branch> _branches;
  final Map<String, List<MenuItem>> _menu = {};
  final Map<String, List<StaffMember>> _staff = {};

  void _seed() {
    _branches = [
      Branch(
        id: 'gombe',
        name: 'Gombe',
        isOpen: true,
        liveOrders: 12,
        revenueTodayUsd: 1840.50,
        // Trades past midnight: opens again at 10:00 tomorrow.
        schedule: OpeningSchedule(
          opensAt: DateTime(_now.year, _now.month, _now.day + 1, 10),
        ),
      ),
      Branch(
        id: 'kasa-vubu',
        name: 'Kasa-Vubu',
        isOpen: true,
        liveOrders: 3,
        revenueTodayUsd: 615.00,
        schedule: OpeningSchedule(
          opensAt: DateTime(_now.year, _now.month, _now.day + 1, 11, 30),
        ),
      ),
      // No valid schedule: out-of-stock items here need manual restoration.
      const Branch(
        id: 'limete',
        name: 'Limete',
        isOpen: false,
        liveOrders: 0,
        revenueTodayUsd: 0,
      ),
    ];

    for (final b in _branches) {
      _menu[b.id] = [
        MenuItem(
          id: '${b.id}-moambe',
          branchId: b.id,
          name: 'Poulet Moambe',
          category: 'Signature Plates',
          priceUsd: 12.50,
          stock: 24,
          availability: Availability.available,
          description: 'Palm-nut sauce, chikwangue, pondu',
        ),
        MenuItem(
          id: '${b.id}-liboke',
          branchId: b.id,
          name: 'Liboke ya Mbisi',
          category: 'Signature Plates',
          priceUsd: 14.00,
          stock: 0,
          availability: Availability.outUntilNextOpening,
          description: 'River fish steamed in banana leaf',
        ),
        MenuItem(
          id: '${b.id}-saka',
          branchId: b.id,
          name: 'Saka Saka',
          category: 'Sides',
          priceUsd: 6.00,
          stock: 40,
          availability: Availability.available,
          description: 'Cassava leaves, peanut, smoked fish',
        ),
        MenuItem(
          id: '${b.id}-grill',
          branchId: b.id,
          name: 'Grilled Tilapia',
          category: 'Grills',
          priceUsd: 15.50,
          stock: 8,
          availability: Availability.hidden,
          description: 'Whole tilapia, pili-pili, plantain',
        ),
      ];
      _staff[b.id] = [
        StaffMember(
          id: '${b.id}-s1',
          branchId: b.id,
          name: 'Patrick Mbuyi',
          role: 'Head chef',
          covers: 48,
          avgPrepMinutes: 11.4,
          trendUp: true,
        ),
        StaffMember(
          id: '${b.id}-s2',
          branchId: b.id,
          name: 'Merveille Kanza',
          role: 'Grill',
          covers: 31,
          avgPrepMinutes: 14.9,
          trendUp: false,
        ),
        StaffMember(
          id: '${b.id}-s3',
          branchId: b.id,
          name: 'Rachel Kabila',
          role: 'Pass',
          covers: 52,
          avgPrepMinutes: 9.8,
          trendUp: true,
          onDuty: false,
        ),
      ];
    }
  }

  Future<void> _write() async {
    if (latency > Duration.zero) await Future<void>.delayed(latency);
    if (!isOnline) {
      throw const OwnerWriteException(
        'You are offline. Changes cannot be saved right now.',
      );
    }
    final failure = failNextWrite;
    if (failure != null) {
      failNextWrite = null; // so a Retry can succeed
      throw failure;
    }
  }

  @override
  Future<List<Branch>> branches() async => List.unmodifiable(_branches);

  @override
  Future<List<MenuItem>> menuItems(String branchId) async =>
      List.unmodifiable(_menu[branchId] ?? const []);

  @override
  Future<List<StaffMember>> staff(String branchId) async =>
      List.unmodifiable(_staff[branchId] ?? const []);

  @override
  Future<void> setAvailability(String itemId, Availability availability) async {
    await _write();
    for (final list in _menu.values) {
      final i = list.indexWhere((m) => m.id == itemId);
      if (i != -1) {
        list[i] = list[i].copyWith(availability: availability);
        return;
      }
    }
  }

  @override
  Future<void> saveItem(String itemId, ItemDraft draft) async {
    await _write();
    for (final list in _menu.values) {
      final i = list.indexWhere((m) => m.id == itemId);
      if (i != -1) {
        list[i] = draft.applyTo(list[i]);
        return;
      }
    }
  }
}
