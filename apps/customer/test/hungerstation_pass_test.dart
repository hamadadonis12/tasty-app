import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/api/api_error.dart';
import 'package:customer/data/api_customer_repositories.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/domain/models/customer_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/checkout/checkout_issues.dart';
import 'package:customer/features/orders/active_order_card.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/models/restaurant.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';
import 'support/recording_surface.dart';

/// The customer app made to feel like HungerStation, from the owner's
/// iPhone recordings: a floating order card, several orders at once, a
/// checkout that explains its total and never spins without an end, and a
/// restaurant page whose tabs stay put. Plus the QA report's TL items on the
/// same screens.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  CustomerOrder order(
    String status, {
    String id = 'order-1',
    String reference = 'TL-1000',
    ArrivalWindow? arrival,
    String fulfilment = 'delivery',
    String? restaurant = 'Burger Lab',
  }) =>
      CustomerOrder(
        id: id,
        reference: reference,
        status: status,
        isActive: status != 'delivered' && status != 'cancelled',
        restaurant: restaurant,
        itemCount: 1,
        totalCentimes: 1000000,
        arrival: arrival,
        fulfilment: fulfilment,
      );

  void addToCart() {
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

  Future<void> pump(WidgetTester tester, Widget child, {Size size = const Size(390, 844)}) async {
    // The phone's size as the app reads it (MediaQuery), not only the
    // surface it draws on: setSurfaceSize alone leaves MediaQuery at 800x600.
    tester.view
      ..physicalSize = size
      ..devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: child));
    await tester.pump(const Duration(milliseconds: 300));
  }

  group('the order from the server', () {
    test('reads the arrival window and the restaurant slug', () {
      final parsed = CustomerOrder.fromJson({
        'id': 'o1',
        'reference': 'TL-1',
        'status': 'picked_up',
        'restaurant_slug': 'burger-lab',
        'arrival': {
          'from': '2026-12-11T11:45:00+00:00',
          'to': '2026-12-11T12:00:00+00:00',
          'eta_at': '2026-12-11T11:52:00+00:00',
          'status': 'late',
        },
      });

      expect(parsed.restaurantSlug, 'burger-lab');
      expect(parsed.arrival!.from, DateTime.utc(2026, 12, 11, 11, 45).toLocal());
      expect(parsed.arrival!.isLate, isTrue);
    });

    test('no window, or a broken one, is no window at all', () {
      expect(CustomerOrder.fromJson({'id': 'o1', 'status': 'preparing'}).arrival, isNull);
      expect(CustomerOrder.fromJson({'id': 'o1', 'arrival': {'from': 'soon'}}).arrival, isNull);
      // A status the app does not know is not shown as one.
      final odd = CustomerOrder.fromJson({
        'id': 'o1',
        'arrival': {'from': '2026-12-11T11:45:00Z', 'to': '2026-12-11T12:00:00Z', 'status': 'maybe'},
      });
      expect(odd.arrival!.status, isNull);
    });

    test('every order on its way comes from one request, newest first', () async {
      final sent = <http.Request>[];
      final client = ApiClient(
        baseUrl: 'https://example.test/api/v1',
        tokenStore: InMemoryTokenStore('t'),
        httpClient: MockClient((request) async {
          sent.add(request);
          return http.Response(
            jsonEncode({
              'data': {'id': 'o2', 'reference': 'TL-2', 'status': 'preparing'},
              'meta': {
                'also_active': [
                  {'id': 'o1', 'reference': 'TL-1'},
                ],
                'orders': [
                  {'id': 'o2', 'reference': 'TL-2', 'status': 'preparing'},
                  {'id': 'o1', 'reference': 'TL-1', 'status': 'picked_up'},
                ],
              },
            }),
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
      );

      final orders = (await ApiOrderingRepository(client: client).activeOrders()).valueOrNull!;

      expect(sent, hasLength(1));
      expect(orders.map((o) => o.id), ['o2', 'o1']);
      expect(orders.last.status, 'picked_up');
    });
  });

  group('several orders at once', () {
    late FakeBackend backend;
    late CustomerSession session;

    setUp(() async {
      backend = FakeBackend();
      session = await signedInSession(backend);
      CartController.instance.clear();
    });

    tearDown(teardownFakeBackend);

    Future<void> placeOne(String key) => session.ordering.placeOrder(
          branchId: 'branch-burger',
          addressId: 'address-1',
          lines: const [_Line()],
          idempotencyKey: key,
        );

    test('the session holds every order on its way, newest first', () async {
      await placeOne('first');
      await placeOne('second');

      await session.refreshActiveOrder();

      expect(session.activeOrders.map((o) => o.id), ['order-2', 'order-1']);
      expect(session.activeOrder!.id, 'order-2');
    });

    test('an order just placed goes first, beside the others', () async {
      await placeOne('first');
      await session.refreshActiveOrder();

      session.adoptPlacedOrder(order('placed', id: 'order-9'));

      expect(session.activeOrders.map((o) => o.id), ['order-9', 'order-1']);
    });

    test('a lost answer is never mistaken for an order already on its way', () async {
      await placeOne('first');
      await session.refreshActiveOrder();
      addToCart();
      final checkout = CheckoutController(session: session);
      addTearDown(checkout.dispose);
      await checkout.prepare();

      // The request never arrived: nothing new was written.
      backend.nextFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      expect(await checkout.place(), isFalse);

      expect(await checkout.recoverAfterLostResponse(), isNull);
      expect(checkout.stage, isNot(CheckoutStage.placed));
      expect(CartController.instance.items, isNotEmpty);
    });

    test('the price check says beforehand when the limit is reached', () async {
      backend.maxActiveOrders = 1;
      await placeOne('first');
      addToCart();

      final checkout = CheckoutController(session: session);
      addTearDown(checkout.dispose);
      await checkout.prepare();

      expect(checkout.canPlace, isFalse);
      final issues = checkoutIssues(checkout);
      expect(issues.single.text, backend.activeLimitMessage);
      expect(issues.single.fixes, contains(CheckoutFix.trackOrders));
      expect(checkoutFixLabel(CheckoutFix.trackOrders, issues.single), 'See my orders');
    });

    test('a refusal at placing for the limit offers the orders, not "try again"', () async {
      addToCart();
      final checkout = CheckoutController(session: session);
      addTearDown(checkout.dispose);
      await checkout.prepare();
      // Another phone placed the last allowed order meanwhile.
      backend.maxActiveOrders = 1;
      await placeOne('elsewhere');

      expect(await checkout.place(), isFalse);

      expect(checkout.failure!.code, ApiErrorCode.orderAlreadyActive);
      final issues = checkoutIssues(checkout);
      expect(issues.single.fixes.first, CheckoutFix.trackOrders);
      expect(issues.single.fixes, isNot(contains(CheckoutFix.tryAgain)));
    });
  });

  group('the floating order card', () {
    setUp(() => installFakeBackend(FakeBackend()));
    tearDown(teardownFakeBackend);

    testWidgets('one sentence, the window in bold, and "On time" only when the server says so',
        (tester) async {
      final arrival = ArrivalWindow(
        from: DateTime(2026, 12, 11, 11, 45),
        to: DateTime(2026, 12, 11, 12),
        status: 'on_time',
      );
      await pump(
        tester,
        Scaffold(body: ActiveOrderCard(order: order('preparing', arrival: arrival), onTap: () {})),
      );

      expect(find.text('Burger Lab is preparing your order'), findsOneWidget);
      expect(find.text('11:45 – 12:00'), findsOneWidget);
      expect(find.byKey(const Key('active-order-on-time')), findsOneWidget);
      expect(find.byKey(const Key('active-order-late')), findsNothing);
      // First of three steps, and it is the one moving.
      expect(find.byKey(const Key('order-steps-0')), findsOneWidget);
      expect(find.byKey(const Key('order-steps-current')), findsOneWidget);
    });

    testWidgets('no window from the server: no time and no chip, nothing invented', (tester) async {
      await pump(tester, Scaffold(body: ActiveOrderCard(order: order('placed'), onTap: () {})));

      expect(find.text('Waiting for Burger Lab to accept your order'), findsOneWidget);
      expect(find.byKey(const Key('active-order-window')), findsNothing);
      expect(find.byKey(const Key('active-order-on-time')), findsNothing);
      expect(find.byKey(const Key('active-order-late')), findsNothing);
    });

    testWidgets('running late, and on the way', (tester) async {
      final arrival = ArrivalWindow(from: DateTime(2026, 12, 11, 11, 45), to: DateTime(2026, 12, 11, 12), status: 'late');
      await pump(tester, Scaffold(body: ActiveOrderCard(order: order('picked_up', arrival: arrival), onTap: () {})));

      expect(find.byKey(const Key('active-order-late')), findsOneWidget);
      expect(find.text('Running late'), findsOneWidget);
      expect(find.byKey(const Key('order-steps-1')), findsOneWidget);
    });

    testWidgets('a tap opens that order', (tester) async {
      CustomerOrder? opened;
      await pump(
        tester,
        Scaffold(
          body: ActiveOrdersPager(orders: [order('preparing')], onOpen: (o) => opened = o),
        ),
      );

      await tester.tap(find.byKey(const Key('active-order-card-order-1')));
      expect(opened?.id, 'order-1');
      // One order: no pager, no dots.
      expect(find.byKey(const Key('active-orders-dots')), findsNothing);
    });

    testWidgets('a few orders: a pager with a dot each, swiped one by one', (tester) async {
      CustomerOrder? opened;
      await pump(
        tester,
        Scaffold(
          body: ActiveOrdersPager(
            orders: [
              order('preparing', id: 'order-2', reference: 'TL-2'),
              order('picked_up', id: 'order-1', reference: 'TL-1'),
            ],
            onOpen: (o) => opened = o,
          ),
        ),
      );

      expect(find.byKey(const Key('active-orders-pager')), findsOneWidget);
      expect(find.byKey(const Key('active-orders-dots')), findsOneWidget);

      await tester.drag(find.byKey(const Key('active-orders-pager')), const Offset(-400, 0));
      // The current step's bar moves on purpose, so the card never settles:
      // let the page swipe finish instead.
      for (var i = 0; i < 10; i++) {
        await tester.pump(const Duration(milliseconds: 100));
      }
      await tester.tap(find.byKey(const Key('active-order-card-order-1')));
      expect(opened?.id, 'order-1');
    });

    testWidgets('readable in dark mode', (tester) async {
      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.darkTheme,
          home: Scaffold(body: ActiveOrderCard(order: order('ready'), onTap: () {})),
        ),
      );
      final box = tester.widget<Container>(find.byKey(const Key('active-order-card-order-1')));
      final color = (box.decoration as BoxDecoration).color;
      expect(color, isNot(Colors.white));
    });
  });

  group('the lock-screen card with several orders', () {
    test('the notification follows the newest; each order ends on its own', () async {
      final surface = RecordingSurface();
      final mirror = _Mirror();
      final card = LiveOrderCard(surface: surface, mirrors: [mirror]);

      await card.show(order('preparing', id: 'order-1'), null, primary: false);
      await card.show(order('preparing', id: 'order-2'), null, primary: true);
      // The older order moving on does not take the notification back.
      await card.show(order('picked_up', id: 'order-1'), null, primary: false);

      expect(surface.updates.map((u) => u['headline']).length, 2);
      expect(card.shownOrderIds, {'order-1', 'order-2'});
      expect(mirror.shown, ['order-1', 'order-2', 'order-1']);

      await card.show(order('delivered', id: 'order-1'), null, primary: false);

      expect(card.shownOrderIds, {'order-2'});
      expect(mirror.cleared, ['order-1:delivered']);
      // order-2's notification stays.
      expect(surface.clears, 0);
    });
  });

  group('checkout', () {
    late FakeBackend backend;

    setUp(() async {
      installFakeNetworkImages();
      CartController.instance.clear();
      backend = FakeBackend();
      await signedInSession(backend);
      addToCart();
    });

    tearDown(teardownFakeBackend);

    testWidgets('the total is explained above Confirm, with the same number as the button', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());
      await tester.pump(const Duration(milliseconds: 300));

      // 8 500 FC of food and a 1 500 FC delivery fee: 10 000 FC.
      expect(find.byKey(const Key('checkout-confirm-summary')), findsOneWidget);
      expect(
        find.descendant(of: find.byKey(const Key('confirm-summary-items')), matching: find.textContaining('8')),
        findsWidgets,
      );
      expect(find.byKey(const Key('confirm-summary-delivery')), findsOneWidget);
      final total = tester.widget<Text>(
        find.descendant(of: find.byKey(const Key('confirm-summary-total')), matching: find.byType(Text)).last,
      );
      expect(find.textContaining(total.data!), findsWidgets);
      expect(find.textContaining('Confirm Order  ·  ${total.data}'), findsOneWidget);
      expect(find.byKey(const Key('confirm-summary-other')), findsNothing);
    });

    testWidgets('at the limit, the problem shows before Confirm and Confirm stays off', (tester) async {
      backend.maxActiveOrders = 1;
      await CustomerServices.instance.session.ordering.placeOrder(
        branchId: 'branch-burger',
        addressId: 'address-1',
        lines: const [_Line()],
        idempotencyKey: 'earlier',
      );
      final placedBefore = backend.placeOrderCalls;

      await pump(tester, const CheckoutPaymentScreen());
      await tester.pump(const Duration(milliseconds: 300));

      expect(find.text(backend.activeLimitMessage), findsOneWidget);
      expect(find.byKey(const Key('checkout-fix-0-trackOrders')), findsOneWidget);
      final confirm = tester.widget<FilledButton>(find.byKey(const Key('checkout-confirm')));
      expect(confirm.onPressed, isNull);
      // Nothing more than the order this test placed itself.
      expect(backend.placeOrderCalls, placedBefore);
    });

    testWidgets('a tip over the limit is refused with the limit, not cut down quietly (TL-033)', (tester) async {
      backend.tipOptions = const TipOptions(enabled: true, currency: 'CDF', presets: [50000], maxCentimes: 5000000);
      await pump(tester, const CheckoutPaymentScreen());
      await tester.pump(const Duration(milliseconds: 300));
      final other = find.byKey(const Key('tip-other'));

      // Checkout builds its sections as they come near the screen: scroll
      // down to the tip, as a customer would.
      await tester.scrollUntilVisible(other, 300, scrollable: find.byType(Scrollable).first);
      // Then above the Confirm bar that stays at the bottom of the screen.
      await tester.drag(find.byType(Scrollable).first, const Offset(0, -250));
      await tester.pump();
      await tester.tap(other);
      await tester.pumpAndSettle();
      await tester.enterText(find.byKey(const Key('tip-amount')), '99999999');
      await tester.tap(find.byKey(const Key('tip-amount-save')));
      await tester.pump();

      expect(find.textContaining('The most you can tip is'), findsOneWidget);
      // Still open, nothing chosen.
      expect(find.byKey(const Key('tip-amount')), findsOneWidget);
    });

    testWidgets('a pickup says where to collect it and calls the time "Pick-up time" (TL-050)', (tester) async {
      backend.branchAddress = '12 Avenue du Commerce';
      await pump(tester, const CheckoutPaymentScreen());
      await tester.tap(find.byKey(const Key('checkout-pickup')));
      await tester.pump(const Duration(milliseconds: 300));
      await tester.pump(const Duration(milliseconds: 300));

      expect(find.byKey(const Key('checkout-pickup-card')), findsOneWidget);
      expect(find.text('12 Avenue du Commerce'), findsOneWidget);
      expect(find.byKey(const Key('checkout-pickup-directions')), findsOneWidget);
      expect(find.text('Pick-up time'), findsOneWidget);
      expect(find.text('Delivery Time'), findsNothing);
      expect(find.byKey(const Key('confirm-summary-delivery')), findsNothing);
    });

    testWidgets('a saved address picked from checkout shows at once (TL-038)', (tester) async {
      final session = CustomerServices.instance.session;
      backend.addresses.add(
        const CustomerAddress(id: 'address-2', label: 'Work', address: '5 Boulevard du 30 Juin', lat: -4.3167, lng: 15.3),
      );
      await session.refreshAddresses();

      await pump(tester, const CheckoutPaymentScreen());
      await tester.tap(find.byKey(const Key('checkout-address-saved')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('checkout-saved-address-address-2')));
      await tester.pump(const Duration(milliseconds: 300));
      await tester.pump(const Duration(milliseconds: 300));

      expect(session.deliveryPoint!.addressId, 'address-2');
      expect(find.text('5 Boulevard du 30 Juin'), findsOneWidget);
    });

    testWidgets('the note for the driver survives leaving checkout (TL-041)', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());
      await tester.enterText(find.byKey(const Key('checkout-instructions')), 'Blue gate');
      await tester.pumpWidget(const SizedBox());
      await pump(tester, const CheckoutPaymentScreen());

      expect(find.text('Blue gate'), findsOneWidget);
      await tester.enterText(find.byKey(const Key('checkout-instructions')), '');
    });

    testWidgets('without a Maps key the address card keeps its plain band', (tester) async {
      await pump(tester, const CheckoutPaymentScreen());
      expect(find.byKey(const Key('address-map-placeholder')), findsOneWidget);
      expect(find.byKey(const Key('address-map-preview')), findsNothing);
    });
  });

  group('the restaurant page tabs', () {
    tearDown(teardownFakeBackend);

    Restaurant storefront() => Restaurant(
          id: 'r-local',
          name: 'Burger Lab',
          cuisine: '',
          district: 'Gombe',
          heroImage: '',
          rating: 0,
          reviewCount: 0,
          etaMinutes: 25,
          deliveryFee: 0,
          priceLevel: '',
          menu: RestaurantCatalog.byId('burger-lab').menu,
          assetKey: 'burger-lab',
        );

    testWidgets('Info shows only Info, full width, and hides a row with nothing in it', (tester) async {
      installFakeNetworkImages();
      installFakeBackend(FakeBackend());
      await pump(tester, RestaurantDetailScreen(restaurant: storefront()));
      final firstDish = storefront().menu.first.name;
      expect(find.text(firstDish), findsWidgets);

      await tester.tap(find.text('Info'));
      await tester.pumpAndSettle();

      // No menu left behind the Info content.
      expect(find.text(firstDish), findsNothing);
      expect(find.byKey(const Key('info-address')), findsOneWidget);
      // The cuisine is empty: no "Cuisine" row with nothing under it.
      expect(find.byKey(const Key('info-cuisine')), findsNothing);
      final infoWidth = tester.getSize(find.byKey(const Key('info-address'))).width;
      expect(infoWidth, greaterThan(300));

      await tester.tap(find.text('Menu'));
      await tester.pumpAndSettle();
      expect(find.text(firstDish), findsWidgets);
    });

    testWidgets('switching tab keeps the header where it was', (tester) async {
      installFakeNetworkImages();
      installFakeBackend(FakeBackend());
      await pump(tester, RestaurantDetailScreen(restaurant: storefront()));

      // Scroll the menu so the photo has collapsed.
      await tester.drag(find.byType(CustomScrollView), const Offset(0, -900));
      await tester.pumpAndSettle();
      final tabsBefore = tester.getTopLeft(find.byKey(const Key('restaurant-tabs'))).dy;

      await tester.tap(find.text('Info'));
      await tester.pumpAndSettle();

      // Still pinned in the same place: the photo did not come back.
      expect(tester.getTopLeft(find.byKey(const Key('restaurant-tabs'))).dy, tabsBefore);
    });

    testWidgets('the Info tab shows the branch details the API sends (TL-029)', (tester) async {
      installFakeNetworkImages();
      final backend = FakeBackend()
        ..branchPhone = '+243 81 000 0000'
        ..minimumOrderCentimes = 500000
        ..deliveryFeeFromCentimes = 150000;
      backend.openingHours.add(const OpeningHours(day: 1, opens: '08:00', closes: '22:00'));
      await guestBrowsingSession(backend);
      final burgerLab = await CustomerServices.instance.catalogue.loadMenu('branch-burger');

      await pump(tester, RestaurantDetailScreen(restaurant: burgerLab!));
      await tester.tap(find.text('Info'));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('info-phone')), findsOneWidget);
      expect(find.byKey(const Key('info-hours')), findsOneWidget);
      expect(find.textContaining('08:00 – 22:00'), findsOneWidget);
      expect(find.byKey(const Key('info-minimum')), findsOneWidget);
      expect(find.byKey(const Key('info-fee')), findsOneWidget);
      expect(find.byKey(const Key('info-cuisine')), findsOneWidget);
    });
  });
}

class _Mirror implements LiveOrderMirror {
  final List<String> shown = [];
  final List<String> cleared = [];

  @override
  Future<bool> show(LiveOrderCardContent content) async {
    shown.add(content.orderId);
    return false;
  }

  @override
  Future<void> clear(String orderId, {LiveOrderCardContent? last}) async => cleared.add('$orderId:${last?.status}');
}

/// One burger, by the fake menu's id.
class _Line extends CartLineRequest {
  const _Line() : super(itemId: 'item-burger', quantity: 1);
}
