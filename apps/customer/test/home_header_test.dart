import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/tasty_location_header.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// The Home header: location on the left, cart then wallet pinned right, at
/// every supported width and text scale.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    installFakeNetworkImages();
  });

  tearDown(() async {
    await CartController.instance.resetDemo();
  });

  Future<void> pumpHeader(
    WidgetTester tester, {
    double width = 390,
    double scale = 1.0,
  }) async {
    await tester.binding.setSurfaceSize(Size(width, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(
        theme: TastyTheme.lightTheme,
        // copyWith, not a fresh MediaQueryData: replacing it outright would
        // drop the surface size and paddings the header reads.
        home: Builder(
          builder: (context) => MediaQuery(
            data: MediaQuery.of(
              context,
            ).copyWith(textScaler: TextScaler.linear(scale)),
            child: const Scaffold(body: TastyLocationHeader()),
          ),
        ),
      ),
    );
    await tester.pump();
  }

  testWidgets('the cart uses a trolley icon, not a basket', (tester) async {
    await pumpHeader(tester);
    expect(find.byIcon(Icons.shopping_cart_outlined), findsOneWidget);
    expect(find.byIcon(Icons.shopping_basket_outlined), findsNothing);
  });

  testWidgets('cart and wallet sit right of the address, cart first', (
    tester,
  ) async {
    await pumpHeader(tester);

    final address = tester.getRect(find.text('Home'));
    final cart = tester.getRect(find.byIcon(Icons.shopping_cart_outlined));
    final wallet = tester.getRect(
      find.byIcon(Icons.account_balance_wallet_outlined),
    );

    // Both actions are to the right of the location block...
    expect(cart.left, greaterThan(address.right));
    // ...cart comes before wallet...
    expect(cart.right, lessThanOrEqualTo(wallet.left));
    // ...and the group is pinned to the far right edge.
    expect(wallet.right, greaterThan(390 * 0.75));
  });

  testWidgets('the action group is vertically centred on the location block', (
    tester,
  ) async {
    await pumpHeader(tester);

    final address = tester.getRect(find.byIcon(Icons.location_on));
    final cart = tester.getRect(find.byIcon(Icons.shopping_cart_outlined));
    final wallet = tester.getRect(
      find.byIcon(Icons.account_balance_wallet_outlined),
    );
    // Same optical band, within a few pixels.
    expect((cart.center.dy - address.center.dy).abs(), lessThan(16));
    expect((wallet.center.dy - cart.center.dy).abs(), lessThan(16));
  });

  testWidgets('every header action meets the 44px minimum touch target', (
    tester,
  ) async {
    for (final scale in [1.0, 1.3, 2.0]) {
      for (final width in [320.0, 390.0]) {
        await pumpHeader(tester, width: width, scale: scale);

        for (final label in ['Cart', 'Wallet']) {
          final target = find.byWidgetPredicate(
            (w) =>
                w is Semantics &&
                (w.properties.label?.startsWith(label) ?? false),
          );
          expect(
            target,
            findsOneWidget,
            reason: 'no semantic $label action at ${width}px @$scale',
          );
          final size = tester.getSize(target);
          expect(
            size.width,
            greaterThanOrEqualTo(44.0),
            reason: '$label is ${size.width}px wide at ${width}px @$scale',
          );
          expect(
            size.height,
            greaterThanOrEqualTo(44.0),
            reason: '$label is ${size.height}px tall at ${width}px @$scale',
          );
        }
      }
    }
  });

  testWidgets('the cart badge shows the item count without covering the '
      'trolley', (tester) async {
    CartController.instance.seedIfEmpty();
    await pumpHeader(tester);

    final count = CartController.instance.itemCount;
    expect(find.text('$count'), findsOneWidget);

    // The badge sits off the icon's corner: it may touch it, but must not
    // sit over the middle of the trolley.
    final icon = tester.getRect(find.byIcon(Icons.shopping_cart_outlined));
    final badge = tester.getRect(find.text('$count'));
    expect(badge.contains(icon.center), isFalse);
    expect(badge.top, lessThan(icon.center.dy));
    expect(badge.right, greaterThan(icon.center.dx));
  });

  testWidgets('the address ellipsizes rather than pushing the actions out', (
    tester,
  ) async {
    for (final scale in [1.0, 1.3, 2.0]) {
      for (final width in [320.0, 390.0]) {
        await pumpHeader(tester, width: width, scale: scale);

        // No overflow at any supported combination.
        expect(
          tester.takeException(),
          isNull,
          reason: 'header overflowed at ${width}px @$scale',
        );

        final line = tester.widget<Text>(
          find.text('12 Avenue du Commerce, Gombe, Kinshasa'),
        );
        expect(line.overflow, TextOverflow.ellipsis);
        expect(line.maxLines, 1);

        // Actions stay inside the bar.
        final wallet = tester.getRect(
          find.byIcon(Icons.account_balance_wallet_outlined),
        );
        expect(
          wallet.right,
          lessThanOrEqualTo(width),
          reason: 'wallet spilled past the right edge at ${width}px @$scale',
        );
      }
    }
  });
}
