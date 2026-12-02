import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'cart_controller.dart';

/// Keeps the basket when Android closes the app in the background
/// (audit CA-20).
///
/// The basket lived only in memory, so switching to another app to answer a
/// call could empty it. It holds dish names, chosen options and quantities -
/// nothing about the person - and is cleared with the basket.
class BasketStore {
  BasketStore({BasketPersistence? store}) : _store = store ?? _PreferencesPersistence();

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
abstract class BasketPersistence {
  Future<String?> getString(String key);
  Future<void> setString(String key, String value);
  Future<void> remove(String key);
}

class _PreferencesPersistence implements BasketPersistence {
  final _prefs = SharedPreferencesAsync();

  @override
  Future<String?> getString(String key) => _prefs.getString(key);

  @override
  Future<void> setString(String key, String value) => _prefs.setString(key, value);

  @override
  Future<void> remove(String key) => _prefs.remove(key);
}

/// For tests.
class MemoryBasketPersistence implements BasketPersistence {
  final Map<String, String> values = {};

  @override
  Future<String?> getString(String key) async => values[key];

  @override
  Future<void> setString(String key, String value) async => values[key] = value;

  @override
  Future<void> remove(String key) async => values.remove(key);
}

