import 'package:flutter/foundation.dart';

/// The signed-in customer, as the backend describes them.
///
/// A guest has no instance of this at all, rather than an empty one. That is
/// deliberate: an empty profile renders as a name-less account with a zero
/// balance, which looks like a customer who has lost their points.
@immutable
class CustomerProfile {
  const CustomerProfile({
    required this.id,
    required this.firstName,
    required this.lastName,
    required this.name,
    required this.phone,
    required this.phoneVerified,
    this.email,
    this.defaultAddressId,
    this.loyaltyPoints,
  });

  factory CustomerProfile.fromJson(Map<String, dynamic> json) {
    return CustomerProfile(
      id: json['id'] as String,
      firstName: json['first_name'] as String? ?? '',
      lastName: json['last_name'] as String? ?? '',
      name: json['name'] as String? ?? '',
      email: json['email'] as String?,
      phone: json['phone'] as String? ?? '',
      phoneVerified: json['phone_verified'] as bool? ?? false,
      defaultAddressId: json['default_address_id'] as String?,
      loyaltyPoints: json['loyalty_balance'] as int?,
    );
  }

  final String id;
  final String firstName;
  final String lastName;
  final String name;
  final String? email;
  final String phone;
  final bool phoneVerified;
  final String? defaultAddressId;

  /// Null when the caller did not ask for it, rather than a zero that would
  /// read as "you have no points".
  final int? loyaltyPoints;

  String get greetingName => firstName.isNotEmpty ? firstName : name.split(' ').first;
}

/// One delivery address the customer has saved.
@immutable
class CustomerAddress {
  const CustomerAddress({
    required this.id,
    required this.address,
    required this.lat,
    required this.lng,
    this.label,
    this.commune,
    this.neighbourhood,
    this.building,
    this.unit,
    this.floor,
    this.landmark,
    this.instructions,
    this.h3Cell,
    this.isDefault = false,
  });

  factory CustomerAddress.fromJson(Map<String, dynamic> json) {
    return CustomerAddress(
      id: json['id'] as String,
      label: json['label'] as String?,
      address: json['address'] as String? ?? '',
      commune: json['commune'] as String?,
      neighbourhood: json['neighbourhood'] as String?,
      building: json['building'] as String?,
      unit: json['unit'] as String?,
      floor: json['floor'] as String?,
      landmark: json['landmark'] as String?,
      instructions: json['instructions'] as String?,
      lat: _toDouble(json['lat']),
      lng: _toDouble(json['lng']),
      h3Cell: json['h3_cell'] as String?,
      isDefault: json['is_default'] as bool? ?? false,
    );
  }

  final String id;
  final String? label;
  final String address;
  final String? commune;
  final String? neighbourhood;
  final String? building;
  final String? unit;
  final String? floor;
  final String? landmark;
  final String? instructions;
  final double lat;
  final double lng;
  final String? h3Cell;
  final bool isDefault;

  String get displayLabel => label ?? 'Address';

  /// The second line under the label: the parts that were actually filled in.
  String get detail {
    final parts = [building, unit, floor, neighbourhood, commune]
        .whereType<String>()
        .where((p) => p.trim().isNotEmpty);

    return parts.isEmpty ? address : '$address · ${parts.join(', ')}';
  }
}

/// Whether TastyLife delivers to a point at all, before any restaurant is
/// named. Answered by the backend, never guessed from a radius in the app.
@immutable
class Serviceability {
  const Serviceability({
    required this.serviceable,
    required this.branchCount,
    this.h3Cell,
  });

  factory Serviceability.fromJson(Map<String, dynamic> json) {
    return Serviceability(
      serviceable: json['serviceable'] as bool? ?? false,
      branchCount: json['branch_count'] as int? ?? 0,
      h3Cell: json['h3_cell'] as String?,
    );
  }

  final bool serviceable;
  final int branchCount;
  final String? h3Cell;
}

double _toDouble(Object? value) {
  if (value is num) return value.toDouble();
  if (value is String) return double.tryParse(value) ?? 0;
  return 0;
}
