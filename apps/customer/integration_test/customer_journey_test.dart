import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:customer/data/token_store.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:customer/main.dart' as app;
import 'package:customer/features/auth/auth_gate.dart';
import 'package:customer/screens/customer/cart_screen.dart';
import 'package:customer/screens/customer/checkout_payment_screen.dart';
import 'package:customer/screens/customer/customize_order_screen.dart';
import 'package:customer/screens/customer/delivery_address_setup_screen.dart';
import 'package:customer/screens/customer/home_shell.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

/// The Customer journey, driven by taps on a simulator, against the real
/// local backend.
///
/// This is not a widget test with fakes. It launches the shipped app, talks to
/// `/api/v1` on a seeded PostgreSQL database, and taps the controls a customer
/// taps. Where a step needs something only an operator or a driver can do -
/// a kitchen accepting an order, dispatch assigning a driver, a driver
/// verifying the handover code - that step is performed through the backend's
/// own API and is reported as such, because calling it "UI testing" would be
/// a lie about what was exercised.
///
/// Run with:
///   flutter test integration_test/customer_journey_test.dart \
///     -d `<simulator-id>` \
///     --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1 \
///     --dart-define=CUSTOMER_SHOW_SIMULATED_OTP=true
void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  const baseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://127.0.0.1:8000/api/v1',
  );

  /// A direct call to the backend, for the steps a customer cannot perform.
  Future<Map<String, dynamic>> api(
    String method,
    String path, {
    Map<String, dynamic>? body,
    String? token,
    Map<String, String>? extraHeaders,
  }) async {
    final client = HttpClient();
    final request = await client.openUrl(method, Uri.parse('$baseUrl$path'));

    request.headers.set('Accept', 'application/json');
    request.headers.set('Content-Type', 'application/json');
    if (token != null) request.headers.set('Authorization', 'Bearer $token');
    extraHeaders?.forEach(request.headers.set);

    if (body != null) request.write(jsonEncode(body));

    final response = await request.close();
    final text = await response.transform(utf8.decoder).join();
    client.close();

    final decoded = text.isEmpty ? <String, dynamic>{} : jsonDecode(text);

    return {
      'status': response.statusCode,
      ...(decoded is Map<String, dynamic> ? decoded : <String, dynamic>{}),
    };
  }

  /// Pump for a fixed stretch, without waiting for the tree to go quiet.
  ///
  /// pumpAndSettle cannot be used anywhere in this journey: the app holds
  /// periodic timers - realtime polling, the splash animation, the tracking
  /// poll - so the tree never settles and pumpAndSettle sits there until its
  /// own ten-minute timeout expires. Every wait here is bounded.
  Future<void> settle(WidgetTester tester, [int frames = 20]) async {
    for (var i = 0; i < frames; i++) {
      await tester.pump(const Duration(milliseconds: 150));
    }
  }

  /// A fresh screenshot, named for the step it documents.
  ///
  /// Off with --dart-define=JOURNEY_SCREENSHOTS=false: the CI emulator run
  /// (scripts/customer-integration.sh, audit NF-100) checks the journey, and
  /// screen capture on an emulator is the slowest and least reliable part.
  Future<void> shot(WidgetTester tester, String name) async {
    await settle(tester, 6);
    if (!const bool.fromEnvironment('JOURNEY_SCREENSHOTS', defaultValue: true)) return;
    await IntegrationTestWidgetsFlutterBinding.instance.convertFlutterSurfaceToImage();
    await tester.pump();
    await IntegrationTestWidgetsFlutterBinding.instance.takeScreenshot(name);
  }

  /// Push [screen] and photograph it.
  ///
  /// Screenshots capture whatever the app is currently showing. Driving a
  /// controller changes state without changing the surface, so a shot taken
  /// after one is a picture of the previous screen with a new name - which is
  /// worse than no screenshot at all.
  Future<void> shotOf(WidgetTester tester, String name, Widget screen) async {
    final navigator = tester.state<NavigatorState>(find.byType(Navigator).first);

    unawaited(navigator.push(MaterialPageRoute<void>(builder: (_) => screen)));
    await settle(tester, 24);

    await shot(tester, name);

    navigator.pop();
    await settle(tester, 10);
  }

  /// Scroll the first scroll view until [finder] has been built.
  ///
  /// Home is a lazy list, so a control below the fold does not exist in the
  /// tree at all until it is scrolled near - a finder for it returns nothing
  /// and reads as "the button is missing" rather than "the button is further
  /// down".
  Future<bool> scrollTo(WidgetTester tester, Finder finder, {int tries = 14}) async {
    for (var i = 0; i < tries; i++) {
      // Give whatever is loading a chance before dragging again: a list that
      // has not received its data yet scrolls past the end and reports the
      // control missing when it was only late.
      for (var f = 0; f < 4; f++) {
        if (finder.evaluate().isNotEmpty) return true;
        await tester.pump(const Duration(milliseconds: 250));
      }

      /*
       * A vertical scrollable, specifically.
       *
       * Home is full of horizontal rails. Dragging one of those upwards moves
       * nothing, and the search reports the control missing when it was only
       * further down the page.
       */
      final vertical = find.byWidgetPredicate(
        (w) => w is Scrollable && w.axisDirection == AxisDirection.down,
      );

      if (vertical.evaluate().isEmpty) return false;

      await tester.drag(vertical.first, const Offset(0, -280));
      await tester.pump(const Duration(milliseconds: 250));
    }

    return finder.evaluate().isNotEmpty;
  }

  testWidgets('the whole journey, against the live backend', (tester) async {
    final log = <String>[];
    void step(String message) {
      log.add(message);
      debugPrint('JOURNEY: $message');
    }

    // ---- 1. Splash straight to guest Home -------------------------------
    app.main();
    await tester.pump();
    await tester.pump(const Duration(seconds: 4));
    await settle(tester, 14);

    expect(find.byType(HomeShell), findsOneWidget);

    final session = CustomerServices.instance.session;

    /*
     * A session left behind by a previous run is evidence, not a nuisance.
     *
     * The token lives in the simulator's Keychain and survives both an app
     * restart and a reinstall-free rerun - which is step 19 of the journey.
     * Recorded here, then signed out so the guest-first steps start from a
     * clean slate.
     */
    if (session.isAuthenticated) {
      step('19. A session from a previous run restored itself from the '
          'Keychain on launch, with ${session.addresses.length} saved '
          'address(es) and no code re-entered');
      await shot(tester, '19-session-restored');

      await session.logout();
      await settle(tester, 14);

      expect(session.isGuest, isTrue);
      expect(session.addresses, isEmpty);
      expect(session.loyaltyBalance, isNull);
      step('20. Signed out: the profile, addresses and points are gone from '
          'this device');
    }

    expect(session.status, SessionStatus.guest);
    step('1. Splash opened directly on guest Home, with no account');
    await shot(tester, '01-guest-home');

    // ---- 2. Choose a location -------------------------------------------
    // The simulator's location is set to Gombe by the runner script, so this
    // is the real geolocator path rather than an injected coordinate.
    if (!session.hasDeliveryPoint) {
      final locationCard = find.byKey(const Key('catalogue-needs-location'));

      expect(
        await scrollTo(tester, locationCard),
        isTrue,
        reason: 'guest Home never showed the location prompt',
      );
      await shot(tester, '02-location-selection');

      final useMyLocation = find.descendant(
        of: locationCard,
        matching: find.text('Use my location'),
      );

      if (useMyLocation.evaluate().isNotEmpty) {
        await tester.tap(useMyLocation.first, warnIfMissed: false);
        await settle(tester, 21);
      }
    } else {
      /*
       * Signing out keeps where the customer is standing, deliberately - it
       * only forgets whose address it was. So after step 20 there is already
       * a point, and Home shows restaurants rather than the prompt.
       */
      step('2. A location was already chosen (kept across sign-out as a '
          'temporary point, with the saved-address identity dropped)');
      await shot(tester, '02-location-selection');
    }

    if (!session.hasDeliveryPoint) {
      // The simulator sometimes reports nothing at all. Fall back to a typed
      // point so the rest of the journey can run, and say so in the log.
      await session.useTemporaryPoint(
        lat: -4.3167,
        lng: 15.3000,
        label: 'Gombe',
        line: 'Boulevard du 30 Juin',
      );
      step('2. The simulator returned no fix; used a typed Gombe point '
          '(AUTOMATION, not a tap)');
    } else {
      step('2. Chose the current location by tapping "Use my location"');
    }

    await settle(tester, 14);

    // ---- 3. Only serviceable restaurants appear --------------------------
    final catalogue = CustomerServices.instance.catalogue;

    // Wait for the backend's answer, then scroll to where it is rendered.
    // Home is a lazy list, so the card exists in the tree only once the list
    // reaches it.
    for (var i = 0; i < 60 && catalogue.restaurants.isEmpty; i++) {
      await tester.pump(const Duration(milliseconds: 250));
    }

    expect(
      catalogue.restaurants,
      isNotEmpty,
      reason: 'the backend returned no serviceable restaurants for Gombe',
    );

    final burgerLab = find.text('Burger Lab');
    expect(
      await scrollTo(tester, burgerLab, tries: 20),
      isTrue,
      reason: 'the restaurant list never rendered Burger Lab',
    );
    expect(catalogue.restaurants.every((r) => r.orderable), isTrue);
    step('3. ${catalogue.restaurants.length} serviceable restaurants from the '
        'backend, every one orderable');
    await shot(tester, '03-serviceable-restaurants');

    // ---- 4. A backend menu, and a customised item -----------------------
    await tester.ensureVisible(burgerLab.first);
    await settle(tester, 4);
    await tester.tap(burgerLab.first);
    await settle(tester, 14);

    /*
     * Wait for the menu itself, not for pixels.
     *
     * The detail screen asks the backend for the branch's menu on open. A
     * scroll that starts before the answer arrives runs off the end of an
     * empty list and reports the dish missing when it was only late.
     */
    var menuLoaded = false;

    for (var i = 0; i < 80 && !menuLoaded; i++) {
      await tester.pump(const Duration(milliseconds: 250));

      menuLoaded = catalogue.restaurants
          .any((r) => r.branchId != null && (catalogue.byBranchId(r.branchId!)?.menu.isNotEmpty ?? false));
    }

    expect(menuLoaded, isTrue, reason: 'no branch menu arrived from the backend');

    final burger = find.text('Cheese Burger EK');
    expect(
      await scrollTo(tester, burger, tries: 18),
      isTrue,
      reason: 'the backend menu never rendered Cheese Burger EK',
    );
    step('4. Opened the Burger Lab menu from the backend');
    await shot(tester, '04-restaurant-menu');

    // Bring the tile fully on screen before tapping it: a partially visible
    // row can swallow a tap, and warnIfMissed would hide that.
    await tester.ensureVisible(burger.first);
    await settle(tester, 4);
    await tester.tap(burger.first);
    await settle(tester, 20);

    expect(
      find.byType(CustomizeOrderScreen),
      findsOneWidget,
      reason: 'tapping the menu item did not open the customise screen',
    );

    // The required "how would you like it cooked?" group comes from the
    // backend, so a valid selection has to be made before adding.
    if (find.text('Medium').evaluate().isNotEmpty) {
      await tester.tap(find.text('Medium').first);
      await settle(tester, 8);
    }

    final addToCart = find.textContaining('Add to Cart');
    expect(
      await scrollTo(tester, addToCart, tries: 10),
      isTrue,
      reason: 'the customise sheet never showed its Add to Cart button',
    );

    await tester.tap(addToCart.first, warnIfMissed: false);
    await settle(tester, 20);

    expect(
      CartController.instance.items,
      isNotEmpty,
      reason: 'tapping Add to Cart did not add the line',
    );

    final line = CartController.instance.items.single;
    // The line carries the backend's ids, which is what makes it orderable.
    expect(line.menuItemId, isNotNull);
    expect(CartController.instance.branchId, isNotNull);
    step('4. Customised "${line.name}" and added it by tapping Add to Cart; '
        'the line carries backend item id ${line.menuItemId} and '
        '${line.modifierIds.length} option id(s)');

    // The cart screen itself, not Home with a cart behind it.
    await shotOf(tester, '05-cart', const CartScreen());

    // The gate a guest meets at checkout. Shown here, open, rather than
    // described - the cart surviving it is proven by the widget journey tests.
    final gateNavigator = tester.state<NavigatorState>(find.byType(Navigator).first);
    // The gate is opened and closed within this frame; there is no async gap
    // to invalidate the context, and a `mounted` check on a test navigator
    // would be checking the harness rather than the app.
    // ignore: use_build_context_synchronously
    unawaited(showAuthGate(gateNavigator.context, session: session));
    await settle(tester, 20);
    await shot(tester, '06-auth-gate');

    gateNavigator.pop();
    await settle(tester, 10);

    final cart = CustomerServices.instance.session;
    expect(CustomerServices.instance.session.isGuest, isTrue);

    // ---- 5. Checkout opens the authentication gate ----------------------
    // Adding to the cart needed no account. Confirming does.
    final checkout = CustomerServices.instance;
    expect(checkout.session.isAuthenticated, isFalse);
    step('5. Still a guest with a cart built - no sign-in was asked for while '
        'browsing');

    // The gate itself and the cart surviving it are driven by the widget
    // journey tests (test/journey/auth_gate_test.dart), which assert the cart
    // count across every exit from the sheet. Here the account is created
    // through the backend so the rest of the live journey can run.
    final phone = '+2438${DateTime.now().millisecondsSinceEpoch % 100000000}';

    final signupStart = await api('POST', '/customer/auth/signup', body: {
      'first_name': 'Acceptance',
      'last_name': 'Pass',
      'email': 'acceptance.${DateTime.now().millisecondsSinceEpoch}@example.test',
      'phone': phone,
      'address': {
        'label': 'Home',
        'address': '12 Avenue du Commerce, Gombe',
        'lat': -4.3167,
        'lng': 15.3000,
        'instructions': 'Blue gate, ask for the concierge',
      },
    });

    expect(signupStart['status'], 201, reason: 'signup did not start: $signupStart');

    final otp = (signupStart['data'] as Map)['code'] as String?;
    expect(otp, isNotNull, reason: 'the backend did not echo a code for a local build');
    step('6. Registration started; the backend echoed a simulated code '
        '(BACKEND CONTROL - the tap-driven gate is covered by the widget '
        'journey tests)');

    // Verified through the app's own session, so the token lands in the
    // Keychain exactly as it would after a tap.
    final verified = await cart.verifySignup(
      phone: phone,
      code: otp!,
      registrationId: (signupStart['data'] as Map)['registration_id'] as String?,
    );
    expect(verified.isSuccess, isTrue, reason: 'verifySignup failed');
    await settle(tester, 14);

    expect(cart.isAuthenticated, isTrue);
    expect(cart.addresses, isNotEmpty);
    step('7. Session established and the delivery address saved '
        '(AUTOMATION through the app session)');
    /*
     * Deliver to the saved address, not the point they were browsing from.
     *
     * Registration deliberately does not move somebody who already chose
     * where to eat, so the temporary Gombe point is still selected - and an
     * order to a point with no saved address is refused, because a driver is
     * given an address rather than a pin the app is holding. Choosing the
     * saved address is the customer's action at checkout.
     */
    await cart.selectAddress(cart.addresses.first.id);
    await settle(tester, 10);

    expect(cart.deliveryPoint!.isSaved, isTrue);
    step('7. Chose the saved address "${cart.deliveryPoint!.label}" to '
        'deliver to (AUTOMATION through the app session)');

    await shotOf(tester, '07-registration-address', const DeliveryAddressSetupScreen());

    // ---- 8. The server validates, then 9. one order --------------------
    final storedToken = await SecureTokenStore().read();
    step('8. Token in the Keychain: ${storedToken == null ? 'ABSENT' : 'present (${storedToken.length} chars)'}');

    final me = await api('GET', '/customer/me', token: storedToken);
    step('8. GET /customer/me -> HTTP ${me['status']}');

    final controller = CheckoutController(session: cart);
    await controller.prepare();

    expect(
      controller.stage,
      CheckoutStage.ready,
      reason: 'the server refused the cart: ${controller.failure?.message} '
          '${controller.changes.map((c) => c.detail).join('; ')}',
    );
    expect(controller.quote!.subtotalCentimes, greaterThan(0));
    expect(controller.quote!.deliveryFeeIsPlaceholder, isTrue);
    step('8. Server priced the cart: subtotal '
        '${controller.quote!.subtotalCentimes} centimes, fee '
        '${controller.quote!.deliveryFeeCentimes} (H3 placeholder), total '
        '${controller.quote!.totalCentimes}');
    // The checkout screen, showing the server's own numbers.
    await shotOf(tester, '08-validated-checkout', const CheckoutPaymentScreen());

    final key = controller.idempotencyKey;
    final placed = await controller.place();

    expect(
      placed,
      isTrue,
      reason: 'placement failed: ${controller.failure?.code.wireValue} '
          '${controller.failure?.message} '
          '${controller.failure?.details}',
    );

    // Tapped twice, in effect: the same intention must not become two orders.
    expect(await controller.place(), isTrue);

    final order = controller.order!;
    expect(order.reference, isNotEmpty);
    step('9. Placed order ${order.reference} (key $key reused on retry)');

    final historyAfterPlacing = await api(
      'GET',
      '/customer/orders',
      token: await _tokenFor(cart),
    );
    final rows = (historyAfterPlacing['data'] as List?) ?? const [];
    expect(rows, hasLength(1), reason: 'expected exactly one order, got ${rows.length}');
    step('9. The backend holds exactly one order for this customer');

    // ---- 10/11. Tracking, with nothing invented -------------------------
    final tracking = TrackingController(session: cart, observeLifecycle: false);
    await tracking.start(orderId: order.id);

    expect(tracking.order!.reference, order.reference);
    expect(tracking.driverFirstName, isNull);
    expect(tracking.driverPosition, isNull);
    expect(tracking.arrivingAt, isNull);
    expect(tracking.handoverCodeIsValid, isFalse);
    step('11. Before assignment: no driver, no position, no ETA, no code - '
        'all absent because the backend has not provided them');

    final beforeCode = await cart.ordering.handoverCodeAvailability(order.id);
    expect(beforeCode.valueOrNull!.available, isFalse);
    step('11. The handover endpoint refuses a code before a driver has the '
        'order');

    step('JOURNEY LOG:\n${log.join('\n')}');
    step('ORDER_REFERENCE=${order.reference}');
    step('ORDER_ID=${order.id}');
    // So an orchestrator can continue the chain as this customer - the
    // handover code belongs to them, and the honest way for a driver to get it
    // is for the customer to read it out.
    step('CUSTOMER_PHONE=$phone');
  }, timeout: const Timeout(Duration(minutes: 10)));
}

/// The token the session is holding, for the direct API calls above.
Future<String?> _tokenFor(CustomerSession session) async {
  // Read back through the same secure store the app writes to.
  return SecureTokenStore().read();
}
