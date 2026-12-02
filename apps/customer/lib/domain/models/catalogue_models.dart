import 'package:flutter/foundation.dart';

/// A restaurant that can reach the chosen point, as the backend ranked it.
///
/// Identified by [slug] for anything the app looks up locally - bundled logos
/// and food photography - because a display name is not an identifier. It gets
/// renamed, re-cased and translated, and matching on it means the artwork
/// quietly disappears the day someone fixes an apostrophe.
@immutable
class ServiceableRestaurant {
  const ServiceableRestaurant({
    required this.id,
    required this.branchId,
    required this.slug,
    required this.name,
    required this.branchName,
    required this.isOpen,
    required this.orderable,
    required this.promoted,
    this.description,
    this.address,
    this.etaMinutes,
    this.nextOpeningAt,
  });

  factory ServiceableRestaurant.fromJson(Map<String, dynamic> json) {
    final eta = json['eta'];

    return ServiceableRestaurant(
      id: json['id'] as String,
      branchId: json['branch_id'] as String,
      slug: json['slug'] as String? ?? '',
      name: json['name'] as String? ?? '',
      branchName: json['branch'] as String? ?? '',
      description: json['description'] as String?,
      address: json['address'] as String?,
      isOpen: json['is_open'] as bool? ?? false,
      orderable: json['orderable'] as bool? ?? false,
      promoted: json['promoted'] as bool? ?? false,
      etaMinutes: eta is num ? eta.round() : (eta is Map ? (eta['minutes'] as num?)?.round() : null),
      nextOpeningAt: json['next_opening_at'] as String?,
    );
  }

  final String id;
  final String branchId;
  final String slug;
  final String name;
  final String branchName;
  final String? description;
  final String? address;

  /// Open right now, in the branch's own timezone, decided by the backend.
  final bool isOpen;

  /// Coverage, opening hours and restaurant status already combined. The app
  /// renders this rather than deciding it.
  final bool orderable;

  final bool promoted;
  final int? etaMinutes;
  final String? nextOpeningAt;
}

@immutable
class BranchMenu {
  const BranchMenu({
    required this.restaurantId,
    required this.restaurantName,
    required this.branchId,
    required this.branchName,
    required this.categories,
    this.description,
    this.address,
    this.preparationMinutes,
  });

  factory BranchMenu.fromJson(Map<String, dynamic> json) {
    final restaurant = (json['restaurant'] as Map?)?.cast<String, dynamic>() ?? const {};
    final branch = (json['branch'] as Map?)?.cast<String, dynamic>() ?? const {};

    return BranchMenu(
      restaurantId: restaurant['id'] as String? ?? '',
      restaurantName: restaurant['name'] as String? ?? '',
      description: restaurant['description'] as String?,
      branchId: branch['id'] as String? ?? '',
      branchName: branch['name'] as String? ?? '',
      address: branch['address'] as String?,
      preparationMinutes: branch['preparation_minutes'] as int?,
      categories: ((json['categories'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => MenuCategoryDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String restaurantId;
  final String restaurantName;
  final String? description;
  final String branchId;
  final String branchName;
  final String? address;
  final int? preparationMinutes;
  final List<MenuCategoryDto> categories;

  Iterable<MenuItemDto> get allItems => categories.expand((c) => c.items);

  MenuItemDto? itemById(String id) {
    for (final item in allItems) {
      if (item.id == id) return item;
    }
    return null;
  }
}

@immutable
class MenuCategoryDto {
  const MenuCategoryDto({required this.id, required this.name, required this.items});

  factory MenuCategoryDto.fromJson(Map<String, dynamic> json) {
    return MenuCategoryDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      items: ((json['items'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => MenuItemDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String id;
  final String name;
  final List<MenuItemDto> items;
}

@immutable
class MenuItemDto {
  const MenuItemDto({
    required this.id,
    required this.name,
    required this.priceCentimes,
    required this.available,
    required this.modifierGroups,
    this.assetKey,
    this.description,
    this.imageUrl,
    this.availability,
    this.outOfStockUntil,
  });

  factory MenuItemDto.fromJson(Map<String, dynamic> json) {
    return MenuItemDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      assetKey: json['asset_key'] as String?,
      description: json['description'] as String?,
      priceCentimes: json['price_centimes'] as int? ?? 0,
      imageUrl: json['image_url'] as String?,
      available: json['available'] as bool? ?? true,
      availability: json['availability'] as String?,
      outOfStockUntil: json['out_of_stock_until'] as String?,
      modifierGroups: ((json['modifier_groups'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ModifierGroupDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String id;
  final String name;

  /// The stable handle the app looks its bundled photograph up by.
  ///
  /// Keyed rather than name-matched: a display name is presentation, and
  /// matching on one means the picture disappears the day somebody fixes an
  /// apostrophe. Null for an item the backend has no bundled artwork for.
  final String? assetKey;

  final String? description;
  final int priceCentimes;

  /// Absent for the demo catalogue, which ships its photography as bundled
  /// assets. A network image is not substituted: the ordering journey has to
  /// render on a slow connection.
  final String? imageUrl;

  final bool available;
  final String? availability;
  final String? outOfStockUntil;
  final List<ModifierGroupDto> modifierGroups;
}

@immutable
class ModifierGroupDto {
  const ModifierGroupDto({
    required this.id,
    required this.name,
    required this.required,
    required this.minSelect,
    required this.maxSelect,
    required this.modifiers,
  });

  factory ModifierGroupDto.fromJson(Map<String, dynamic> json) {
    return ModifierGroupDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      required: json['required'] as bool? ?? false,
      minSelect: json['min_select'] as int? ?? 0,
      maxSelect: json['max_select'] as int? ?? 1,
      modifiers: ((json['modifiers'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => ModifierDto.fromJson(e.cast<String, dynamic>()))
          .toList(growable: false),
    );
  }

  final String id;
  final String name;

  // ignore: avoid_field_initializers_in_const_classes
  final bool required;
  final int minSelect;
  final int maxSelect;
  final List<ModifierDto> modifiers;

  /// The least a customer may choose here. A group flagged required needs one
  /// even when its stated minimum is zero - the same rule the backend applies.
  int get effectiveMinimum => required ? (minSelect < 1 ? 1 : minSelect) : minSelect;

  bool get allowsMultiple => maxSelect == 0 || maxSelect > 1;
}

@immutable
class ModifierDto {
  const ModifierDto({required this.id, required this.name, required this.priceDeltaCentimes});

  factory ModifierDto.fromJson(Map<String, dynamic> json) {
    return ModifierDto(
      id: json['id'] as String? ?? '',
      name: json['name'] as String? ?? '',
      priceDeltaCentimes: json['price_delta_centimes'] as int? ?? 0,
    );
  }

  final String id;
  final String name;
  final int priceDeltaCentimes;
}

/// A dish found by the server's search (audit CA-32), in a branch that can
/// reach the customer - whether or not its menu was opened on this phone.
class SearchDish {
  const SearchDish({
    required this.id,
    required this.name,
    required this.priceCentimes,
    required this.branchId,
  });

  factory SearchDish.fromJson(Map<String, dynamic> json) => SearchDish(
        id: json['id'] as String? ?? '',
        name: json['name'] as String? ?? '',
        priceCentimes: json['price_centimes'] as int? ?? 0,
        branchId: json['branch_id'] as String? ?? '',
      );

  final String id;
  final String name;
  final int priceCentimes;
  final String branchId;
}

