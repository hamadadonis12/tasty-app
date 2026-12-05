import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// "Delivering to you" on Home stayed empty on a real phone.
///
/// The rail is a const widget, and it read the catalogue once, on the first
/// frame - before the restaurants had arrived. The list further down filled
/// in; the rail never did, because nothing rebuilt it.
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

  final rail = find.byKey(const Key('home-delivering-rail'));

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

    expect(rail, findsOneWidget);
    expect(
      find.descendant(of: rail, matching: find.text('Burger Lab')),
      findsNothing,
    );

    // Then a place is chosen and the backend answers.
    await session.useTemporaryPoint(lat: -4.3167, lng: 15.3000, label: 'Gombe');
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 600));

    expect(
      find.descendant(of: rail, matching: find.text('Burger Lab')),
      findsOneWidget,
    );
  });
}
