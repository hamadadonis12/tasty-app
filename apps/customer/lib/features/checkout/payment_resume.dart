import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';

import '../../state/local_store.dart';
import '../session/customer_services.dart';
import '../session/customer_session.dart';
import 'payment_waiting_screen.dart';

/// An order waiting for its mobile-money payment, as kept on the phone.
@immutable
class PendingPayment {
  const PendingPayment({required this.orderId, this.methodLabel = '', this.started = false, this.basket});

  final String orderId;

  /// The network, as the API named it ("M-Pesa").
  final String methodLabel;

  /// The phone had already been asked: on coming back, the app goes on
  /// waiting for that answer instead of asking again.
  final bool started;

  /// The bag the order came from, so "Pay another way" can bring it back.
  final Map<String, dynamic>? basket;

  PendingPayment copyWith({bool? started}) =>
      PendingPayment(orderId: orderId, methodLabel: methodLabel, started: started ?? this.started, basket: basket);

  Map<String, dynamic> toJson() => {
        'order_id': orderId,
        'method_label': methodLabel,
        'started': started,
        if (basket != null) 'basket': basket,
      };

  static PendingPayment? fromJson(Object? json) {
    if (json is! Map) return null;
    final id = json['order_id'];
    if (id is! String || id.isEmpty) return null;
    final basket = json['basket'];
    return PendingPayment(
      orderId: id,
      methodLabel: json['method_label'] as String? ?? '',
      started: json['started'] == true,
      basket: basket is Map ? basket.cast<String, dynamic>() : null,
    );
  }
}

/// Coming back to an order that waits for its payment (plan P3).
///
/// A customer approving a mobile-money payment leaves the app for their
/// phone's prompt, and Android may close the app meanwhile. Opening it again
/// used to land on Home, with the payment nowhere in sight. The order is
/// kept here while it waits; at the next launch the payment opens again,
/// over Home, and goes on waiting for the phone's answer.
///
/// Only the order's id, the network's name and the bag are kept: no number
/// and no amount.
class PaymentResume {
  PaymentResume({LocalStore? store}) : _store = store ?? PreferencesLocalStore();

  /// The app's. Tests put one with a memory store in its place.
  static PaymentResume instance = PaymentResume();

  static const _key = 'tastylife.pending_payment';

  final LocalStore _store;

  Future<void> remember(PendingPayment pending) async {
    try {
      await _store.setString(_key, jsonEncode(pending.toJson()));
    } catch (_) {
      // Not kept: the order still shows "Pay now" under Orders.
    }
  }

  Future<PendingPayment?> read() async {
    try {
      final raw = await _store.getString(_key);
      return raw == null ? null : PendingPayment.fromJson(jsonDecode(raw));
    } catch (_) {
      return null;
    }
  }

  /// Paid, cancelled or expired: nothing to come back to.
  Future<void> forget() async {
    try {
      await _store.remove(_key);
    } catch (_) {
      // Nothing was kept.
    }
  }

  /// At launch: an order left waiting for its payment opens its payment
  /// again once the customer is signed back in. Nothing at all happens - not
  /// even a request - when none was left.
  Future<void> resumeOnLaunch({CustomerSession? session, NavigatorState? navigator}) async {
    final pending = await read();
    if (pending == null) return;

    final s = session ?? CustomerServices.instance.session;
    if (!await _signedIn(s)) {
      // Signed out since: the order is the account's, not this phone's.
      if (!s.restorePending) await forget();
      return;
    }

    final result = await s.ordering.order(pending.orderId);
    final failure = result.failureOrNull;
    // No connection: tried again at the next launch.
    if (failure != null && failure.code.isRetryable) return;
    final order = result.valueOrNull;
    if (order == null || !order.canPayNow) {
      await forget();
      return;
    }

    final nav = navigator ?? await _rootNavigator();
    if (nav == null || !nav.mounted) return;
    unawaited(nav.push(MaterialPageRoute<void>(
      builder: (_) => PaymentWaitingScreen(order: order, pending: pending, resume: this),
    )));
  }

  /// Whether the customer is signed in, once the session has finished
  /// starting.
  static Future<bool> _signedIn(CustomerSession session) async {
    if (session.isStarting) {
      final started = Completer<void>();
      void listener() {
        if (!session.isStarting && !started.isCompleted) started.complete();
      }

      session.addListener(listener);
      await started.future;
      session.removeListener(listener);
    }
    return session.isAuthenticated;
  }

  /// The app's navigator, once a frame has been drawn.
  static Future<NavigatorState?> _rootNavigator() async {
    await WidgetsBinding.instance.endOfFrame;
    NavigatorState? found;
    void visit(Element element) {
      if (found != null) return;
      if (element is StatefulElement && element.state is NavigatorState) {
        found = element.state as NavigatorState;
        return;
      }
      element.visitChildElements(visit);
    }

    WidgetsBinding.instance.rootElement?.visitChildElements(visit);
    return found;
  }
}
