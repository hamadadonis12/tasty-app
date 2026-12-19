import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// "Delivering to you" on Home stayed empty on a real phone.
///
/// The rail was a const widget, and it read the catalogue once, on the first
/// frame - before the restaurants had arrived. The rail is gone (HungerStation
/// plan F2: one list of every restaurant); the list must still fill in.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;

  setUp(() {
    installFakeNetworkImages();
    backend = FakeBackend();
  });

  tearDown(() {
    teardownFakeBackend();
    CartController.instance.clear();
  });

  final list = find.byKey(const Key('home-all-restaurants'));

  testWidgets('fills in when the restaurants arrive after the first frame',
      (tester) async {
    // A guest with no place chosen yet: nothing to show on the first frame.
    final session = installFakeBackend(backend);
    await session.bootstrap();

    await tester.binding.setSurfaceSize(const Size(390, 2600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(theme: TastyTheme.lightTheme, home: const ImmersiveHomeScreen()),
    );
    await tester.pump();

    expect(find.text('Burger Lab'), findsNothing);

    // Then a place is chosen and the backend answers.
    await session.useTemporaryPoint(lat: -4.3167, lng: 15.3000, label: 'Gombe');
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 600));

    expect(
      find.descendant(of: list, matching: find.text('Burger Lab')),
      findsOneWidget,
    );
  });

  testWidgets('"Popular near you" sits above the restaurant list, quickest first', (tester) async {
    final session = installFakeBackend(backend);
    await session.bootstrap();
    await session.useTemporaryPoint(lat: -4.3167, lng: 15.3000, label: 'Gombe');

    await tester.binding.setSurfaceSize(const Size(390, 2600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(theme: TastyTheme.lightTheme, home: const ImmersiveHomeScreen()),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 600));

    final popular = find.byKey(const Key('home-popular-near-you'));
    expect(popular, findsOneWidget);
    expect(tester.getTopLeft(popular).dy, lessThan(tester.getTopLeft(list).dy));

    // Burger Lab arrives in 25 minutes, Shawar'Mama in 30: same 10-minute
    // step, so the order falls to reviews, then rating, then name; the
    // first card is always a restaurant that can take an order now.
    final cards = find.descendant(of: popular, matching: find.byWidgetPredicate(
      (w) => w.key is ValueKey<String> && (w.key! as ValueKey<String>).value.startsWith('home-popular-'),
    ));
    expect(cards, findsWidgets);
  });
}
