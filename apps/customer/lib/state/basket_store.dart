import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'cart_controller.dart';
import 'local_store.dart';

/// Keeps the basket when Android closes the app in the background
/// (audit CA-20).
///
/// The basket lived only in memory, so switching to another app to answer a
/// call could empty it. It holds dish names, chosen options and quantities -
/// nothing about the person - and is cleared with the basket.
class BasketStore {
  BasketStore({BasketPersistence? store}) : _store = store ?? PreferencesLocalStore();

  static const _key = 'tastylife.basket';

  final BasketPersistence _store;
  Timer? _pending;

  /// Write now, without waiting for the pause after the last change.
  Future<void> flush(CartController cart) {
    _pending?.cancel();
    return _save(cart);
  }

  /// Put the saved basket back, then save every change from now on.
  Future<void> attach(CartController cart) async {
    try {
      final saved = await _store.getString(_key);
      if (saved != null) {
        final decoded = jsonDecode(saved);
        if (decoded is Map<String, dynamic>) cart.restoreBasket(decoded);
      }
    } catch (e) {
      debugPrint('Saved basket unreadable: $e');
    }

    cart.addListener(() => _scheduleSave(cart));
  }

  void _scheduleSave(CartController cart) {
    // A burst of taps on + is one save.
    _pending?.cancel();
    _pending = Timer(const Duration(milliseconds: 400), () => unawaited(_save(cart)));
  }

  Future<void> _save(CartController cart) async {
    try {
      if (cart.items.isEmpty) {
        await _store.remove(_key);
      } else {
        await _store.setString(_key, jsonEncode(cart.basketToJson()));
      }
    } catch (e) {
      debugPrint('Basket not saved: $e');
    }
  }
}

/// Where the basket is written; the phone's preferences in the app.
typedef BasketPersistence = LocalStore;

/// For tests.
typedef MemoryBasketPersistence = MemoryLocalStore;
