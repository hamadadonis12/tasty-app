import 'package:customer/screens/customer/delivery_address_setup_screen.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// The address the customer typed used to be discarded — the field had no
/// controller — and checkout, the receipt and order history each showed a
/// different hard-coded address. AppState is now the single source.
void main() {
  testWidgets('confirming the address saves what the customer typed',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    AppState.instance.setAddress(line: '12 Avenue du Commerce, Gombe, Kinshasa');

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(const MaterialApp(
        home: DeliveryAddressSetupScreen(),
      ));
      await tester.pump(const Duration(milliseconds: 300));

      // The sheet now has two fields: the address line, then its label.
      await tester.enterText(
        find.byType(TextField).first,
        '77 Avenue Kasa-Vubu',
      );
      await tester.tap(find.text('Update & deliver here'));
      await tester.pump();
    });

    expect(AppState.instance.addressLine, '77 Avenue Kasa-Vubu');
  });

  test('a placed order carries the confirmed address into history', () {
    final cart = CartController.instance;
    cart.markActiveOrderReceived();
    AppState.instance.setAddress(line: '5 Boulevard du 30 Juin');

    cart.add(const CartItem(id: 'i1', name: 'Liboke', price: 9, image: ''));
    cart.placeOrder(
      deliveryFee: 1,
      serviceFee: 1,
      paymentLabel: 'Cash',
    );
    cart.markActiveOrderReceived();

    expect(cart.pastOrders.first.deliveryAddress, '5 Boulevard du 30 Juin');
  });
}
