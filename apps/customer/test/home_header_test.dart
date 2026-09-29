import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/tasty_location_header.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart' show RenderParagraph;
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// The Home header: location on the left, cart then wallet pinned right, at
/// every supported width and text scale.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() async {
    installFakeNetworkImages();
    // The header shows the customer's delivery address, which now belongs to
    // their account. A guest sees "Choose delivery location" instead, which is
    // covered by the guest-first journey tests.
    await signedInSession(
      FakeBackend(),
      addressLine: '12 Avenue du Commerce, Gombe, Kinshasa',
    );
  });

  tearDown(() async {
    teardownFakeBackend();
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

    // Measure the location block's own box — the tappable area holding the
    // place name and address — not the centre of one icon inside it.
    final blockCentre = tester
        .getRect(
          find
              .ancestor(
                of: find.byIcon(Icons.location_on),
                matching: find.byType(InkWell),
              )
              .first,
        )
        .center
        .dy;

    final cart = tester.getRect(find.byIcon(Icons.shopping_cart_outlined));
    final wallet = tester.getRect(
      find.byIcon(Icons.account_balance_wallet_outlined),
    );
    expect((cart.center.dy - blockCentre).abs(), lessThan(12));
    expect((wallet.center.dy - cart.center.dy).abs(), lessThan(12));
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

  testWidgets('at 320px and 2.0x the place name is not abbreviated and no '
      'truncated balance is shown', (tester) async {
    await pumpHeader(tester, width: 320, scale: 2.0);
    expect(tester.takeException(), isNull);

    // "Home" in full — not "Ho…".
    final label = tester.widget<Text>(find.text('Home'));
    expect(label.data, 'Home');
    final painted = tester.renderObject<RenderParagraph>(find.text('Home'));
    expect(
      painted.didExceedMaxLines,
      isFalse,
      reason: 'the place name must not be clipped at 320px / 2.0x',
    );

    // The balance is not squeezed into a couple of characters: it is shown
    // on the Wallet screen instead.
    expect(find.textContaining('45.8k'), findsNothing);
    expect(find.textContaining('…'), findsNothing);
    expect(find.text('Cart'), findsNothing, reason: 'icon-only in compact');

    // Both actions are still present, labelled and reachable.
    for (final label in ['Cart', 'Wallet']) {
      final action = find.byWidgetPredicate(
        (w) =>
            w is Semantics && (w.properties.label?.startsWith(label) ?? false),
      );
      expect(action, findsOneWidget, reason: 'no $label action in compact');
      final size = tester.getSize(action);
      expect(size.width, greaterThanOrEqualTo(44.0));
      expect(size.height, greaterThanOrEqualTo(44.0));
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
