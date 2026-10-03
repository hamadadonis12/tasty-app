import 'package:customer/gallery/showcase/simulated_order_history_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// The Completed / Cancelled / Drafts pills used to be a TabBar with no
/// TabBarView — every tab rendered the same completed orders. These lock in
/// that each tab now shows its own content, and that an empty tab explains
/// itself instead of looking broken.
void main() {
  // Colours only; the real theme pulls Google Fonts over the network, which
  // is not available in the test sandbox.
  final theme = ThemeData(
    useMaterial3: true,
    colorScheme: const ColorScheme.light(
      primary: TastyColors.primary,
      onPrimary: TastyColors.onPrimary,
      primaryContainer: TastyColors.primaryContainer,
      onPrimaryContainer: TastyColors.onPrimaryContainer,
      surface: TastyColors.surface,
      onSurface: TastyColors.onSurface,
    ),
  );

  Future<void> pumpScreen(WidgetTester tester) async {
    await tester.pumpWidget(
      MaterialApp(theme: theme, home: const OrderHistoryScreen()),
    );
    await tester.pumpAndSettle();
  }

  /// Runs a test body with network images stubbed out.
  void tabTest(String name, Future<void> Function(WidgetTester) body) {
    testWidgets(name, (tester) => withFakeNetworkImages(() => body(tester)));
  }

  tabTest('Completed shows past orders, not an empty state', (tester) async {
    await pumpScreen(tester);

    expect(CartController.instance.pastOrders, isNotEmpty);
    expect(find.text('No completed orders yet'), findsNothing);
    expect(find.byType(OrderHistoryScreen), findsOneWidget);
  });

  tabTest('Cancelled switches content and explains it is empty', (tester) async {
    await pumpScreen(tester);

    await tester.tap(find.text('Cancelled'));
    await tester.pumpAndSettle();

    expect(find.text('No cancelled orders'), findsOneWidget);
    expect(
      find.text('Orders you or the restaurant cancel will show up here.'),
      findsOneWidget,
    );
  });

  tabTest('Drafts switches content and explains it is empty', (tester) async {
    await pumpScreen(tester);

    await tester.tap(find.text('Drafts'));
    await tester.pumpAndSettle();

    expect(find.text('No drafts'), findsOneWidget);
  });

  tabTest('switching back to Completed restores the orders', (tester) async {
    await pumpScreen(tester);

    await tester.tap(find.text('Cancelled'));
    await tester.pumpAndSettle();
    expect(find.text('No cancelled orders'), findsOneWidget);

    await tester.tap(find.text('Completed'));
    await tester.pumpAndSettle();
    expect(find.text('No cancelled orders'), findsNothing);
  });
}
