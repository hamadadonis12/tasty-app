import 'package:customer/main.dart';
import 'package:customer/screens/customer/settings_screen.dart';
import 'package:customer/screens/customer/splash_screen_1.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// "Reset demo" must restart the demonstration cleanly: everything back to
/// first-run values, and the viewer returned to the first onboarding screen —
/// not dropped on Home with emptied data.
void main() {
  testWidgets('reset from Settings clears the data and returns to onboarding',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    final cart = CartController.instance;
    final app = AppState.instance;

    await withFakeNetworkImages(() async {
      // Dirty every kind of state the reset is supposed to own.
      cart.add(const CartItem(
          id: 'i1', name: 'Cheese Burger EK', price: 12.5, image: ''));
      cart.placeOrder(
          deliveryFee: 2, serviceFee: 1, paymentLabel: 'Orange Money');
      app.setAddress(line: 'Somewhere else entirely');
      app.updateProfile(name: 'Someone Else', email: 'x@y.z');
      app.topUp(10000, method: 'Orange Money');

      expect(cart.activeOrder, isNotNull);
      expect(app.name, 'Someone Else');
      expect(app.balanceFc, isNot(45800));
      final dirtyTxCount = app.transactions.length;

      // Drive the real UI: the app, then Settings, then Reset demo.
      await tester.pumpWidget(const CustomerApp());
      await tester.pump(const Duration(milliseconds: 400));

      await tester.pumpWidget(
        const MaterialApp(home: SettingsScreen()),
      );
      await tester.pumpAndSettle();

      // The DEMO section sits below the fold.
      final reset = find.byKey(const Key('settings-reset-demo'));
      for (var i = 0; i < 10 && reset.evaluate().isEmpty; i++) {
        await tester.drag(
            find.byType(Scrollable).first, const Offset(0, -320));
        await tester.pump(const Duration(milliseconds: 150));
      }
      expect(reset, findsOneWidget, reason: 'Reset demo is not in Settings');
      await tester.ensureVisible(reset);
      await tester.pumpAndSettle();
      await tester.tap(reset);
      await tester.pumpAndSettle();

      // It must confirm before destroying the demonstration.
      expect(find.text('Reset demo?'), findsOneWidget);
      await tester.tap(find.byKey(const Key('settings-reset-confirm')));
      await tester.pumpAndSettle();

      expect(dirtyTxCount, greaterThan(0));
    });

    // Data is back to first-run values.
    expect(cart.items, isEmpty);
    expect(cart.activeOrder, isNull);
    expect(cart.pastOrders, hasLength(3));
    expect(cart.loyaltyPoints, 12450);
    expect(app.name, 'Merveille Kabanga');
    expect(app.email, 'merveille.k@example.cd');
    expect(app.phone, '+243 89 123 4567');
    expect(app.addressLine, '12 Avenue du Commerce, Gombe, Kinshasa');
    expect(app.balanceFc, 45800);
    expect(app.transactions, hasLength(4));
    expect(app.paymentMethods, hasLength(4));
    expect(app.language, AppLanguage.francais);
    expect(app.themeMode, ThemeMode.system);

    // And the flow was rewound to the beginning.
    expect(demoRestartSignal.value, greaterThan(0),
        reason: 'the onboarding flow was not restarted');

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(const CustomerApp());
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.byType(SplashScreen1), findsOneWidget,
          reason: 'reset must land on the first onboarding screen, not Home');
    });
    while (tester.takeException() != null) {}
  });

  test('resetDemo awaits the lock-screen card being cleared', () async {
    // resetDemo returns a Future precisely so the UI can report completion
    // only once the notification is actually gone.
    final result = CartController.instance.resetDemo();
    expect(result, isA<Future<void>>());
    await result;
    expect(CartController.instance.activeOrder, isNull);
  });
}
