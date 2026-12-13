import 'package:customer/features/catalogue/city_clock.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:customer/screens/customer/find_my_craving_screen.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/widgets/shell_insets.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Staging QA Q4 (the order card over the last Profile rows), P11 (greeting,
/// branch names, the tab bar over labels) and Q5 (mood chips).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('the city\'s clock (P11, P10)', () {
    setUp(() => CityClock.followPhone = false);
    tearDown(() {
      CityClock.clock = DateTime.now;
      CityClock.followPhone = true;
    });

    test('reads Kinshasa time whatever the phone keeps', () {
      // 08:25 UTC is 09:25 in Kinshasa (UTC+1, no summer time).
      final at = DateTime.utc(2026, 12, 11, 8, 25);
      expect(CityClock.hhmm(at), '09:25');
      expect(CityClock.hhmm(at, timezone: 'Africa/Lubumbashi'), '10:25');
      expect(CityClock.wall(at).hour, 9);
      // A zone not in the table keeps the phone's clock rather than guessing.
      expect(CityClock.hhmm(at, timezone: 'Mars/Olympus'), CityClock.hhmm(at.toLocal(), timezone: 'Mars/Olympus'));
    });

    test('a time on another clock than the phone\'s says whose it is', () {
      final at = DateTime.utc(2026, 12, 11, 8, 25);
      final phoneOffset = at.toLocal().timeZoneOffset.inMinutes;
      // Pick a city whose clock differs from the test machine's.
      final zone = phoneOffset == 60 ? 'Africa/Nairobi' : 'Africa/Kinshasa';
      expect(CityClock.labelled(at, timezone: zone), endsWith('${zone.split('/').last} time'));
      final same = CityClock.offsets.entries.where((e) => e.value == phoneOffset).map((e) => e.key).firstOrNull;
      if (same != null) expect(CityClock.labelled(at, timezone: same), CityClock.hhmm(at, timezone: same));
    });

    test('the greeting and the line under it agree on the time of day', () {
      final morning = DateTime(2026, 12, 11, 9);
      expect(homeGreeting(morning, ''), 'Good morning');
      expect(homeTagline(morning), isNot(contains('tonight')));
      expect(homeTagline(DateTime(2026, 12, 11, 15)), contains('this afternoon'));
      expect(homeTagline(DateTime(2026, 12, 11, 20)), contains('tonight'));
      expect(homeTagline(DateTime(2026, 12, 11, 2)), contains('tonight'));
    });
  });

  group('branch names (P11)', () {
    tearDown(() => CartController.instance.clear());

    test('two branches of one restaurant can be told apart', () {
      expect(Restaurant.labelWithBranch('Burger Lab', 'Gombe'), 'Burger Lab · Gombe');
      expect(Restaurant.labelWithBranch('Burger Lab', ''), 'Burger Lab');
      expect(Restaurant.labelWithBranch('Burger Lab', null), 'Burger Lab');
      expect(Restaurant.labelWithBranch('Gombe', 'gombe'), 'Gombe');
    });

    test('the bag names the branch, and keeps it when it is saved and put back', () {
      final cart = CartController.instance;
      cart.setRestaurant(id: 'r1', name: 'Burger Lab', branchId: 'b1', branchName: 'Gombe');
      cart.add(const CartItem(id: 'i1', menuItemId: 'i1', name: 'Cheese Burger', price: 12000, image: ''));
      expect(cart.restaurantLabel, 'Burger Lab · Gombe');

      final saved = cart.basketToJson();
      cart.clear();
      expect(cart.restaurantLabel, isNull);
      cart.restoreBasket(saved);
      expect(cart.restaurantLabel, 'Burger Lab · Gombe');
    });
  });

  group('room for what floats over a tab (Q4, P11)', () {
    late FakeBackend backend;

    setUp(() {
      installFakeNetworkImages();
      backend = FakeBackend();
    });

    tearDown(() {
      ShellBottomInset.measured.value = 0;
      teardownFakeBackend();
    });

    testWidgets('is the larger of what the shell reports and what it drew', (tester) async {
      installFakeBackend(backend);
      late double inset;
      Future<void> pumpWith(double reported) => tester.pumpWidget(MediaQuery(
            data: MediaQueryData(padding: EdgeInsets.only(bottom: reported)),
            child: Builder(builder: (context) {
              inset = ShellBottomInset.of(context);
              return const SizedBox();
            }),
          ));

      ShellBottomInset.measured.value = 180;
      await pumpWith(90);
      expect(inset, 180, reason: 'the order card drawn above the bar was not in the reported padding');

      await pumpWith(220);
      expect(inset, 220);
    });

    testWidgets('the shell\'s bottom area is measured as drawn', (tester) async {
      await tester.pumpWidget(const Directionality(
        textDirection: TextDirection.ltr,
        child: Align(
          alignment: Alignment.bottomCenter,
          child: MeasureHeight(onChange: _record, child: SizedBox(height: 164, width: 300)),
        ),
      ));
      await tester.pump();
      expect(ShellBottomInset.measured.value, 164);
    });

    testWidgets('the Profile list ends clear of the order card', (tester) async {
      installFakeBackend(backend);
      ShellBottomInset.measured.value = 240;
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const AccountProfileScreen()));
      await tester.pump();

      final list = tester.widget<ListView>(find.byKey(const Key('account-list')));
      expect((list.padding! as EdgeInsets).bottom, greaterThanOrEqualTo(240));
    });
  });

  group('Find My Craving (Q5)', () {
    late FakeBackend backend;

    setUp(() {
      installFakeNetworkImages();
      backend = FakeBackend();
    });

    tearDown(teardownFakeBackend);

    Future<void> pump(WidgetTester tester) async {
      tester.view
        ..physicalSize = const Size(390, 1600)
        ..devicePixelRatio = 1.0;
      addTearDown(tester.view.reset);
      await guestBrowsingSession(backend);
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const FindMyCravingScreen()));
      await tester.pump();
    }

    testWidgets('a picked mood keeps its place, so the next tap hits the mood under the finger', (tester) async {
      await pump(tester);
      Rect where(String code) => tester.getRect(find.byKey(Key('craving-mood-$code')));
      final before = {for (final c in ['spicy', 'healthy', 'comfort', 'cheap-eats', 'asian', 'late-night']) c: where(c)};

      await tester.tap(find.byKey(const Key('craving-mood-spicy')));
      await tester.pump();

      for (final entry in before.entries) {
        expect(where(entry.key), entry.value, reason: '${entry.key} moved');
      }
    });

    testWidgets('a mood nothing matches is said, not ignored', (tester) async {
      await pump(tester);
      await tester.tap(find.byKey(const Key('craving-mood-asian')));
      await tester.pump();
      await tester.tap(find.byKey(const Key('craving-find')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 100));

      expect(find.byKey(const Key('craving-unmatched')), findsOneWidget);
      expect(find.text('No restaurant near you matches "Asian" right now.'), findsOneWidget);
    });
  });
}

void _record(double h) => ShellBottomInset.measured.value = h;
