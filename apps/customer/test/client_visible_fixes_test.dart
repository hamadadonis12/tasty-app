import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/support/support_screens.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/screens/customer/immersive_home_screen.dart';
import 'package:customer/screens/customer/help_support_screen.dart';
import 'package:customer/screens/customer/notifications_screen.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// Four things a customer saw on a real device that were not true: dollar
/// prices at checkout, somebody else's name and points on Home, a vague
/// refusal at checkout, and a tracking banner stuck on "with the restaurant".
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

  void addBurger() {
    CartController.instance.clear();
    CartController.instance.setRestaurant(
      id: 'r-burger',
      name: 'Burger Lab',
      branchId: 'branch-burger',
      assetKey: 'burger-lab',
    );
    CartController.instance.add(
      CartItem(
        id: FakeBackend.burger.id,
        menuItemId: FakeBackend.burger.id,
        name: FakeBackend.burger.name,
        price: FakeBackend.burger.priceCentimes / 100,
        image: '',
      ),
    );
  }

  Future<void> pump(WidgetTester tester, Widget child) async {
    await tester.binding.setSurfaceSize(const Size(390, 2600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(theme: TastyTheme.lightTheme, home: child),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 600));
  }

  /// Every string painted by a Text or RichText on screen.
  List<String> visibleText(WidgetTester tester) => [
        for (final w in tester.widgetList<Text>(find.byType(Text)))
          w.data ?? w.textSpan?.toPlainText() ?? '',
        for (final w in tester.widgetList<RichText>(find.byType(RichText)))
          w.text.toPlainText(),
      ];

  group('checkout money', () {
    testWidgets('is the server quote, in Congolese francs, with no tip',
        (tester) async {
      await signedInSession(backend);
      addBurger();

      await pump(tester, const CheckoutPaymentScreen());

      // The fake prices one burger at 850 000 centimes plus a 150 000 fee.
      expect(find.text('8 500 FC'), findsWidgets);
      // The fee in the order summary and in the lines above Confirm.
      expect(find.text('1 500 FC'), findsNWidgets(2));
      expect(
        tester.widget<Text>(find.byKey(const Key('checkout-total'))).data,
        '10 000 FC',
      );
      expect(find.textContaining('10 000 FC'), findsNWidgets(3),
          reason: 'the total, the lines above Confirm and the Confirm button');

      // No dollars anywhere, and no tip the server would never charge.
      for (final s in visibleText(tester)) {
        expect(s.contains(r'$'), isFalse, reason: 'dollar sign in "$s"');
      }
      expect(find.text('Tip Your Driver'), findsNothing);
      expect(find.text('Service Fee'), findsNothing);
    });
  });

  group('checkout refusal', () {
    test('the controller carries every reason the server gave', () async {
      final session = await signedInSession(backend);
      addBurger();
      backend.cartAnswer = (_) => _refused;

      final checkout = CheckoutController(session: session);
      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.needsReview);
      expect(checkout.changeDetails, [
        'This branch is closed right now.',
        'Choose an option from How would you like it cooked?.',
      ]);
      checkout.dispose();
    });

    testWidgets('shows the server\'s reasons instead of a generic sentence',
        (tester) async {
      await signedInSession(backend);
      addBurger();
      backend.cartAnswer = (_) => _refused;

      // Shown as soon as checkout has asked the price, before any tap
      // (customer app audit P0 item 4), each with its fix.
      await pump(tester, const CheckoutPaymentScreen());

      expect(find.byKey(const Key('checkout-issues')), findsOneWidget);
      expect(find.text('Fix these 2 things before you pay'), findsOneWidget);
      expect(find.textContaining('This branch is closed right now.'),
          findsOneWidget);
      expect(
        find.textContaining('Choose an option from How would you like it cooked?.'),
        findsOneWidget,
      );
      expect(find.byKey(const Key('checkout-fix-0-browseOthers')), findsOneWidget);
      expect(find.byKey(const Key('checkout-fix-1-remove')), findsOneWidget);
      expect(find.textContaining('Something in your order changed'),
          findsNothing);

      // Confirm waits until they are fixed.
      final confirm = tester.widget<FilledButton>(find.byKey(const Key('checkout-confirm')));
      expect(confirm.onPressed, isNull);
      expect(find.text('Fix the problems above to order'), findsOneWidget);
      expect(backend.orders, isEmpty);
    });

    testWidgets('a guest sees the problems before being asked to sign in',
        (tester) async {
      await guestBrowsingSession(backend);
      addBurger();
      backend.cartAnswer = (_) => _refused;

      await pump(tester, const CheckoutPaymentScreen());

      expect(find.textContaining('This branch is closed right now.'), findsOneWidget);
      expect(find.text('Fix the problems above to order'), findsOneWidget);
      // Nothing to tap that would open the sign-in sheet first.
      expect(tester.widget<FilledButton>(find.byKey(const Key('checkout-confirm'))).onPressed, isNull);
    });

    testWidgets('removing a dish the restaurant cannot make prices the basket again',
        (tester) async {
      await signedInSession(backend);
      addBurger();
      backend.cartAnswer = (_) => _refused;

      await pump(tester, const CheckoutPaymentScreen());
      await tester.tap(find.byKey(const Key('checkout-fix-1-remove')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));

      // The burger was the only line: the basket is empty and checkout
      // closes rather than pricing nothing.
      expect(CartController.instance.items, isEmpty);
    });

    testWidgets('falls back to the generic sentence when no reason is given',
        (tester) async {
      await signedInSession(backend);
      addBurger();
      backend.cartAnswer = (_) => const CartValidation(
            branchId: 'branch-burger',
            lines: [],
            subtotalCentimes: 850000,
            deliveryFeeCentimes: 150000,
            totalCentimes: 1000000,
            deliveryFeeBasis: '',
            orderable: false,
            changes: [],
          );

      await pump(tester, const CheckoutPaymentScreen());

      expect(find.textContaining('Something in your order changed'),
          findsOneWidget);
      expect(find.byKey(const Key('checkout-fix-0-acceptPrices')), findsOneWidget);
    });
  });

  group('home', () {
    test('the greeting has a name only when there is one', () {
      final evening = DateTime(2026, 1, 1, 20);
      expect(homeGreeting(evening, ''), 'Good evening');
      expect(homeGreeting(evening, 'Jérôme'), 'Good evening, Jérôme');
      expect(homeGreeting(DateTime(2026, 1, 1, 8), ''), 'Good morning');
      expect(homeGreeting(DateTime(2026, 1, 1, 14), ''), 'Good afternoon');
      expect(homeGreeting(DateTime(2026, 1, 1, 1), ''), 'Good evening');
    });

    testWidgets('a guest sees no name, no points and no wallet',
        (tester) async {
      await guestBrowsingSession(backend);

      await pump(tester, const ImmersiveHomeScreen());

      expect(find.textContaining('Merveille'), findsNothing);
      expect(find.byKey(const Key('home-loyalty-card')), findsNothing);
      expect(find.textContaining('pts'), findsNothing);
      expect(find.textContaining('Gold member'), findsNothing);
      expect(find.byIcon(Icons.account_balance_wallet_outlined), findsNothing);
      expect(find.textContaining('45.8k'), findsNothing);
    });

    testWidgets('a customer is greeted by name and sees their real points',
        (tester) async {
      backend.loyaltyPoints = 320;
      final session = await signedInSession(backend);
      await session.refreshLoyalty();

      await pump(tester, const ImmersiveHomeScreen());

      expect(find.textContaining(', Jérôme'), findsOneWidget);
      expect(find.textContaining('Merveille'), findsNothing);
      expect(find.byKey(const Key('home-loyalty-card')), findsOneWidget);
      expect(find.text('320 pts'), findsOneWidget);
      expect(find.textContaining('12450'), findsNothing);
      expect(find.textContaining('Platinum'), findsNothing);
      // No wallet endpoint, so no balance.
      expect(find.byIcon(Icons.account_balance_wallet_outlined), findsNothing);
    });
  });

  group('tracking banner', () {
    testWidgets('follows the same stage as the status card', (tester) async {
      final session = await signedInSession(backend);
      final placed = await session.ordering.placeOrder(
        branchId: 'branch-burger',
        addressId: 'address-1',
        lines: const [CartLineRequest(itemId: 'item-burger', quantity: 1)],
        idempotencyKey: 'banner',
      );
      final order = placed.valueOrNull!;

      await pump(
        tester,
        LiveTrackingScreen(orderId: order.id, justPlaced: true),
      );

      String banner() => tester
          .widget<Text>(find.byKey(const Key('tracking-just-placed-text')))
          .data!;
      String card() =>
          tester.widget<Text>(find.byKey(const Key('tracking-status'))).data!;

      expect(banner(), contains(card()));
      expect(banner(), isNot(contains('with the restaurant')));

      // Delivered: banner and card move together.
      backend.finishOrder('delivered');
      // The next poll, on the server's cadence.
      await tester.pump(const Duration(seconds: 6));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 100));

      expect(card(), 'Delivered');
      expect(banner(), contains('Delivered'));

      // Stop polling before the test ends.
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    });
  });

  group('checkout payment methods', () {
    testWidgets('are the networks the API accepts, with no invented accounts',
        (tester) async {
      await signedInSession(backend);
      addBurger();

      await pump(tester, const CheckoutPaymentScreen());

      expect(find.text('M-Pesa'), findsOneWidget);
      expect(find.text('Orange Money'), findsOneWidget);
      expect(find.text('Airtel Money'), findsOneWidget);
      expect(find.text('Card'), findsNothing);
      expect(find.text('Cash on Delivery'), findsNothing);
      expect(find.textContaining('4242'), findsNothing);
      expect(find.textContaining('***'), findsNothing);
      expect(find.text('Apply promo code'), findsNothing);
    });
  });

  group('checkout delivery note', () {
    testWidgets('the note typed at checkout is sent with the order',
        (tester) async {
      await signedInSession(backend);
      addBurger();

      await pump(tester, const CheckoutPaymentScreen());
      await tester.enterText(find.byType(TextField).first, 'Gate is blue');
      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 600));

      expect(backend.lastDeliveryInstructions, 'Gate is blue');

      // Stop tracking's polling before the test ends.
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    });
  });

  group('the edit window before an order is sent', () {
    testWidgets('Edit order stops it; letting the bar fill sends it', (tester) async {
      CheckoutPaymentScreen.editWindow = const Duration(seconds: 2);
      addTearDown(() => CheckoutPaymentScreen.editWindow = Duration.zero);
      await signedInSession(backend);
      addBurger();

      await pump(tester, const CheckoutPaymentScreen());
      await tester.enterText(find.byKey(const Key('checkout-instructions')), 'First try');
      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 300));
      expect(find.byKey(const Key('checkout-placing')), findsOneWidget);

      await tester.tap(find.byKey(const Key('checkout-edit-order')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.byKey(const Key('checkout-placing')), findsNothing);
      // Nothing was sent.
      expect(backend.lastDeliveryInstructions, isNot('First try'));

      await tester.tap(find.textContaining('Confirm Order'));
      await tester.pump();
      await tester.pump(const Duration(seconds: 2));
      await tester.pump(const Duration(milliseconds: 600));
      await tester.pump(const Duration(milliseconds: 600));
      expect(backend.lastDeliveryInstructions, 'First try');

      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    });
  });

  group('account', () {
    testWidgets('a guest sees no stats and no wallet, favourites or promos',
        (tester) async {
      await guestBrowsingSession(backend);

      await pump(tester, const AccountProfileScreen());

      expect(find.byKey(const Key('account-stats')), findsNothing);
      expect(find.textContaining('12 450'), findsNothing);
      expect(find.text('Payment methods'), findsNothing);
      expect(find.text('My favorites'), findsNothing);
      expect(find.text('Promotions'), findsNothing);
      expect(find.text('Gold'), findsNothing);

      // Nothing that only an account can do (TL-032), and no tier (TL-039).
      expect(find.byKey(const Key('account-log-out')), findsNothing);
      expect(find.byKey(const Key('account-download-data')), findsNothing);
      expect(find.byKey(const Key('account-personal-information')), findsNothing);
      expect(find.byKey(const Key('delete-account')), findsNothing);
      expect(find.byKey(const Key('account-tier')), findsNothing);
      expect(find.text('No account yet'), findsNothing);
      // Favourites are real now, and kept for a guest too (TL-048).
      expect(find.byKey(const Key('account-favourites')), findsOneWidget);
    });

    testWidgets('a customer sees their real points and order count',
        (tester) async {
      backend.loyaltyPoints = 320;
      final session = await signedInSession(backend);
      await session.refreshLoyalty();

      await pump(tester, const AccountProfileScreen());

      expect(find.byKey(const Key('account-stats')), findsOneWidget);
      expect(find.text('320'), findsOneWidget);
      // The loyalty API's tier, as Rewards names it (TL-039).
      expect(find.text('Bronze member'), findsOneWidget);
      expect(find.textContaining('12 450'), findsNothing);
      // One saved address in the fake, not a fixed "3".
      expect(find.text('3'), findsNothing);
    });

    testWidgets('Log out signs the customer out', (tester) async {
      final session = await signedInSession(backend);

      await pump(tester, const AccountProfileScreen());
      await tester.ensureVisible(find.text('Log out'));
      await tester.tap(find.text('Log out'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'Log out'));
      await tester.pumpAndSettle();

      expect(session.isAuthenticated, isFalse);
      expect(backend.calls, contains('logout'));
    });
  });

  group('restaurant page', () {
    testWidgets('shows no invented fee, reviewers, phone or hygiene grade',
        (tester) async {
      await guestBrowsingSession(backend);

      // The storefront as production builds it, from the backend.
      final burgerLab = await CustomerServices.instance.catalogue
          .loadMenu('branch-burger');

      await pump(tester, RestaurantDetailScreen(restaurant: burgerLab!));

      expect(find.textContaining('fee'), findsNothing);
      expect(find.textContaining('Free delivery over'), findsNothing);
      for (final s in visibleText(tester)) {
        expect(s.contains(r'$'), isFalse, reason: 'dollar sign in "$s"');
      }

      // Nobody has rated it: no Reviews tab at all (plan R6), and no
      // invented reviewers anywhere.
      expect(find.text('Reviews'), findsNothing);
      expect(find.textContaining('Merveille'), findsNothing);

      await tester.tap(find.text('Info'));
      await tester.pumpAndSettle();
      expect(find.textContaining('+243'), findsNothing);
      expect(find.textContaining('Grade A'), findsNothing);
    });
  });

  group('home order pill', () {
    testWidgets('is absent without an order instead of an invented ETA',
        (tester) async {
      await guestBrowsingSession(backend);

      await pump(tester, const ImmersiveHomeScreen());

      expect(find.byKey(const Key('home-active-order-pill')), findsNothing);
      expect(find.text('15 min'), findsNothing);
    });
  });

  group('no promises the backend does not keep', () {
    testWidgets('Home: no Luxe upsell, fake filters, ratings or "Trending"',
        (tester) async {
      await guestBrowsingSession(backend);

      await pump(tester, const ImmersiveHomeScreen());

      expect(find.textContaining('Luxe'), findsNothing);
      expect(find.textContaining('days free'), findsNothing);
      expect(find.text('Top Rated'), findsNothing);
      expect(find.text('Free Delivery'), findsNothing);
      expect(find.textContaining('Trending'), findsNothing);
      // Restaurants from the API carry no rating, so no stars are drawn.
      expect(find.byIcon(Icons.star_rounded), findsNothing);
      expect(
        CustomerServices.instance.catalogue.restaurants
            .every((r) => !r.hasRating),
        isTrue,
      );
    });

    testWidgets('Profile has no Luxe entry', (tester) async {
      await signedInSession(backend);

      await pump(tester, const AccountProfileScreen());

      expect(find.textContaining('Luxe'), findsNothing);
      expect(find.text('Try free'), findsNothing);
    });

    testWidgets('restaurant page shows no rating for an API restaurant',
        (tester) async {
      await guestBrowsingSession(backend);
      final burgerLab = await CustomerServices.instance.catalogue
          .loadMenu('branch-burger');

      await pump(tester, RestaurantDetailScreen(restaurant: burgerLab!));

      expect(find.byIcon(Icons.star_rounded), findsNothing);
    });

    testWidgets('checkout is ASAP, with the branch\'s own estimate, when the API offers no time for later',
        (tester) async {
      await signedInSession(backend);
      addBurger();

      await pump(tester, const CheckoutPaymentScreen());

      // The fake's discovery answer gives Burger Lab 25 minutes: shown as
      // a window, the same rule as the restaurant rows (plan C2).
      expect(find.text('20–30 min'), findsOneWidget);
      expect(find.text('15–25 min'), findsNothing);
      expect(find.text('Schedule'), findsNothing);
      expect(find.byKey(const Key('checkout-schedule')), findsNothing);
      expect(find.text('Contactless delivery'), findsNothing);
      // Cash: nothing to leave at the door without handing it over.
      expect(find.byKey(const Key('checkout-leave-at-door')), findsNothing);
    });

    testWidgets('checkout offers a time for later and a tip when the API does (G-124, #54)',
        (tester) async {
      backend.slots = DeliverySlots.fromJson(const {
        'enabled': true,
        'days': [
          {
            'date': '2026-12-03',
            'slots': [
              {'starts_at': '2026-12-03T17:00:00+00:00', 'local_time': '18:00'},
            ],
          },
        ],
      });
      backend.tipOptions = const TipOptions(enabled: true, currency: 'CDF', presets: [50000, 100000], maxCentimes: 5000000);
      await signedInSession(backend);
      addBurger();

      await pump(tester, const CheckoutPaymentScreen());

      expect(find.byKey(const Key('checkout-asap')), findsOneWidget);
      expect(find.text('Schedule for later'), findsOneWidget);
      expect(find.byKey(const Key('tip-none')), findsOneWidget);
      expect(find.text('1 000 FC'), findsOneWidget);

      await tester.tap(find.byKey(const Key('tip-100000')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));

      // The tip is in the amount to pay, as the API priced it.
      expect(find.byKey(const Key('checkout-tip')), findsOneWidget);
      expect(
        tester.widget<Text>(find.byKey(const Key('checkout-total'))).data,
        '11 000 FC',
      );

      await tester.tap(find.byKey(const Key('checkout-schedule')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
      await tester.tap(find.byKey(const Key('slot-2026-12-03T17:00:00+00:00')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));

      expect(backend.lastQuotedScheduledFor, '2026-12-03T17:00:00+00:00');
    });

    testWidgets('help: no live chat, no invented promises, real contact',
        (tester) async {
      await signedInSession(backend);
      await CustomerServices.instance.orders.load();
      // An order to ask about.
      await CustomerServices.instance.session.ordering.placeOrder(
        branchId: 'branch-burger',
        addressId: 'address-1',
        lines: const [CartLineRequest(itemId: 'item-burger', quantity: 1)],
        idempotencyKey: 'help',
      );
      await CustomerServices.instance.orders.load();

      await pump(tester, const HelpSupportScreen());

      expect(find.text('Live chat'), findsNothing);
      expect(find.textContaining('wallet'), findsNothing);
      expect(find.textContaining('credit you'), findsNothing);
      // The whole number and address, not "+243 …" (TL-012).
      expect(find.text('+243 89 700 5500'), findsOneWidget);
      expect(find.text('support@tastylife.cd'), findsOneWidget);
      expect(find.text('+243 …'), findsNothing);

      await tester.ensureVisible(find.text('Get help'));
      await tester.tap(find.text('Get help'));
      await tester.pumpAndSettle();

      // A form to say what is wrong, about that order (TL-011) - not a
      // reference in a toast that disappears.
      expect(find.byType(ContactSupportScreen), findsOneWidget);
      final reference = CustomerServices.instance.orders.orders.first.reference;
      expect(find.textContaining(reference), findsOneWidget);
      expect(find.byKey(const Key('support-message')), findsOneWidget);
    });

    testWidgets('notifications: an honest empty state, nothing seeded',
        (tester) async {
      await guestBrowsingSession(backend);

      await pump(tester, const NotificationsScreen());

      expect(find.byKey(const Key('notifications-empty')), findsOneWidget);
      expect(find.textContaining('N’ice Cream'), findsNothing);
      expect(find.textContaining('app update'), findsNothing);
    });
  });
}

const _refused = CartValidation(
  branchId: 'branch-burger',
  lines: [],
  subtotalCentimes: 850000,
  deliveryFeeCentimes: 150000,
  totalCentimes: 1000000,
  deliveryFeeBasis: '',
  orderable: false,
  changes: [
    CartChange(
      type: 'branch_closed',
      item: 'Gombe',
      detail: 'This branch is closed right now.',
    ),
    CartChange(
      type: 'modifier_required',
      item: 'Cheese Burger EK',
      group: 'How would you like it cooked?',
      detail: 'Choose an option from How would you like it cooked?.',
    ),
  ],
);
