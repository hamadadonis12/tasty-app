import 'package:flutter/foundation.dart';

/// Why an item is not currently orderable.
enum Availability {
  /// Orderable now.
  available,

  /// Sold out for this service. Clears at the branch's next scheduled
  /// opening — deliberately NOT at midnight, because a kitchen trading past
  /// midnight must never have products silently reactivate mid-service.
  outUntilNextOpening,

  /// Off the menu until someone turns it back on.
  hidden,
}

extension AvailabilityLabel on Availability {
  String get label => switch (this) {
        Availability.available => 'Available',
        Availability.outUntilNextOpening => 'Out of stock until next opening',
        Availability.hidden => 'Hidden',
      };

  String get shortLabel => switch (this) {
        Availability.available => 'Available',
        Availability.outUntilNextOpening => 'Out of stock',
        Availability.hidden => 'Hidden',
      };
}

/// A branch's weekly opening schedule, reduced to what the availability reset
/// needs: the next time the doors open.
@immutable
class OpeningSchedule {
  const OpeningSchedule({required this.opensAt});

  /// Next scheduled opening, or null when the branch has no valid schedule —
  /// in which case out-of-stock items require manual restoration.
  final DateTime? opensAt;

  bool get isValid => opensAt != null;
}

@immutable
class Branch {
  const Branch({
    required this.id,
    required this.name,
    required this.isOpen,
    required this.liveOrders,
    required this.revenueTodayUsd,
    this.schedule = const OpeningSchedule(opensAt: null),
  });

  final String id;
  final String name;
  final bool isOpen;
  final int liveOrders;
  final double revenueTodayUsd;
  final OpeningSchedule schedule;
}

@immutable
class MenuItem {
  const MenuItem({
    required this.id,
    required this.branchId,
    required this.name,
    required this.category,
    required this.priceUsd,
    required this.stock,
    required this.availability,
    this.description = '',
  });

  final String id;
  final String branchId;
  final String name;
  final String category;
  final double priceUsd;
  final int stock;
  final Availability availability;
  final String description;

  MenuItem copyWith({
    String? name,
    String? category,
    double? priceUsd,
    int? stock,
    Availability? availability,
    String? description,
  }) =>
      MenuItem(
        id: id,
        branchId: branchId,
        name: name ?? this.name,
        category: category ?? this.category,
        priceUsd: priceUsd ?? this.priceUsd,
        stock: stock ?? this.stock,
        availability: availability ?? this.availability,
        description: description ?? this.description,
      );
}

@immutable
class StaffMember {
  const StaffMember({
    required this.id,
    required this.branchId,
    required this.name,
    required this.role,
    required this.covers,
    required this.avgPrepMinutes,
    required this.trendUp,
    this.onDuty = true,
  });

  final String id;
  final String branchId;
  final String name;
  final String role;
  final int covers;
  final double avgPrepMinutes;
  final bool trendUp;
  final bool onDuty;
}

/// Staged, unsaved edits to one item. Availability is deliberately absent —
/// it applies immediately (see the design doc).
@immutable
class ItemDraft {
  const ItemDraft({this.name, this.priceUsd, this.description, this.category});

  final String? name;
  final double? priceUsd;
  final String? description;
  final String? category;

  bool get isEmpty =>
      name == null &&
      priceUsd == null &&
      description == null &&
      category == null;

  ItemDraft merge(ItemDraft other) => ItemDraft(
        name: other.name ?? name,
        priceUsd: other.priceUsd ?? priceUsd,
        description: other.description ?? description,
        category: other.category ?? category,
      );

  MenuItem applyTo(MenuItem item) => item.copyWith(
        name: name,
        priceUsd: priceUsd,
        description: description,
        category: category,
      );
}

/// Thrown by the repository when a write cannot be completed.
class OwnerWriteException implements Exception {
  const OwnerWriteException(this.message);
  final String message;
  @override
  String toString() => message;
}
