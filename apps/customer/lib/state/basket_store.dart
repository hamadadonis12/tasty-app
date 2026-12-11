import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import '../features/checkout/payment_resume.dart';
import 'cart_controller.dart';
import 'local_store.dart';

/// Keeps the basket when Android closes the app in the background
/// (audit CA-20).
///
/// The basket lived only in memory, so switching to another app to answer a
/// call could empty it. It holds dish names, chosen options and quantities -
/// nothing about the person - and is cleared with the basket.
///
/// A basket that became an order still waiting for its mobile-money payment
/// is not lost either (plan P3): that order's payment opens again at launch,
/// with the basket kept for "Pay another way".
class BasketStore {
  BasketStore({BasketPersistence? store, PaymentResume? payments})
      : _store = store ?? PreferencesLocalStore(),
        _payments = payments ?? PaymentResume.instance;

  static const _key = 'tastylife.basket';

  final BasketPersistence _store;
  final PaymentResume _payments;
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

    // Asks nothing of the server unless an order was left waiting.
    unawaited(_payments.resumeOnLaunch());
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
