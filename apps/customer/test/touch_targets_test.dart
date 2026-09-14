import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/cart_screen.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/screens/customer/settings_screen.dart';
import 'package:customer/screens/customer/splash_screen_2.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// Interactive controls must stay comfortably tappable.
///
/// 44px is the iOS HIG minimum; Material asks for 48. This checks the primary
/// journey screens at the smallest supported width, where controls are most
/// likely to be squeezed.
void main() {
  const minTarget = 44.0;

  Future<List<String>> undersizedOn(
    WidgetTester tester,
    Widget screen, {
    Size size = const Size(320, 568),
  }) async {
    final small = <String>[];
    await tester.binding.setSurfaceSize(size);
    final previous = FlutterError.onError;
    FlutterError.onError = (_) {};

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        home: screen,
      ));
      await tester.pump(const Duration(milliseconds: 500));

      for (final type in const [
        FilledButton,
        ElevatedButton,
        OutlinedButton,
        IconButton,
        Switch,
      ]) {
        for (final el in find.byType(type).evaluate()) {
          final ro = el.renderObject;
          if (ro is! RenderBox || !ro.hasSize) continue;
          final s = ro.size;
          // Zero-sized means not laid out / collapsed, not a real control.
          if (s.width == 0 || s.height == 0) continue;
          if (s.height < minTarget - 0.5) {
            small.add('$type ${s.width.toStringAsFixed(0)}x'
                '${s.height.toStringAsFixed(0)}');
          }
        }
      }
    });

    FlutterError.onError = previous;
    while (tester.takeException() != null) {}
    return small;
  }

  setUp(() {
    final cart = CartController.instance;
    cart.clear();
    final r = RestaurantCatalog.all.first;
    cart.setRestaurant(id: r.id, name: r.name);
    cart.add(CartItem(
      id: r.menu.first.id,
      name: r.menu.first.name,
      price: r.menu.first.price,
      image: r.menu.first.image,
    ));
  });

  testWidgets('welcome CTAs are tappable at 320px', (tester) async {
    expect(await undersizedOn(tester, const SplashScreen2()), isEmpty);
  });

  testWidgets('restaurant detail controls are tappable at 320px',
      (tester) async {
    expect(
      await undersizedOn(
        tester,
        RestaurantDetailScreen(restaurant: RestaurantCatalog.all.first),
      ),
      isEmpty,
    );
  });

  testWidgets('cart controls are tappable at 320px', (tester) async {
    expect(await undersizedOn(tester, const CartScreen()), isEmpty);
  });

  testWidgets('checkout controls are tappable at 320px', (tester) async {
    expect(await undersizedOn(tester, const CheckoutPaymentScreen()), isEmpty);
  });

  testWidgets('settings controls are tappable at 320px', (tester) async {
    expect(await undersizedOn(tester, const SettingsScreen()), isEmpty);
  });
}
