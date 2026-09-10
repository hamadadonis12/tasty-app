import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// The lock-screen card is presentational. It must never be able to take the
/// order flow down — on a device that denied notifications (or has no
/// notification surface at all, as in this test binding) checkout, the stage
/// simulation and the in-app tracker must all behave exactly as before.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    CartController.instance.markActiveOrderReceived();
  });

  test('placing an order succeeds with notifications unavailable', () {
    final cart = CartController.instance;
    cart.add(const CartItem(
      id: 'i1',
      name: 'Poulet Moambe',
      price: 12.5,
      image: '',
    ));

    final order = cart.placeOrder(
      deliveryFee: 2.0,
      serviceFee: 1.0,
      paymentLabel: 'Orange Money',
    );

    expect(order.orderId, isNotEmpty);
    expect(cart.activeOrder, isNotNull);
    expect(cart.simStage, 'placed');
  });

  test('stage transitions still advance and log without a notification', () {
    final cart = CartController.instance;
    cart.add(const CartItem(id: 'i1', name: 'Fufu', price: 8, image: ''));
    cart.placeOrder(
      deliveryFee: 2.0,
      serviceFee: 1.0,
      paymentLabel: 'Cash',
    );

    // Walk the journey the way the lock-screen card would be driven.
    cart.jumpSimToProgress(0.20);
    expect(cart.simStage, 'preparing');
    cart.jumpSimToProgress(0.50);
    expect(cart.simStage, 'outForDelivery');
    cart.jumpSimToProgress(0.95);
    expect(cart.simStage, 'arrived');

    // Each transition should have appended to the in-app feed regardless of
    // whether the OS accepted a notification.
    final orderEvents = cart.notifications.where((n) => n.isOrderEvent);
    expect(orderEvents.length, greaterThanOrEqualTo(3));
  });

  test('completing an order clears active tracking state', () {
    final cart = CartController.instance;
    cart.add(const CartItem(id: 'i1', name: 'Saka Saka', price: 6, image: ''));
    cart.placeOrder(
      deliveryFee: 1.0,
      serviceFee: 0.5,
      paymentLabel: 'Cash',
    );
    expect(cart.activeOrder, isNotNull);

    cart.markActiveOrderReceived();

    expect(cart.activeOrder, isNull);
    expect(cart.pastOrders, isNotEmpty);
    expect(cart.simStage, 'placed');
  });
}
