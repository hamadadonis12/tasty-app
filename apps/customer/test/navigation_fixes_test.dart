import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:customer/screens/customer/home_shell.dart';
import 'package:customer/features/orders/order_history_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

import '_fake_network_images.dart';

/// Two defects found while driving the app by hand on the simulator.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(installFakeNetworkImages);

  group('menu category chips', () {
    /// Whether [f] is actually within the 844px-tall viewport. The menu is
    /// built in full, so existence in the tree proves nothing — only its
    /// position on screen does.
    bool onScreen(WidgetTester tester, Finder f) {
      if (f.evaluate().isEmpty) return false;
      final r = tester.getRect(f.first);
      return r.bottom > 0 && r.top < 844;
    }

    Future<void> pumpBurgerLab(WidgetTester tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.lightTheme,
          home: RestaurantDetailScreen(
            restaurant: RestaurantCatalog.byId('burger-lab'),
          ),
        ),
      );
      await tester.pump(const Duration(milliseconds: 400));
    }

    /// The category chip, not the section header of the same name: the chips
    /// live in the horizontal bar, which is the first ListView on screen.
    Finder chipNamed(String s) => find
        .descendant(of: find.byType(ListView).first, matching: find.text(s))
        .first;

    testWidgets('tapping a category below the fold scrolls to it', (
      tester,
    ) async {
      await pumpBurgerLab(tester);

      // Burger Lab runs Burgers -> Wings -> Salads.
      final salad = find.text('Buffalo Chicken Salad');
      expect(
        onScreen(tester, salad),
        isFalse,
        reason: 'the Salads section should start off screen',
      );

      await tester.tap(chipNamed('Salads'));
      await tester.pumpAndSettle();

      expect(
        onScreen(tester, salad),
        isTrue,
        reason: 'tapping Salads must bring the Salads section into view',
      );
    });

    // Every category, each from a freshly opened menu: the sections below the
    // fold are the ones that used to be unreachable.
    for (final (category, firstItem) in const [
      ('Burgers', 'Cheese Burger EK'),
      ('Wings', 'Bone-in Wings'),
      ('Salads', 'Buffalo Chicken Salad'),
    ]) {
      testWidgets('tapping "$category" shows its first item', (tester) async {
        await pumpBurgerLab(tester);
        await tester.tap(chipNamed(category));
        await tester.pumpAndSettle();
        expect(
          onScreen(tester, find.text(firstItem)),
          isTrue,
          reason: '$category did not scroll into view',
        );
      });
    }
  });

  group('order history back button', () {
    setUp(() async {
      // The history screen reads the customer's orders from the backend.
      await signedInSession(FakeBackend());
    });

    tearDown(teardownFakeBackend);

    testWidgets('pushed from Account, it offers a way back', (tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.lightTheme,
          home: const AccountProfileScreen(),
        ),
      );
      await tester.pump(const Duration(milliseconds: 300));

      final entry = find.text('Order history');
      final list = find.byType(Scrollable).first;
      for (var i = 0; i < 30 && entry.evaluate().isEmpty; i++) {
        await tester.drag(list, const Offset(0, -220));
        await tester.pump();
      }
      await tester.ensureVisible(entry.first);
      await tester.pump();
      await tester.tap(entry.first);
      await tester.pumpAndSettle();

      expect(find.byType(CustomerOrderHistoryScreen), findsOneWidget);
      final back = find.byType(BackButton);
      expect(
        back,
        findsOneWidget,
        reason: 'a pushed Order History must have a back button',
      );

      await tester.tap(back);
      await tester.pumpAndSettle();
      expect(find.byType(CustomerOrderHistoryScreen), findsNothing);
      expect(find.byType(AccountProfileScreen), findsOneWidget);
    });

    testWidgets('as the Orders tab it shows no back button', (tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.lightTheme,
          // index 2 is the Orders tab.
          home: const HomeShell(initialIndex: 2),
        ),
      );
      await tester.pump(const Duration(milliseconds: 400));

      expect(find.byType(CustomerOrderHistoryScreen), findsOneWidget);
      expect(
        find.byType(BackButton),
        findsNothing,
        reason: 'the root tab has nothing to go back to',
      );
    });
  });
}
