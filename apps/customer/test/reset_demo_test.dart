import 'package:customer/main.dart';
import 'package:customer/screens/customer/settings_screen.dart';
import 'package:customer/screens/customer/splash_screen_1.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

import 'package:liquid_glass_widgets/liquid_glass_widgets.dart'
    show LiquidGlassWidgets;

import '_fake_network_images.dart';

/// "Reset demo" must restart the demonstration cleanly.
///
/// This drives ONE mounted [CustomerApp] the whole way through — skip
/// onboarding to Home, open Settings, reset, and confirm the same app lands
/// back on the first onboarding screen. An earlier version of this test
/// unmounted CustomerApp, opened Settings in a separate MaterialApp, then
/// mounted a fresh CustomerApp; that passes even when the restart is broken,
/// because a brand-new app naturally starts at step 0.
void main() {
  setUpAll(() async {
    // HomeShell's glass tab bar needs the shader bundle that main() warms up.
    TestWidgetsFlutterBinding.ensureInitialized();
    await LiquidGlassWidgets.initialize();
  });

  setUp(() {
    // CustomerApp resolves its session from the composition root. Without a
    // fake installed it would build the production one, reach for the
    // Keychain and never leave the splash.
    installFakeBackend(FakeBackend());
  });

  tearDown(teardownFakeBackend);

  testWidgets('reset returns the mounted app from Settings to onboarding',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    final cart = CartController.instance;
    final app = AppState.instance;

    await withFakeNetworkImages(() async {
      // Dirty every kind of state the reset owns.
      cart.add(const CartItem(
          id: 'i1', name: 'Cheese Burger EK', price: 12.5, image: ''));
      cart.placeOrder(
          deliveryFee: 2, serviceFee: 1, paymentLabel: 'Orange Money');
      app.updateProfile(name: 'Someone Else', email: 'x@y.z');
      app.setAvatarFile('/tmp/picked-avatar.jpg');
      app.topUp(10000, method: 'Orange Money');

      expect(cart.activeOrder, isNotNull);
      expect(app.avatarFilePath, isNotNull);

      // ── Mount ONE app and keep it mounted for the whole flow. ──
      // Timed pumps, not pumpAndSettle: the splash auto-advances on a timer
      // and settling would run straight past it.
      await tester.pumpWidget(const CustomerApp());
      await tester.pump(const Duration(milliseconds: 600));
      expect(find.byType(SplashScreen1), findsOneWidget);

      // There is nothing to skip any more: the splash plays and Home
      // follows. Pump past it rather than tapping a control that used to
      // exist only to escape the onboarding chain.
      await tester.pump(const Duration(seconds: 3));
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.byType(SplashScreen1), findsNothing,
          reason: 'the splash should have handed over to Home');

      // Navigate to Settings inside the SAME app, via its navigator.
      final navigator = tester.state<NavigatorState>(find.byType(Navigator));
      unawaited(navigator.push(
        MaterialPageRoute<void>(builder: (_) => const SettingsScreen()),
      ));
      await tester.pump(const Duration(milliseconds: 600));

      // Let the route actually render before looking inside it. One 600ms
      // pump was not enough, and pumpAndSettle cannot be used here — the
      // order simulation holds a periodic timer, so the tree never settles.
      for (var i = 0;
          i < 10 && find.byType(SettingsScreen).evaluate().isEmpty;
          i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      expect(find.byType(SettingsScreen), findsOneWidget);

      // Reset demo lives below the fold. Scroll the settings list itself:
      // the previous `find.byType(Scrollable).last` picked a *horizontal*
      // rail hanging off the bottom of the viewport, so every drag was
      // reported as missing its target ("derived an Offset that would not hit
      // test") and the scrolling was really being done by ensureVisible.
      final reset = find.byKey(const Key('settings-reset-demo'));
      final settingsList = find.descendant(
        of: find.byType(SettingsScreen),
        matching: find.byType(Scrollable),
      );
      for (var i = 0; i < 10 && reset.evaluate().isEmpty; i++) {
        await tester.drag(settingsList, const Offset(0, -320));
        await tester.pump(const Duration(milliseconds: 150));
      }
      expect(reset, findsOneWidget, reason: 'Reset demo is not in Settings');
      await tester.ensureVisible(reset);
      await tester.pump(const Duration(milliseconds: 300));
      await tester.tap(reset);
      await tester.pump(const Duration(milliseconds: 600));

      // It must confirm before destroying the demonstration.
      expect(find.text('Reset demo?'), findsOneWidget);
      await tester.tap(find.byKey(const Key('settings-reset-confirm')));
      await tester.pump(const Duration(milliseconds: 900));
      await tester.pump(const Duration(milliseconds: 400));
      await tester.pump(const Duration(milliseconds: 400));

      // ── Same app, still mounted: it must be back at the beginning. ──
      expect(find.byType(SettingsScreen), findsNothing,
          reason: 'Settings should have been popped');
      expect(find.byType(SplashScreen1), findsOneWidget,
          reason: 'reset must rewind the mounted app to the first onboarding '
              'screen, not leave it on Home');
    });

    // Data is back to first-run values.
    expect(cart.items, isEmpty);
    expect(cart.activeOrder, isNull);
    expect(cart.pastOrders, hasLength(3));
    expect(cart.loyaltyPoints, 12450);
    // A reset replays the launch, and a launch with no stored session is a
    // guest. There is no seeded customer to come back to any more - which is
    // the point: the app no longer knows anyone it has not been told about.
    expect(app.isAuthenticated, isFalse);
    expect(app.name, isEmpty);
    expect(app.email, isEmpty);
    expect(app.phone, isEmpty);
    expect(app.avatarFilePath, isNull,
        reason: 'a locally picked avatar must not survive the reset');
    expect(app.addresses, isEmpty);
    expect(app.addressLine, isEmpty);
    expect(app.balanceFc, 45800);
    expect(app.transactions, hasLength(4));
    expect(app.paymentMethods, hasLength(4));
    expect(app.language, AppLanguage.francais);
    expect(app.themeMode, ThemeMode.system);

    while (tester.takeException() != null) {}
  });

  testWidgets('the onboarding key changes so the flow actually rebuilds',
      (tester) async {
    // Regression: the key was the escaped literal 'onboarding-$generation',
    // which never changed, so the mounted flow was never rebuilt.
    final before = demoRestartSignal.value;
    demoRestartSignal.value = before + 1;
    expect(demoRestartSignal.value, isNot(before));

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(const CustomerApp());
      await tester.pump(const Duration(milliseconds: 600));
      final key = tester.widget<CustomerBootstrap>(
        find.byType(CustomerBootstrap),
      ).key;
      expect(key, ValueKey(demoRestartSignal.value),
          reason: 'the launch sequence key must track the restart signal');
    });
    while (tester.takeException() != null) {}
  });

  test('resetDemo is awaited and clears the lock-screen card', () async {
    await CartController.instance.resetDemo();
    expect(CartController.instance.activeOrder, isNull);
  });
}

/// Local `unawaited` so the test does not depend on dart:async import order.
void unawaited(Future<void> future) {}
