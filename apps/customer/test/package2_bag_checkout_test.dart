import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/checkout_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/checkout/checkout_memory.dart';
import 'package:customer/features/checkout/order_payment.dart';
import 'package:customer/features/checkout/payment_resume.dart';
import 'package:customer/features/checkout/payment_waiting_screen.dart';
import 'package:customer/features/orders/reorder.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/l10n/tr.dart';
import 'package:customer/screens/customer/cart_screen.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/state/local_store.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// The bag, checkout, payment and reorder (HungerStation experience plan,
/// package 2: B1-B4, C1-C5, P1-P3, RO1, and QA TL-028, TL-038, TL-051,
/// TL-057).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late FakeBackend backend;

  setUp(() {
    installFakeNetworkImages();
    backend = FakeBackend();
    CartController.instance.clear();
    CheckoutMemory.instance = CheckoutMemory(store: MemoryLocalStore());
    PaymentResume.instance = PaymentResume(store: MemoryLocalStore());
  });

  tearDown(() {
    AppLocale.override = 'en';
    OrderPayment.clock = DateTime.now;
    CartController.instance.clock = DateTime.now;
    CartController.instance.clear();
    teardownFakeBackend();
    CheckoutMemory.instance = CheckoutMemory();
    PaymentResume.instance = PaymentResume();
  });

  CartItem burger({String? modifier, List<String> modifierIds = const []}) => CartItem(
        id: FakeBackend.burger.id,
        menuItemId: FakeBackend.burger.id,
        name: FakeBackend.burger.name,
        price: FakeBackend.burger.priceCentimes / 100,
        image: '',
        modifier: modifier,
        modifierIds: modifierIds,
      );

  CartItem wings() => CartItem(
        id: FakeBackend.fries.id,
        menuItemId: FakeBackend.fries.id,
        name: FakeBackend.fries.name,
        price: FakeBackend.fries.priceCentimes / 100,
        image: '',
      );

  void bagFromBurgerLab(List<CartItem> lines) {
    final cart = CartController.instance..clear();
    cart.setRestaurant(id: 'r-burger', name: 'Burger Lab', branchId: 'branch-burger', assetKey: 'burger-lab');
    for (final line in lines) {
      cart.add(line);
    }
  }

  MenuItemDto dish(String id, String name, int centimes, {bool available = true}) =>
      MenuItemDto(id: id, name: name, priceCentimes: centimes, available: available, modifierGroups: const []);

  /// Drinks and desserts on Burger Lab's menu, and a dish that is neither.
  void drinksAndDesserts() {
    backend.moreCategories = [
      MenuCategoryDto(id: 'cat-drinks', name: 'Drinks', items: [
        dish('item-cola', 'Cola', 150000),
        dish('item-juice', 'Passion juice', 200000),
      ]),
      MenuCategoryDto(id: 'cat-sweet', name: 'Desserts & glaces', items: [
        dish('item-cake', 'Chocolate cake', 300000, available: false),
        dish('item-ice', 'Vanilla ice', 250000),
      ]),
      MenuCategoryDto(id: 'cat-steak', name: 'Steaks', items: [dish('item-steak', 'Rib steak', 2000000)]),
    ];
  }

  void bagFromShawarMama() {
    final cart = CartController.instance..clear();
    cart.setRestaurant(id: 'r-shawar', name: "Shawar'Mama", branchId: 'branch-shawar');
    cart.add(const CartItem(id: 'item-shawarma', menuItemId: 'item-shawarma', name: 'Shawarma', price: 5000, image: ''));
  }

  Future<void> settle(WidgetTester tester, [int rounds = 2]) async {
    for (var i = 0; i < rounds; i++) {
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
    }
  }

  Future<void> open(
    WidgetTester tester,
    Widget home, {
    Size size = const Size(390, 2600),
    ThemeData? theme,
    GlobalKey<NavigatorState>? navigator,
    double textScale = 1,
  }) async {
    await tester.binding.setSurfaceSize(size);
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(
      navigatorKey: navigator,
      theme: theme ?? TastyTheme.lightTheme,
      builder: (context, child) => MediaQuery(
        data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(textScale)),
        child: child!,
      ),
      home: home,
    ));
    await settle(tester);
  }

  /// Let an opened order's screens stop their clocks before the test ends.
  Future<void> closeAll(WidgetTester tester) async {
    await tester.pumpWidget(const SizedBox());
    await tester.pump(const Duration(minutes: 3));
  }

  String total(WidgetTester tester) => tester.widget<Text>(find.byKey(const Key('checkout-total'))).data!;

  final confirm = find.byKey(const Key('checkout-confirm'));

  group('the bag', () {
    testWidgets('names its restaurant, and Add more items opens its menu (B1)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      await open(tester, const CartScreen());

      expect(tester.widget<Text>(find.byKey(const Key('bag-restaurant'))).data, 'Burger Lab');

      await tester.tap(find.byKey(const Key('bag-add-more')));
      await settle(tester);

      expect(find.byType(RestaurantDetailScreen), findsOneWidget);
    });

    testWidgets('Add more items goes back to the menu under the bag, not to a second copy (B1)', (tester) async {
      await signedInSession(backend);
      final restaurant = (await CustomerServices.instance.catalogue.loadMenu('branch-burger'))!;
      bagFromBurgerLab([burger()]);
      final navigator = GlobalKey<NavigatorState>();
      await open(tester, RestaurantDetailScreen(restaurant: restaurant), navigator: navigator);
      navigator.currentState!.push(MaterialPageRoute<void>(builder: (_) => const CartScreen()));
      await settle(tester);
      expect(find.byType(CartScreen), findsOneWidget);

      await tester.tap(find.byKey(const Key('bag-add-more')));
      await settle(tester);

      expect(find.byType(CartScreen), findsNothing);
      expect(find.byType(RestaurantDetailScreen, skipOffstage: false), findsOneWidget);
      expect(navigator.currentState!.canPop(), isFalse);
    });

    testWidgets('opens up to date: a sold-out dish goes, a new price is taken, both said (B2)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger(), wings()]);
      backend.cartAnswer = (_) => const CartValidation(
            branchId: 'branch-burger',
            lines: [
              PricedLine(
                itemId: 'item-burger',
                name: 'Cheese Burger EK',
                quantity: 1,
                unitPriceCentimes: 900000,
                lineTotalCentimes: 900000,
                modifiers: [],
              ),
            ],
            subtotalCentimes: 900000,
            deliveryFeeCentimes: 150000,
            totalCentimes: 1050000,
            deliveryFeeBasis: '',
            orderable: true,
            changes: [
              CartChange(type: 'quantity_reduced', item: 'Bone-in Wings', itemId: 'item-wings', detail: 'Sold out.', available: 0),
            ],
          );
      await open(tester, const CartScreen());

      final cart = CartController.instance;
      expect(cart.items.map((i) => i.name), ['Cheese Burger EK']);
      expect(cart.items.single.price, 9000);
      expect(find.byKey(const Key('change-notes')), findsOneWidget);
      expect(find.text('Your bag was updated'), findsOneWidget);
      expect(find.text('Bone-in Wings is sold out. We took it out of your bag.'), findsOneWidget);
      expect(find.text('Cheese Burger EK is now ${formatFc(9000)} (was ${formatFc(8500)}).'), findsOneWidget);
      expect(tester.widget<Text>(find.byKey(const Key('bag-subtotal'))).data, formatFc(9000));

      await tester.tap(find.byKey(const Key('change-notes-ok')));
      await settle(tester);
      expect(find.byKey(const Key('change-notes')), findsNothing);
    });

    testWidgets('a dish taken out comes back with Undo, from the minus button or a swipe (B3)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger(), wings()]);
      await open(tester, const CartScreen());
      final cart = CartController.instance;

      // At one, the minus button takes the dish out.
      await tester.tap(find.byKey(const Key('bag-line-1-less')));
      await settle(tester);
      expect(cart.items.map((i) => i.name), ['Cheese Burger EK']);
      expect(find.text('Bone-in Wings removed'), findsOneWidget);

      await tester.tap(find.byKey(const Key('undo-snack-action')));
      await settle(tester);
      expect(cart.items.map((i) => i.name), ['Cheese Burger EK', 'Bone-in Wings']);

      // A swipe does the same, and Undo puts it back in its place.
      await tester.drag(find.byKey(const Key('bag-line-0')), const Offset(-600, 0));
      await settle(tester);
      expect(cart.items.map((i) => i.name), ['Bone-in Wings']);
      expect(find.text('Cheese Burger EK removed'), findsOneWidget);

      await tester.tap(find.byKey(const Key('undo-snack-action')));
      await settle(tester);
      expect(cart.items.map((i) => i.name), ['Cheese Burger EK', 'Bone-in Wings']);

      // The offer goes by itself.
      await tester.tap(find.byKey(const Key('bag-line-1-less')));
      await settle(tester);
      await tester.pump(const Duration(seconds: 5));
      await settle(tester);
      expect(find.byKey(const Key('undo-snack-action')), findsNothing);
    });

    testWidgets('a closed restaurant: schedule for later, or empty the bag with Undo (B4)', (tester) async {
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
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      backend.cartAnswer = (_) => const CartValidation(
            branchId: 'branch-burger',
            lines: [],
            subtotalCentimes: 0,
            deliveryFeeCentimes: 0,
            totalCentimes: 0,
            deliveryFeeBasis: '',
            orderable: false,
            changes: [CartChange(type: 'branch_closed', item: '', detail: 'Burger Lab is closed.')],
          );
      await open(tester, const CartScreen());

      expect(find.byKey(const Key('bag-closed')), findsOneWidget);
      expect(find.text('Burger Lab is closed now. Schedule your order for later, or empty your bag.'), findsOneWidget);

      await tester.tap(find.byKey(const Key('bag-closed-empty')));
      await settle(tester);
      expect(CartController.instance.items, isEmpty);

      await tester.tap(find.byKey(const Key('undo-snack-action')));
      await settle(tester);
      expect(CartController.instance.items, hasLength(1));

      await tester.tap(find.byKey(const Key('bag-closed-schedule')));
      await settle(tester);
      expect(find.byType(CheckoutPaymentScreen), findsOneWidget);
    });

    testWidgets('closed with no times for later: only emptying is offered (B4)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      backend.cartAnswer = (_) => const CartValidation(
            branchId: 'branch-burger',
            lines: [],
            subtotalCentimes: 0,
            deliveryFeeCentimes: 0,
            totalCentimes: 0,
            deliveryFeeBasis: '',
            orderable: false,
            changes: [CartChange(type: 'branch_closed', item: '', detail: '')],
          );
      await open(tester, const CartScreen());

      expect(find.text('Burger Lab is closed now. Empty your bag, or come back when it opens.'), findsOneWidget);
      expect(find.byKey(const Key('bag-closed-schedule')), findsNothing);
      expect(find.byKey(const Key('bag-closed-empty')), findsOneWidget);
    });

    testWidgets('a bag left for a day is read against today’s restaurants first (B4)', (tester) async {
      await signedInSession(backend);
      CartController.instance.clock = () => DateTime.now().subtract(const Duration(days: 2));
      bagFromBurgerLab([burger()]);
      CartController.instance.clock = DateTime.now;
      int listed() => backend.calls.where((c) => c == 'restaurants').length;
      final before = listed();

      await open(tester, const CartScreen());

      expect(listed(), before + 1);
      expect(backend.calls, contains('validateCart'));
    });

    testWidgets('suggests drinks and desserts from the same menu, one tap to add (B5)', (tester) async {
      drinksAndDesserts();
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      await open(tester, const CartScreen());

      expect(find.byKey(const Key('bag-also-like')), findsOneWidget);
      expect(find.text('Often ordered with'), findsOneWidget);
      expect(find.byKey(const Key('bag-also-like-item-cola')), findsOneWidget);
      expect(find.byKey(const Key('bag-also-like-item-juice')), findsOneWidget);
      expect(find.byKey(const Key('bag-also-like-item-ice')), findsOneWidget);
      // Sold out, or not a drink or a dessert: not offered.
      expect(find.byKey(const Key('bag-also-like-item-cake')), findsNothing);
      expect(find.byKey(const Key('bag-also-like-item-steak')), findsNothing);

      await tester.tap(find.byKey(const Key('bag-also-like-item-cola')));
      await settle(tester);

      expect(CartController.instance.items.map((i) => i.name), ['Cheese Burger EK', 'Cola']);
      expect(CartController.instance.items.last.menuItemId, 'item-cola');
      expect(find.byKey(const Key('bag-also-like-item-cola')), findsNothing);
    });

    testWidgets('suggests nothing while the restaurant is closed (B5)', (tester) async {
      drinksAndDesserts();
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      backend.cartAnswer = (_) => const CartValidation(
            branchId: 'branch-burger',
            lines: [],
            subtotalCentimes: 0,
            deliveryFeeCentimes: 0,
            totalCentimes: 0,
            deliveryFeeBasis: '',
            orderable: false,
            changes: [CartChange(type: 'branch_closed', item: '', detail: '')],
          );
      await open(tester, const CartScreen());

      expect(find.byKey(const Key('bag-closed')), findsOneWidget);
      expect(find.byKey(const Key('bag-also-like')), findsNothing);
    });

    testWidgets('lays out at 320 px with text at 200%', (tester) async {
      drinksAndDesserts();
      await signedInSession(backend);
      bagFromBurgerLab([burger(modifier: 'Well done, Bacon', modifierIds: const ['mod-well', 'mod-bacon']), wings()]);
      await open(tester, const CartScreen(), size: const Size(320, 2400), textScale: 2);

      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('bag-add-more')), findsOneWidget);
      expect(find.byKey(const Key('bag-checkout')), findsOneWidget);
      expect(find.byKey(const Key('bag-also-like')), findsOneWidget);
    });
  });

  group('reorder (RO1)', () {
    CustomerOrder pastOrder(List<OrderLine> items) => CustomerOrder(
          id: 'o-1',
          reference: 'TL-1000',
          status: 'delivered',
          isActive: false,
          totalCentimes: 0,
          itemCount: items.length,
          restaurant: 'Burger Lab',
          branchId: 'branch-burger',
          items: items,
        );

    const burgerThen = OrderLine(
      itemId: 'item-burger',
      name: 'Cheese Burger EK',
      quantity: 1,
      unitPriceCentimes: 800000,
      lineTotalCentimes: 800000,
    );
    const gone = OrderLine(
      itemId: 'item-gone',
      name: 'Old special',
      quantity: 1,
      unitPriceCentimes: 300000,
      lineTotalCentimes: 300000,
    );

    Future<void> openReorder(WidgetTester tester, CustomerOrder order) async {
      await open(
        tester,
        Scaffold(
          body: Builder(
            builder: (context) => Center(
              child: FilledButton(onPressed: () => reorderOrder(context, order), child: const Text('Reorder')),
            ),
          ),
        ),
      );
      await tester.tap(find.text('Reorder'));
      await settle(tester);
    }

    testWidgets('the bag opens with what changed said at the top', (tester) async {
      await signedInSession(backend);
      await openReorder(tester, pastOrder(const [burgerThen, gone]));

      expect(find.byType(CartScreen), findsOneWidget);
      expect(find.text('Your order is back in your bag'), findsOneWidget);
      expect(find.text('Old special is not available now, so it was not added.'), findsOneWidget);
      expect(find.text('Cheese Burger EK is now ${formatFc(8500)} (was ${formatFc(8000)}).'), findsOneWidget);
      expect(CartController.instance.items.single.name, 'Cheese Burger EK');
    });

    testWidgets('a bag from another restaurant is asked about first', (tester) async {
      await signedInSession(backend);
      bagFromShawarMama();
      final cart = CartController.instance;
      await openReorder(tester, pastOrder(const [burgerThen]));

      expect(find.text('Start a new bag?'), findsOneWidget);
      await tester.tap(find.byKey(const Key('keep-basket')));
      await settle(tester);
      expect(cart.restaurantName, "Shawar'Mama");
      expect(cart.items.single.name, 'Shawarma');
      expect(find.byType(CartScreen), findsNothing);

      await tester.tap(find.text('Reorder'));
      await settle(tester);
      await tester.tap(find.byKey(const Key('replace-basket')));
      await settle(tester);
      expect(cart.restaurantName, 'Burger Lab');
      expect(cart.items.single.name, 'Cheese Burger EK');
      expect(find.byType(CartScreen), findsOneWidget);
    });

    testWidgets('when nothing can be ordered it says so and opens the restaurant, bag untouched', (tester) async {
      await signedInSession(backend);
      bagFromShawarMama();
      await openReorder(tester, pastOrder(const [gone]));

      expect(find.text('None of these dishes can be ordered right now.'), findsOneWidget);
      expect(find.byType(RestaurantDetailScreen), findsOneWidget);
      expect(find.text('Start a new bag?'), findsNothing);
      expect(CartController.instance.items.single.name, 'Shawarma');
    });
  });

  group('checkout', () {
    test('starts with the last payment method, tip and door choice (C1)', () async {
      final memory = CheckoutMemory(store: MemoryLocalStore());
      await memory.write(const CheckoutChoices(paymentMethod: 'mpesa', tipCentimes: 100000, leaveAtDoor: true));
      backend.tipOptions = const TipOptions(enabled: true, currency: 'CDF', presets: [50000, 100000], maxCentimes: 5000000);
      final session = await signedInSession(backend);
      bagFromBurgerLab([burger()]);

      final checkout = CheckoutController(session: session, memory: memory);
      addTearDown(checkout.dispose);
      await checkout.loadPaymentOptions();
      await checkout.prepare();
      await pumpEventQueue();

      expect(checkout.paymentMethod, 'mpesa');
      expect(checkout.leaveAtDoor, isTrue);
      expect(checkout.tipCentimes, 100000);
      expect(backend.lastQuotedTipCentimes, 100000);
    });

    test('a remembered way to pay that is no longer offered is not used (C1)', () async {
      final memory = CheckoutMemory(store: MemoryLocalStore());
      await memory.write(const CheckoutChoices(paymentMethod: 'orange'));
      final session = await signedInSession(backend);
      bagFromBurgerLab([burger()]);

      final checkout = CheckoutController(session: session, memory: memory);
      addTearDown(checkout.dispose);
      await checkout.loadPaymentOptions();

      expect(checkout.paymentMethod, backend.paymentOptions.defaultMethod);
    });

    testWidgets('how an order was paid is kept for next time (C1)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      await open(tester, const CheckoutPaymentScreen());

      await tester.tap(find.byKey(const Key('pay-mpesa')));
      await settle(tester);
      await tester.tap(find.byKey(const Key('checkout-leave-at-door')));
      await settle(tester);
      await tester.tap(confirm);
      await settle(tester, 3);
      expect(find.byKey(const Key('checkout-pay-step')), findsOneWidget);

      final saved = await CheckoutMemory.instance.read();
      expect(saved.paymentMethod, 'mpesa');
      expect(saved.leaveAtDoor, isTrue);

      await closeAll(tester);
    });

    test('the time for now is a window, the rule the restaurant rows use (C2)', () {
      expect(CheckoutController.etaWindow(25), (20, 30));
      expect(CheckoutController.etaWindow(30), (25, 35));
      expect(CheckoutController.etaWindow(3), (5, 10));
      expect(CheckoutController.etaWindow(null), isNull);
      expect(CheckoutController.etaWindow(0), isNull);
    });

    testWidgets('a total that moved is said, and one more tap orders at it (C3)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      var payable = 1000000;
      backend.cartAnswer = (_) => CartValidation(
            branchId: 'branch-burger',
            lines: const [
              PricedLine(
                itemId: 'item-burger',
                name: 'Cheese Burger EK',
                quantity: 1,
                unitPriceCentimes: 850000,
                lineTotalCentimes: 850000,
                modifiers: [],
              ),
            ],
            subtotalCentimes: 850000,
            deliveryFeeCentimes: payable - 850000,
            totalCentimes: payable,
            payableTotalCentimes: payable,
            deliveryFeeBasis: '',
            orderable: true,
            changes: const [],
            quoteId: 'quote-$payable',
            // Already over by the phone's clock: Confirm asks again, and the
            // price is not watched in a loop.
            quoteExpiresAt: DateTime(2020),
          );
      await open(tester, const CheckoutPaymentScreen());
      expect(total(tester), formatFc(10000));

      payable = 1100000;
      await tester.tap(confirm);
      await settle(tester);

      expect(backend.placeOrderCalls, 0);
      expect(find.text('The total changed to ${formatFc(11000)}. Check it, then tap Confirm Order again.'), findsOneWidget);
      expect(total(tester), formatFc(11000));

      await tester.tap(confirm);
      await settle(tester, 3);
      expect(backend.placeOrderCalls, 1);
      expect(backend.lastClientPayableCentimes, 1100000);

      await closeAll(tester);
    });

    testWidgets('a price that runs out is asked again, and a new total is said above the button (C3)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      var payable = 1000000;
      backend.cartAnswer = (_) => CartValidation(
            branchId: 'branch-burger',
            lines: const [],
            subtotalCentimes: 850000,
            deliveryFeeCentimes: payable - 850000,
            totalCentimes: payable,
            payableTotalCentimes: payable,
            deliveryFeeBasis: '',
            orderable: true,
            changes: const [],
            quoteId: 'quote-$payable',
            quoteExpiresAt: DateTime.now().add(const Duration(minutes: 10)),
          );
      await open(tester, const CheckoutPaymentScreen());
      expect(find.byKey(const Key('checkout-total-changed')), findsNothing);

      payable = 1100000;
      await tester.pump(const Duration(minutes: 10));
      await settle(tester);

      expect(total(tester), formatFc(11000));
      expect(find.byKey(const Key('checkout-total-changed')), findsOneWidget);
      expect(find.text('The total changed to ${formatFc(11000)}.'), findsOneWidget);
    });

    testWidgets('the summary shows the options chosen for each dish (TL-051)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger(modifier: 'Well done, Bacon', modifierIds: const ['mod-well', 'mod-bacon'])]);
      await open(tester, const CheckoutPaymentScreen());

      expect(
        find.descendant(of: find.byKey(const Key('checkout-line-0')), matching: find.text('Well done, Bacon')),
        findsOneWidget,
      );
    });

    testWidgets('a dish that is gone is taken out with "Remove from bag" (TL-057)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger(), wings()]);
      backend.cartAnswer = (_) => const CartValidation(
            branchId: 'branch-burger',
            lines: [],
            subtotalCentimes: 0,
            deliveryFeeCentimes: 0,
            totalCentimes: 0,
            deliveryFeeBasis: '',
            orderable: false,
            changes: [
              CartChange(type: 'unavailable', item: 'Bone-in Wings', itemId: 'item-wings', detail: 'Bone-in Wings is not available.'),
            ],
          );
      await open(tester, const CheckoutPaymentScreen());

      expect(find.text('Remove from bag'), findsOneWidget);
      expect(find.text('Remove from basket'), findsNothing);
    });

    testWidgets('signing in at checkout delivers to the account’s own address (TL-038)', (tester) async {
      final session = await guestBrowsingSession(backend);
      backend.addresses
        ..clear()
        ..add(FakeBackend.home);
      bagFromBurgerLab([burger()]);
      await open(tester, const CheckoutPaymentScreen());

      await tester.tap(confirm);
      await settle(tester);
      await tester.tap(find.text('Sign in'));
      await settle(tester);
      await tester.enterText(find.byKey(const Key('auth-phone')), '085 000 0001');
      await tester.tap(find.byKey(const Key('auth-primary-signInPhone')));
      await settle(tester);
      await tester.enterText(find.byKey(const Key('auth-code')), backend.otp);
      await tester.tap(find.byKey(const Key('auth-primary-signInCode')));
      await settle(tester, 4);

      expect(session.isAuthenticated, isTrue);
      expect(session.deliveryPoint?.addressId, FakeBackend.home.id);
      expect(backend.placeOrderCalls, 1);
      expect(backend.lastAddressId, FakeBackend.home.id);

      await closeAll(tester);
    });

    testWidgets('the address Edit chip reads in dark mode (TL-028)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      await open(tester, const CheckoutPaymentScreen(), theme: TastyTheme.darkTheme);

      final scheme = TastyTheme.darkTheme.colorScheme;
      final chip = tester.widget<Material>(find.byKey(const Key('checkout-address-edit-chip')));
      expect(chip.color, scheme.surfaceContainerHighest);
      final label = tester.widget<Text>(
        find.descendant(of: find.byKey(const Key('checkout-address-edit')), matching: find.text('Edit')),
      );
      expect(label.style?.color, scheme.onSurface);
    });

    testWidgets('lays out at 320 px with text at 200%, and the button says the total (C5)', (tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger(modifier: 'Well done, Bacon', modifierIds: const ['mod-well', 'mod-bacon'])]);
      await open(tester, const CheckoutPaymentScreen(), size: const Size(320, 4000), textScale: 2);

      expect(tester.takeException(), isNull);
      final button = find.descendant(of: confirm, matching: find.textContaining(total(tester)));
      expect(button, findsOneWidget);
    });
  });

  group('paying', () {
    Future<void> reachThePayStep(WidgetTester tester) async {
      await signedInSession(backend);
      bagFromBurgerLab([burger()]);
      await open(tester, const CheckoutPaymentScreen());
      await tester.tap(find.byKey(const Key('pay-mpesa')));
      await settle(tester);
      await tester.tap(confirm);
      await settle(tester, 3);
    }

    testWidgets('the account’s number is ready, and the time to pay is said (P1, P2)', (tester) async {
      await reachThePayStep(tester);

      expect(find.byKey(const Key('checkout-pay-step')), findsOneWidget);
      expect(find.text('+243850000001'), findsOneWidget);
      expect(find.byKey(const Key('checkout-pay-deadline')), findsOneWidget);
      // Kept on the phone until it is paid or cancelled (P3).
      expect((await PaymentResume.instance.read())?.started, isFalse);

      await closeAll(tester);
    });

    testWidgets('waiting for the phone: what to do, the time left, and Send again after a minute (P2)', (tester) async {
      backend.nextPaymentOutcome = 'processing';
      var later = Duration.zero;
      OrderPayment.clock = () => DateTime.now().add(later);
      await reachThePayStep(tester);

      await tester.tap(find.byKey(const Key('checkout-pay')));
      await settle(tester);

      expect(find.byKey(const Key('checkout-payment-waiting')), findsOneWidget);
      expect(find.byKey(const Key('checkout-payment-countdown')), findsOneWidget);
      expect(find.text('1. Check your phone.'), findsOneWidget);
      expect(find.text('2. Enter your PIN.'), findsOneWidget);
      expect(find.text('3. We will carry on by ourselves.'), findsOneWidget);
      expect(find.byKey(const Key('checkout-pay-resend')), findsNothing);
      expect((await PaymentResume.instance.read())?.started, isTrue);

      later = const Duration(seconds: 61);
      await tester.pump(const Duration(seconds: 1));
      await tester.pump();
      expect(find.byKey(const Key('checkout-pay-resend')), findsOneWidget);

      later = const Duration(minutes: 5);
      await closeAll(tester);
    });

    testWidgets('an order left waiting for its payment is picked up at the next launch (P3)', (tester) async {
      final session = await signedInSession(backend);
      backend.orders.add(const CustomerOrder(
        id: 'o-wait',
        reference: 'TL-2000',
        status: 'awaiting_payment',
        isActive: true,
        totalCentimes: 1000000,
        itemCount: 1,
        restaurant: 'Burger Lab',
        branchId: 'branch-burger',
        awaitingPayment: true,
        paymentMethod: 'mpesa',
      ));
      await PaymentResume.instance.remember(const PendingPayment(orderId: 'o-wait', methodLabel: 'M-Pesa'));

      final navigator = GlobalKey<NavigatorState>();
      await open(tester, const Scaffold(body: SizedBox()), navigator: navigator);
      await PaymentResume.instance.resumeOnLaunch(session: session, navigator: navigator.currentState);
      await settle(tester);

      expect(find.byType(PaymentWaitingScreen), findsOneWidget);
      expect(find.text('Pay for your order'), findsOneWidget);

      await closeAll(tester);
    });

    testWidgets('an order no longer waiting is forgotten, not shown (P3)', (tester) async {
      final session = await signedInSession(backend);
      backend.orders.add(const CustomerOrder(
        id: 'o-paid',
        reference: 'TL-2001',
        status: 'confirmed',
        isActive: true,
        totalCentimes: 1000000,
        itemCount: 1,
        restaurant: 'Burger Lab',
        branchId: 'branch-burger',
      ));
      await PaymentResume.instance.remember(const PendingPayment(orderId: 'o-paid'));

      final navigator = GlobalKey<NavigatorState>();
      await open(tester, const Scaffold(body: SizedBox()), navigator: navigator);
      await PaymentResume.instance.resumeOnLaunch(session: session, navigator: navigator.currentState);
      await settle(tester);

      expect(find.byType(PaymentWaitingScreen), findsNothing);
      expect(await PaymentResume.instance.read(), isNull);
    });
  });
}
