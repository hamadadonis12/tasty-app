import 'package:customer/screens/customer/delivery_address_setup_screen.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// The customer keeps several delivery addresses and orders to one of them.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() async {
    installFakeNetworkImages();
    await CartController.instance.resetDemo();
    AppState.instance.resetDemo();
  });

  group('state', () {
    test('starts with Home and Work, delivering to Home', () {
      final s = AppState.instance;
      expect(s.addresses.length, 2);
      expect(s.addresses.map((a) => a.label), containsAll(['Home', 'Work']));
      expect(s.addressLabel, 'Home');
      expect(s.selectedAddress.id, 'addr-home');
    });

    test('adding an address keeps the others and delivers to the new one', () {
      final s = AppState.instance;
      final id = s.addAddress(label: 'Gym', line: '3 Avenue Kasa-Vubu');

      expect(s.addresses.length, 3);
      expect(s.selectedAddressId, id);
      expect(s.addressLabel, 'Gym');
      expect(s.addressLine, '3 Avenue Kasa-Vubu');
      // The originals survive.
      expect(s.addresses.map((a) => a.label), containsAll(['Home', 'Work']));
    });

    test('switching delivers to the chosen address', () {
      final s = AppState.instance;
      s.selectAddress('addr-work');
      expect(s.addressLabel, 'Work');
      expect(s.addressLine, contains('30 Juin'));

      s.selectAddress('addr-home');
      expect(s.addressLabel, 'Home');
    });

    test('an unknown id is ignored rather than blanking the header', () {
      final s = AppState.instance;
      s.selectAddress('addr-nope');
      expect(s.addressLabel, 'Home');
    });

    test('editing one address leaves the rest alone', () {
      final s = AppState.instance;
      s.updateAddress('addr-work', label: 'Office', line: '99 Rue du Port');

      expect(s.addresses.firstWhere((a) => a.id == 'addr-work').label, 'Office');
      expect(
        s.addresses.firstWhere((a) => a.id == 'addr-home').line,
        contains('Avenue du Commerce'),
      );
    });

    test('deleting the selected address falls back to another', () {
      final s = AppState.instance;
      s.selectAddress('addr-work');
      expect(s.deleteAddress('addr-work'), isTrue);

      expect(s.addresses.length, 1);
      expect(s.selectedAddressId, 'addr-home');
      expect(s.addressLabel, 'Home');
    });

    test('the last address cannot be deleted', () {
      final s = AppState.instance;
      s.deleteAddress('addr-work');
      expect(s.addresses.length, 1);

      expect(
        s.deleteAddress('addr-home'),
        isFalse,
        reason: 'an order has to be delivered somewhere',
      );
      expect(s.addresses.length, 1);
    });

    test('Reset demo restores the seeded pair', () {
      final s = AppState.instance;
      s.addAddress(label: 'Gym', line: '3 Avenue Kasa-Vubu');
      s.updateAddress('addr-home', line: 'Somewhere else');
      expect(s.addresses.length, 3);

      s.resetDemo();
      expect(s.addresses.length, 2);
      expect(s.selectedAddressId, 'addr-home');
      expect(s.addressLine, contains('Avenue du Commerce'));
    });

    test('the order that gets placed carries the selected address', () {
      final s = AppState.instance;
      s.selectAddress('addr-work');

      final cart = CartController.instance;
      cart.add(const CartItem(id: 'i1', name: 'Liboke', price: 9, image: ''));
      cart.placeOrder(deliveryFee: 1, serviceFee: 1, paymentLabel: 'Cash');
      cart.markActiveOrderReceived();

      expect(cart.pastOrders.first.deliveryAddress, contains('30 Juin'));
    });
  });

  group('address screen', () {
    Future<void> pumpScreen(WidgetTester tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.lightTheme,
          home: const DeliveryAddressSetupScreen(),
        ),
      );
      await tester.pump(const Duration(milliseconds: 300));
    }

    testWidgets('lists every saved address', (tester) async {
      await pumpScreen(tester);
      expect(find.text('Saved addresses (2)'), findsOneWidget);
      expect(find.text('Home'), findsWidgets);
      expect(find.text('Work'), findsWidgets);
    });

    testWidgets('tapping a saved address delivers there', (tester) async {
      await pumpScreen(tester);

      final workRow = find.bySemanticsLabel(RegExp('^Work,'));
      await tester.ensureVisible(workRow.first);
      await tester.pump();
      await tester.tap(workRow.first, warnIfMissed: false);
      await tester.pump();

      expect(AppState.instance.addressLabel, 'Work');
    });

    testWidgets('Add another saves a second address instead of '
        'overwriting', (tester) async {
      await pumpScreen(tester);
      final before = AppState.instance.addresses.length;

      await tester.tap(find.text('Add another'));
      await tester.pump();

      await tester.enterText(find.byType(TextField).first, '3 Rue Bandundu');
      await tester.enterText(find.byType(TextField).at(1), 'Gym');
      await tester.pump();
      await tester.tap(find.text('Save & deliver here'));
      await tester.pump();

      final s = AppState.instance;
      expect(s.addresses.length, before + 1);
      expect(s.addressLabel, 'Gym');
      expect(s.addressLine, '3 Rue Bandundu');
      // Nothing was overwritten.
      expect(
        s.addresses.firstWhere((a) => a.id == 'addr-home').line,
        contains('Avenue du Commerce'),
      );
    });

    testWidgets('an empty address line is refused', (tester) async {
      await pumpScreen(tester);
      await tester.tap(find.text('Add another'));
      await tester.pump();
      final before = AppState.instance.addresses.length;

      await tester.tap(find.text('Save & deliver here'));
      await tester.pump();

      expect(AppState.instance.addresses.length, before);
      expect(find.textContaining('Enter a street'), findsOneWidget);
    });
  });
}
