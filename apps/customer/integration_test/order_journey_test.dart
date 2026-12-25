import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:customer/features/orders/order_receipt_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/main.dart' as app;
import 'package:customer/screens/customer/cart_screen.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/screens/customer/splash_screen_1.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

/// One customer's order, from opening the app to eating, photographed at
/// every step.
///
/// The customer's part is driven by taps: choosing a restaurant and a dish,
/// the bag, checkout, signing in with a code, paying cash, following the
/// order, showing the handover code and rating it. What only the restaurant,
/// dispatch or the driver can do (accept, cook, assign, drive, take the code)
/// goes through their own API endpoints, and the log says so. It changes
/// data, so run it ONLY against a freshly seeded local demo API:
///   TOUR_OUT=/some/dir flutter drive --driver=test_driver/design_tour_driver.dart \
///     --target=integration_test/order_journey_test.dart -d SIMULATOR \
///     --dart-define=API_BASE_URL=http://127.0.0.1:8231/api/v1 \
///     --dart-define=CUSTOMER_SHOW_SIMULATED_OTP=true --dart-define=CUSTOMER_SIMULATE_LOCATION=true \
///     --dart-define=DEMO_PASSWORD=... --dart-define=TOUR_PREFIX=light
///
/// Screenshots are saved as `prefix/NN-step.png`, in the order they happen.
void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  const prefix = String.fromEnvironment('TOUR_PREFIX', defaultValue: 'journey');
  const phone = String.fromEnvironment('TOUR_PHONE', defaultValue: '+243850000001');
  const baseUrl = String.fromEnvironment('API_BASE_URL', defaultValue: 'http://127.0.0.1:8231/api/v1');
  const demoPassword = String.fromEnvironment('DEMO_PASSWORD', defaultValue: 'tastylife-demo-only');
  const restaurantName = String.fromEnvironment('JOURNEY_RESTAURANT', defaultValue: 'Burger Lab');
  const dishName = String.fromEnvironment('JOURNEY_DISH', defaultValue: 'Cheese Burger EK');

  if (baseUrl.contains('staging') || !baseUrl.contains('127.0.0.1')) {
    throw StateError('the order journey changes data: run it against a local demo API only');
  }

  final log = <String>[];
  final problems = <String>[];
  var n = 0;

  void say(String line) {
    log.add(line);
    debugPrint('JOURNEY: $line');
  }

  Future<void> settle(WidgetTester tester, [int frames = 20]) async {
    for (var i = 0; i < frames; i++) {
      await tester.pump(const Duration(milliseconds: 150));
    }
  }

  Future<void> capture(WidgetTester tester, String name) async {
    n++;
    final label = '$prefix/${n.toString().padLeft(2, '0')}-$name';
    await IntegrationTestWidgetsFlutterBinding.instance.convertFlutterSurfaceToImage();
    await tester.pump();
    await IntegrationTestWidgetsFlutterBinding.instance.takeScreenshot(label);
    debugPrint('TOUR SHOT $label');
  }

  /// The app's own questions (usage sharing on first launch, offers after
  /// the first delivery) come up by themselves, over whatever is on screen.
  /// Each is photographed as its own step when it appears, then answered
  /// "No thanks", so it never hides the screen a step is about.
  Future<void> dismissPrompts(WidgetTester tester) async {
    for (final (key, name) in [('consent-analytics', 'privacy-question'), ('consent-marketing', 'offers-question')]) {
      if (find.byKey(Key(key)).evaluate().isEmpty) continue;
      await settle(tester, 6);
      await capture(tester, name);
      final no = find.byKey(const Key('consent-no'));
      if (no.evaluate().isNotEmpty) {
        await tester.tap(no.last, warnIfMissed: false);
        await settle(tester, 12);
        say('The app asked ($name); answered No thanks');
      }
    }
  }

  Future<void> shot(WidgetTester tester, String name) async {
    await settle(tester, 8);
    await dismissPrompts(tester);
    await capture(tester, name);
  }

  Future<void> step(String name, Future<void> Function() body) async {
    try {
      await body();
    } catch (e) {
      problems.add('$name: $e');
      debugPrint('TOUR FAIL $name: $e');
    }
  }

  NavigatorState navigator(WidgetTester tester) => tester.state<NavigatorState>(find.byType(Navigator).first);

  Finder vertical() => find.byWidgetPredicate(
        (w) => w is Scrollable && (w.axisDirection == AxisDirection.down || w.axisDirection == AxisDirection.up),
      );

  Future<void> waitFor(WidgetTester tester, bool Function() ready, {int tries = 80}) async {
    for (var i = 0; i < tries && !ready(); i++) {
      await tester.pump(const Duration(milliseconds: 250));
    }
  }

  /// Scrolls the screen's vertical list until [finder] is built (lists are
  /// lazy: a row below the fold is not in the tree yet).
  Future<bool> scrollTo(WidgetTester tester, Finder finder, {int tries = 18, double by = 280}) async {
    for (var i = 0; i < tries; i++) {
      for (var f = 0; f < 4; f++) {
        if (finder.evaluate().isNotEmpty) return true;
        await tester.pump(const Duration(milliseconds: 250));
      }
      final lists = vertical().hitTestable();
      if (lists.evaluate().isEmpty) return false;
      await tester.drag(lists.first, Offset(0, -by), warnIfMissed: false);
      await tester.pump(const Duration(milliseconds: 250));
    }
    return finder.evaluate().isNotEmpty;
  }

  Future<void> toTop(WidgetTester tester) async {
    final lists = vertical().hitTestable();
    if (lists.evaluate().isNotEmpty) {
      await tester.drag(lists.first, const Offset(0, 4000), warnIfMissed: false);
      await settle(tester, 8);
    }
  }

  Future<void> scrolledShot(WidgetTester tester, String name, {double by = 520}) async {
    final lists = vertical().hitTestable();
    if (lists.evaluate().isEmpty) return;
    await tester.drag(lists.first, Offset(0, -by), warnIfMissed: false);
    await settle(tester, 10);
    await shot(tester, name);
  }

  Future<void> tapFinder(WidgetTester tester, Finder f, {int wait = 14}) async {
    await dismissPrompts(tester);
    if (f.evaluate().isEmpty) throw StateError('not on screen: $f');
    await tester.ensureVisible(f.first);
    await settle(tester, 4);
    await tester.tap(f.first, warnIfMissed: false);
    await settle(tester, wait);
  }

  Future<void> tapKey(WidgetTester tester, String key, {int wait = 14}) => tapFinder(tester, find.byKey(Key(key)), wait: wait);

  // ---- Backend control: the restaurant, dispatch and the driver -----------
  Future<Map<String, dynamic>> call(String method, String path, {Map<String, dynamic>? body, String? token}) async {
    final client = HttpClient();
    final request = await client.openUrl(method, Uri.parse('$baseUrl$path'));
    request.headers.set('Accept', 'application/json');
    request.headers.set('Content-Type', 'application/json');
    if (token != null) request.headers.set('Authorization', 'Bearer $token');
    request.headers.set('Idempotency-Key', 'journey-${DateTime.now().microsecondsSinceEpoch}');
    if (body != null) request.write(jsonEncode(body));
    final response = await request.close();
    final text = await response.transform(utf8.decoder).join();
    client.close();
    final decoded = text.isEmpty ? <String, dynamic>{} : jsonDecode(text);
    return {'status': response.statusCode, ...(decoded is Map<String, dynamic> ? decoded : <String, dynamic>{})};
  }

  Future<String> login(String identifier) async {
    final r = await call('POST', '/auth/login',
        body: {'identifier': identifier, 'password': demoPassword, 'device_name': 'order-journey'});
    if (r['status'] != 200) throw StateError('login $identifier failed: $r');
    return (r['data'] as Map)['token'] as String;
  }

  /// What the tracking screen says the order is doing.
  String statusOnScreen(WidgetTester tester) {
    final f = find.byKey(const Key('tracking-status'));
    if (f.evaluate().isEmpty) return '';
    return tester.widget<Text>(f.first).data ?? '';
  }

  /// Waits for the open tracking screen to pick the change up by itself (it
  /// asks the server every few seconds), then photographs it.
  Future<void> trackingShot(WidgetTester tester, String name, String before,
      {String? orderId, bool Function()? until}) async {
    bool done() => statusOnScreen(tester) != before && (until == null || until());
    await waitFor(tester, done, tries: 120);
    if (!done() && orderId != null) {
      // Not picked up in 30 s: open the order again rather than photograph
      // the old state under a new name.
      say('$name: the open screen had not refreshed after 30 s; opened the order again');
      navigator(tester).popUntil((r) => r.isFirst);
      unawaited(navigator(tester).push(MaterialPageRoute<void>(builder: (_) => LiveTrackingScreen(orderId: orderId))));
      await settle(tester, 30);
    }
    await settle(tester, 10);
    await toTop(tester);
    await shot(tester, name);
    say('$name: "${statusOnScreen(tester)}"');
  }

  testWidgets('order journey', (tester) async {
    // ---- Opening the app ------------------------------------------------
    app.main();
    await tester.pump();
    // The splash is up for about a second and a half: photographed as soon
    // as it is drawn.
    for (var i = 0; i < 30 && find.byType(SplashScreen1).evaluate().isEmpty; i++) {
      await tester.pump(const Duration(milliseconds: 50));
    }
    await tester.pump(const Duration(milliseconds: 250));
    await capture(tester, 'open-the-app');
    await tester.pump(const Duration(seconds: 4));
    await settle(tester, 14);

    // The live order notification asks iOS for permission the first time,
    // and that system prompt would cover every later screenshot.
    LiveOrderCard.useSurface(_QuietSurface());

    final previousOnError = FlutterError.onError;
    FlutterError.onError = (details) {
      final where = RegExp(r'lib/[a-z_/]+\.dart:\d+').firstMatch(details.toString())?.group(0) ?? '';
      problems.add('flutter error: ${details.exceptionAsString().split('\n').first} $where');
      debugPrint('TOUR FLUTTER ERROR: ${details.exceptionAsString()} $where');
    };

    final services = CustomerServices.instance;
    final session = services.session;
    if (session.isAuthenticated) {
      // Left from an earlier run: the journey starts as a new visitor.
      await session.logout();
      await settle(tester, 14);
    }
    CartController.instance.clear();
    navigator(tester).popUntil((r) => r.isFirst);
    await settle(tester, 10);

    // ---- Home, as a visitor -------------------------------------------
    await step('home', () async {
      await waitFor(tester, () => services.catalogue.restaurants.isNotEmpty);
      // A first launch asks about sharing usage a moment after Home appears.
      await waitFor(tester, () => find.byKey(const Key('consent-analytics')).evaluate().isNotEmpty, tries: 32);
      await settle(tester, 10);
      await dismissPrompts(tester);
      if (!session.hasDeliveryPoint) {
        final card = find.byKey(const Key('catalogue-needs-location'));
        if (await scrollTo(tester, card, tries: 6)) {
          await shot(tester, 'choose-where-to-deliver');
          final use = find.descendant(of: card, matching: find.text('Use my location'));
          if (use.evaluate().isNotEmpty) await tapFinder(tester, use, wait: 21);
        }
      }
      if (!session.hasDeliveryPoint) {
        await session.useTemporaryPoint(lat: -4.3167, lng: 15.3000, label: 'Gombe', line: 'Boulevard du 30 Juin');
        say('The simulator gave no location; used a typed Gombe point (AUTOMATION)');
      }
      await waitFor(tester, () => services.catalogue.restaurants.isNotEmpty);
      await settle(tester, 12);
      await toTop(tester);
      await shot(tester, 'home');
      say('Home: ${services.catalogue.restaurants.length} restaurants deliver here');
    });

    // ---- Choosing a restaurant ----------------------------------------
    var restaurantTitle = restaurantName;
    await step('restaurant', () async {
      if (!services.catalogue.restaurants.any((r) => r.name == restaurantName)) {
        restaurantTitle = services.catalogue.restaurants.firstWhere((r) => r.orderable).name;
      }
      final card = find.text(restaurantTitle);
      if (!await scrollTo(tester, card, tries: 24)) throw StateError('$restaurantTitle not on Home');
      await settle(tester, 6);
      await shot(tester, 'restaurants-near-you');
      await tapFinder(tester, card, wait: 24);
      if (find.byType(RestaurantDetailScreen).evaluate().isEmpty) throw StateError('the restaurant did not open');
      final picked = services.catalogue.restaurants.firstWhere((r) => r.name == restaurantTitle);
      await waitFor(
          tester, () => picked.branchId != null && (services.catalogue.byBranchId(picked.branchId!)?.menu.isNotEmpty ?? false));
      await settle(tester, 12);
      await shot(tester, 'restaurant');
      say('Opened $restaurantTitle');
    });

    // ---- Choosing a dish ----------------------------------------------
    await step('dish', () async {
      var dish = find.text(dishName);
      if (!await scrollTo(tester, dish, tries: 20)) {
        // Another restaurant: its first dish.
        final picked = services.catalogue.restaurants.firstWhere((r) => r.name == restaurantTitle);
        final menu = services.catalogue.byBranchId(picked.branchId!)?.menu ?? const [];
        if (menu.isEmpty) throw StateError('no menu for $restaurantTitle');
        dish = find.text(menu.first.name);
        if (!await scrollTo(tester, dish, tries: 20)) throw StateError('no dish on screen');
      }
      await settle(tester, 6);
      await shot(tester, 'menu');
      await tapFinder(tester, dish, wait: 22);
      await shot(tester, 'dish');
      say('Opened the dish');
      // A required choice ("How would you like it cooked?").
      final medium = find.text('Medium');
      if (medium.evaluate().isNotEmpty) {
        await tapFinder(tester, medium, wait: 8);
        await shot(tester, 'dish-choice-made');
        say('Chose "Medium"');
      }
      final add = find.textContaining(RegExp('Add to bag', caseSensitive: false));
      if (!await scrollTo(tester, add, tries: 10)) throw StateError('no Add to bag button');
      await tapFinder(tester, add, wait: 20);
      if (find.byType(CustomizeOrderScreen).evaluate().isNotEmpty) {
        navigator(tester).pop();
        await settle(tester, 10);
      }
      if (CartController.instance.items.isEmpty) throw StateError('Add to bag added nothing');
      await waitFor(tester, () => find.byKey(const Key('bag-bar')).evaluate().isNotEmpty, tries: 20);
      await shot(tester, 'added-to-bag');
      say('Added ${CartController.instance.items.first.name} to the bag');
    });

    // ---- The bag ------------------------------------------------------
    await step('bag', () async {
      final bar = find.byKey(const Key('bag-bar'));
      if (bar.evaluate().isNotEmpty) {
        await tapFinder(tester, bar, wait: 20);
      } else {
        unawaited(navigator(tester).push(MaterialPageRoute<void>(builder: (_) => const CartScreen())));
        await settle(tester, 20);
        say('No bag bar on screen; opened the bag directly (AUTOMATION)');
      }
      await waitFor(tester, () => find.byKey(const Key('bag-checking')).evaluate().isEmpty, tries: 40);
      await shot(tester, 'bag');
    });

    // ---- Checkout, still a visitor ------------------------------------
    Finder cash() => find.byWidgetPredicate((w) =>
        w.key is ValueKey<String> &&
        (w.key! as ValueKey<String>).value.startsWith('pay-') &&
        (w.key! as ValueKey<String>).value.contains('cash'));

    Future<void> chooseCash() async {
      await toTop(tester);
      if (await scrollTo(tester, cash(), tries: 14, by: 250)) {
        await tapFinder(tester, cash(), wait: 10);
      }
    }

    await step('checkout', () async {
      final checkout = find.byKey(const Key('bag-checkout'));
      if (checkout.evaluate().isNotEmpty) {
        await tapFinder(tester, checkout, wait: 34);
      } else {
        unawaited(navigator(tester).push(MaterialPageRoute<void>(builder: (_) => const CheckoutPaymentScreen())));
        await settle(tester, 34);
        say('No checkout button in the bag; opened checkout directly (AUTOMATION)');
      }
      await shot(tester, 'checkout');
      await chooseCash();
      await shot(tester, 'checkout-pay-cash');
      say('Checkout opened; cash chosen');
    });

    // ---- Signing in, asked for at Confirm ------------------------------
    await step('sign-in', () async {
      for (var i = 0; i < 3 && find.byKey(const Key('auth-primary-choose')).evaluate().isEmpty; i++) {
        await tapKey(tester, 'checkout-confirm', wait: 20);
      }
      if (find.byKey(const Key('auth-primary-choose')).evaluate().isEmpty) {
        throw StateError('Confirm did not ask a visitor to sign in');
      }
      await shot(tester, 'sign-in-to-order');
      await tapKey(tester, 'auth-primary-choose', wait: 16);
      final field = find.byKey(const Key('auth-phone'));
      final local = phone.replaceFirst('+243', '');
      await tester.enterText(field.evaluate().isNotEmpty ? field.first : find.byType(TextField).hitTestable().first, local);
      await settle(tester, 6);
      await shot(tester, 'sign-in-phone-number');
      await tapKey(tester, 'auth-primary-signInPhone', wait: 30);
      await waitFor(tester, () => find.byKey(const Key('auth-code')).evaluate().isNotEmpty, tries: 40);
      await shot(tester, 'sign-in-code-sent');
      // The code the local backend echoes, read off the screen (no SMS).
      String? code;
      final notice = find.byKey(const Key('auth-simulated-notice'));
      for (final e in find.descendant(of: notice, matching: find.byWidgetPredicate((w) => w is Text || w is SelectableText)).evaluate()) {
        final w = e.widget;
        final data = w is SelectableText ? (w.data ?? '') : ((w as Text).data ?? w.textSpan?.toPlainText() ?? '');
        final m = RegExp(r'\b(\d{6})\b').firstMatch(data);
        if (m != null) code = m.group(1);
      }
      if (code == null) throw StateError('no code on the sign-in sheet');
      await tester.enterText(find.byKey(const Key('auth-code')).first, code);
      await settle(tester, 6);
      await shot(tester, 'sign-in-code-typed');
      await tapKey(tester, 'auth-primary-signInCode', wait: 30);
      await waitFor(tester, () => session.isAuthenticated, tries: 40);
      if (!session.isAuthenticated) throw StateError('the code did not sign in');
      say('Signed in with the code from the screen');
    });
    if (!session.isAuthenticated) {
      // The tapped sign-in failed: signed in through the app's session so
      // the rest of the order can still be photographed.
      navigator(tester).popUntil((r) => r is PageRoute);
      final challenge = await session.requestLoginCode(phone);
      final code = challenge.valueOrNull?.code;
      if (code != null) await session.verifyLoginCode(phone: phone, code: code);
      await settle(tester, 20);
      // As the tapped sign-in does: deliver to the account's saved address.
      if (session.addresses.isNotEmpty) {
        await session.selectAddress(session.addresses.first.id);
        await settle(tester, 20);
      }
      say('Signed in through the app session instead (AUTOMATION)');
    }

    // ---- Placing the order --------------------------------------------
    String? orderId;
    await step('place-order', () async {
      bool placing() => find.textContaining('Placing your order').evaluate().isNotEmpty;
      bool placed() => find.byType(LiveTrackingScreen).evaluate().isNotEmpty || find.text('Order placed').evaluate().isNotEmpty;
      await waitFor(tester, () => placing() || placed(), tries: 16);
      if (!placing() && !placed()) {
        // Back on checkout, now with the account's address and its price.
        await toTop(tester);
        await shot(tester, 'checkout-signed-in');
        await chooseCash();
        for (var i = 0; i < 4 && !placing() && !placed(); i++) {
          await tapKey(tester, 'checkout-confirm', wait: 4);
          await waitFor(tester, () => placing() || placed(), tries: 12);
        }
      }
      if (placing()) await capture(tester, 'placing-your-order');
      await waitFor(tester, () => find.text('Order placed').evaluate().isNotEmpty || find.byType(LiveTrackingScreen).evaluate().isNotEmpty,
          tries: 60);
      if (find.text('Order placed').evaluate().isNotEmpty) await capture(tester, 'order-placed');
      await waitFor(tester, () => find.byType(LiveTrackingScreen).evaluate().isNotEmpty, tries: 60);
      if (find.byType(LiveTrackingScreen).evaluate().isEmpty) throw StateError('tracking never opened');
      orderId = tester.widget<LiveTrackingScreen>(find.byType(LiveTrackingScreen).first).orderId;
      if (orderId == null) {
        await services.orders.load();
        orderId = services.orders.orders.where((o) => o.status == 'placed').firstOrNull?.id;
      }
      await waitFor(tester, () => statusOnScreen(tester).isNotEmpty, tries: 40);
      await settle(tester, 12);
      await shot(tester, 'waiting-for-the-restaurant');
      await scrolledShot(tester, 'order-details');
      await toTop(tester);
      say('Order placed; tracking says "${statusOnScreen(tester)}"');
    });
    if (orderId == null) {
      problems.add('no order to follow; the journey stops here');
      _report(log, problems, n);
      FlutterError.onError = previousOnError;
      return;
    }
    final id = orderId!;

    // ---- The restaurant accepts and cooks (BACKEND CONTROL) -------------
    String? owner;
    Future<void> kitchen(String stage) async {
      owner ??= await login('owner@burgerlab.test');
      var r = await call('POST', '/owner/orders/$id/stage', body: {'to_status': stage}, token: owner);
      if (r['status'] != 200) {
        owner = await login('owner@shawarmama.test');
        r = await call('POST', '/owner/orders/$id/stage', body: {'to_status': stage}, token: owner);
      }
      if (r['status'] != 200) {
        // A branch can accept by itself (AcceptOrderAutomatically): an order
        // already at or past this stage is fine.
        const order = ['placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up', 'delivered'];
        await services.orders.load();
        final now = services.orders.orders.where((o) => o.id == id).firstOrNull?.status ?? '';
        if (order.indexOf(now) >= order.indexOf(stage)) {
          say('The order was already "$now" when the restaurant would set "$stage"');
          return;
        }
        throw StateError('the kitchen could not move the order to $stage: $r');
      }
      say('Restaurant set the order to "$stage" (BACKEND CONTROL, owner API)');
    }

    for (final (stage, name) in [('accepted', 'restaurant-accepted'), ('preparing', 'being-prepared')]) {
      await step(name, () async {
        final before = statusOnScreen(tester);
        await kitchen(stage);
        await trackingShot(tester, name, before, orderId: id);
      });
    }

    // ---- A driver comes online near the restaurant (BACKEND CONTROL) ----
    String? driver;
    await step('driver-online', () async {
      driver = await login('+243900000001');
      await call('POST', '/driver/availability', body: {'availability': 'online'}, token: driver);
      await call('POST', '/driver/location', body: {'lat': -4.3167, 'lng': 15.3000, 'accuracy_m': 8}, token: driver);
      say('Demo driver online in Gombe (BACKEND CONTROL, driver API)');
    });

    await step('ready', () async {
      final before = statusOnScreen(tester);
      await kitchen('ready');
      await trackingShot(tester, 'ready-waiting-for-a-driver', before, orderId: id);
    });

    // ---- Dispatch and the driver's trip (BACKEND CONTROL) ---------------
    String? deliveryId;
    await step('driver-assigned', () async {
      if (driver == null) throw StateError('no driver');
      final before = statusOnScreen(tester);
      var offers = ((await call('GET', '/driver/offers', token: driver))['data'] as List?) ?? const [];
      if (offers.isEmpty) {
        final admin = await login('admin@tastylife.test');
        final d = await call('POST', '/admin/demo/dispatch/$id', token: admin);
        say('Dispatch offered the order to the driver (BACKEND CONTROL, HTTP ${d['status']})');
        offers = ((await call('GET', '/driver/offers', token: driver))['data'] as List?) ?? const [];
      }
      if (offers.isEmpty) throw StateError('no offer reached the driver');
      final accepted = await call('POST', '/driver/offers/${(offers.first as Map)['id']}/accept', token: driver);
      if (accepted['status'] != 200) throw StateError('the driver could not accept: $accepted');
      final current = await call('GET', '/driver/delivery/current', token: driver);
      deliveryId = (((current['data'] as Map)['delivery'] as Map)['id']) as String;
      say('Driver accepted the delivery (BACKEND CONTROL, driver API)');
      // Past "Finding a driver": the driver's name and vehicle are shown.
      await trackingShot(tester, 'driver-assigned', before,
          orderId: id, until: () => find.byKey(const Key('tracking-driver')).evaluate().isNotEmpty);
      await scrolledShot(tester, 'driver-assigned-details');
      await toTop(tester);
    });

    Future<void> drive(String stage, String name, {double? lat, double? lng}) async {
      await step(name, () async {
        if (deliveryId == null) throw StateError('no delivery');
        final before = statusOnScreen(tester);
        if (lat != null && lng != null) {
          await call('POST', '/driver/location', body: {'lat': lat, 'lng': lng, 'accuracy_m': 8}, token: driver);
        }
        final r = await call('POST', '/driver/delivery/$deliveryId/advance', body: {'to_stage': stage}, token: driver);
        if (r['status'] != 200) throw StateError('the driver could not move to $stage: $r');
        say('Driver: "$stage" (BACKEND CONTROL, driver API)');
        await trackingShot(tester, name, before, orderId: id);
      });
    }

    await drive('toRestaurant', 'driver-going-to-the-restaurant');
    await drive('atRestaurant', 'driver-at-the-restaurant');
    await drive('pickedUp', 'order-picked-up');
    await drive('toCustomer', 'on-the-way', lat: -4.3120, lng: 15.3050);
    await step('on-the-way-details', () async {
      await scrolledShot(tester, 'on-the-way-details');
      await toTop(tester);
    });
    await drive('arrived', 'driver-at-your-door', lat: -4.3100, lng: 15.3070);

    // ---- The handover code, shown by the customer ---------------------
    String? handover;
    await step('handover-code', () async {
      final show = find.byKey(const Key('tracking-handover-issue'));
      final code = find.byKey(const Key('tracking-handover-code'));
      if (code.evaluate().isEmpty && await scrollTo(tester, show, tries: 8)) {
        await shot(tester, 'show-my-code');
        await tapFinder(tester, show, wait: 20);
      }
      if (!await scrollTo(tester, code, tries: 8)) throw StateError('no handover code on screen');
      await settle(tester, 6);
      await shot(tester, 'handover-code');
      handover = tester.widget<SelectableText>(code.first).data;
      say('Customer showed handover code $handover');
    });
    await step('delivered', () async {
      if (deliveryId == null) throw StateError('no delivery');
      handover ??= (await session.ordering.issueHandoverCode(id)).valueOrNull?.code;
      if (handover == null) throw StateError('no handover code to give the driver');
      final before = statusOnScreen(tester);
      final r = await call('POST', '/driver/delivery/$deliveryId/handover', body: {'code': handover}, token: driver);
      if (r['status'] != 200) throw StateError('the driver could not hand over: $r');
      say('Driver entered the code; order handed over (BACKEND CONTROL, driver API)');
      await trackingShot(tester, 'delivered', before, orderId: id);
    });

    // ---- Rating it ------------------------------------------------------
    await step('rating', () async {
      await settle(tester, 20);
      await dismissPrompts(tester);
      final sheet = find.byKey(const Key('rating-prompt'));
      final card = find.byKey(const Key('order-rating'));
      if (sheet.evaluate().isEmpty && !await scrollTo(tester, card, tries: 10)) {
        throw StateError('no way to rate the order on screen');
      }
      await settle(tester, 6);
      await shot(tester, 'rate-your-order');
      for (final key in ['rate-restaurant-5', 'rate-driver-5']) {
        final star = find.byKey(Key(key));
        if (await scrollTo(tester, star, tries: 4)) await tapFinder(tester, star, wait: 6);
      }
      final comment = find.byKey(const Key('rate-comment'));
      if (await scrollTo(tester, comment, tries: 4)) {
        await tester.enterText(comment.first, 'Hot and on time. Thank you!');
        await settle(tester, 6);
        FocusManager.instance.primaryFocus?.unfocus();
        await settle(tester, 6);
      }
      await shot(tester, 'rating-filled-in');
      final send = find.byKey(const Key('rate-send'));
      if (!await scrollTo(tester, send, tries: 4)) throw StateError('no Send button for the rating');
      await tapFinder(tester, send, wait: 20);
      await shot(tester, 'rating-sent');
      say('Rated 5 and 5 with a comment');
      await dismissPrompts(tester);
    });

    // ---- Afterwards: the order in Orders, and its receipt ---------------
    await step('orders', () async {
      navigator(tester).popUntil((r) => r.isFirst);
      await settle(tester, 10);
      await dismissPrompts(tester);
      await tapFinder(tester, find.byIcon(Icons.receipt_long_outlined).last, wait: 20);
      await toTop(tester);
      await shot(tester, 'orders');
    });
    await step('receipt', () async {
      final nav = navigator(tester);
      unawaited(nav.push(MaterialPageRoute<void>(builder: (_) => OrderReceiptScreen(orderId: id))));
      await settle(tester, 30);
      await shot(tester, 'receipt');
      await scrolledShot(tester, 'receipt-more');
      nav.pop();
      await settle(tester, 10);
    });

    FlutterError.onError = previousOnError;
    _report(log, problems, n);
  }, timeout: const Timeout(Duration(minutes: 20)));
}

void _report(List<String> log, List<String> problems, int shots) {
  debugPrint('JOURNEY LOG:\n${log.join('\n')}');
  debugPrint('TOUR DONE: $shots screenshots, ${problems.length} problems');
  for (final p in problems) {
    debugPrint('TOUR PROBLEM: $p');
  }
}

/// Stands in for the system notification during the journey: nothing is
/// posted and iOS is never asked for permission.
class _QuietSurface implements LiveOrderSurface {
  @override
  Future<bool> requestPermission() async => false;

  @override
  Future<void> update({
    required String restaurantName,
    required String headline,
    required String etaWindow,
    required String driverName,
    required String driverVehicle,
    required double progress,
    required bool? onTime,
    bool alert = false,
    LiveOrderCardContent? content,
  }) async {}

  @override
  Future<void> clear() async {}
}
