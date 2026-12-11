import 'dart:convert';

import 'package:flutter/foundation.dart';

import '../../state/local_store.dart';

/// The choices made at the last checkout (plan C1, P1).
@immutable
class CheckoutChoices {
  const CheckoutChoices({this.paymentMethod, this.tipCentimes = 0, this.leaveAtDoor = false});

  static const none = CheckoutChoices();

  /// cash, or the mobile-money network last paid with.
  final String? paymentMethod;

  /// The tip last given; 0 for none.
  final int tipCentimes;

  /// Asked to have it left at the door last time.
  final bool leaveAtDoor;

  Map<String, dynamic> toJson() => {
        if (paymentMethod != null) 'payment_method': paymentMethod,
        'tip_centimes': tipCentimes,
        'leave_at_door': leaveAtDoor,
      };

  static CheckoutChoices fromJson(Object? json) {
    if (json is! Map) return none;
    final tip = json['tip_centimes'];
    return CheckoutChoices(
      paymentMethod: json['payment_method'] is String ? json['payment_method'] as String : null,
      tipCentimes: tip is int && tip > 0 ? tip : 0,
      leaveAtDoor: json['leave_at_door'] == true,
    );
  }
}

/// Remembers how the customer paid, tipped and had it handed over, so the
/// next checkout starts the same way (plan C1, P1: "the last payment method
/// and tip are pre-selected"). Kept on the phone: no amounts owed, no
/// numbers, nothing about the person.
class CheckoutMemory {
  CheckoutMemory({LocalStore? store}) : _store = store ?? PreferencesLocalStore();

  /// The app's memory. Tests put one with a memory store in its place.
  static CheckoutMemory instance = CheckoutMemory();

  static const _key = 'tastylife.checkout_choices';

  final LocalStore _store;

  /// What was chosen last time; nothing when it cannot be read.
  Future<CheckoutChoices> read() async {
    try {
      final raw = await _store.getString(_key);
      return raw == null ? CheckoutChoices.none : CheckoutChoices.fromJson(jsonDecode(raw));
    } catch (_) {
      return CheckoutChoices.none;
    }
  }

  Future<void> write(CheckoutChoices choices) async {
    try {
      await _store.setString(_key, jsonEncode(choices.toJson()));
    } catch (_) {
      // Not kept; the next checkout starts from the defaults.
    }
  }
}
