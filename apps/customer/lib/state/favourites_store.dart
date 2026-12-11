import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';

import 'cart_controller.dart';
import 'local_store.dart';

/// Keeps a guest's favourite restaurants on the phone (TL-048).
///
/// A signed-in customer's favourites are saved with their account (G-103);
/// a guest's lived only in memory and were gone after a restart. They are
/// kept here until the guest signs in, when they join the account's
/// favourites (see AppState).
class GuestFavouritesStore {
  GuestFavouritesStore({LocalStore? store}) : _store = store ?? PreferencesLocalStore();

  static const key = 'tastylife.guest_favourites';

  final LocalStore _store;

  /// Put the saved favourites back, then save each change made as a guest.
  Future<void> attach(CartController cart, {required bool Function() isGuest}) async {
    try {
      final saved = await _store.getString(key);
      final decoded = saved == null ? null : jsonDecode(saved);
      if (decoded is List && cart.favoriteCount == 0) {
        cart.replaceFavorites(decoded.whereType<String>());
      }
    } catch (e) {
      debugPrint('Saved favourites unreadable: $e');
    }

    cart.addListener(() {
      if (isGuest()) unawaited(_save(cart.favoriteIds));
    });
  }

  /// Forget the guest's copy, once it has joined an account.
  Future<void> clear() async {
    try {
      await _store.remove(key);
    } catch (e) {
      debugPrint('Saved favourites not cleared: $e');
    }
  }

  Future<void> _save(List<String> ids) async {
    try {
      if (ids.isEmpty) {
        await _store.remove(key);
      } else {
        await _store.setString(key, jsonEncode(ids));
      }
    } catch (e) {
      debugPrint('Favourites not saved: $e');
    }
  }
}
