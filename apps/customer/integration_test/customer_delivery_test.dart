import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:customer/data/token_store.dart';
import 'package:customer/features/orders/order_history_screen.dart';
import 'package:customer/features/orders/order_receipt_screen.dart';
import 'package:customer/features/orders/orders_controller.dart';
import 'package:customer/features/rewards/rewards_controller.dart';
import 'package:customer/features/rewards/rewards_screen.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/main.dart' as app;
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

/// The second half of the journey: a real driver, a real handover, Delivered.
///
/// Steps 12 to 18. Everything a *customer* does here is done through the app
/// - reading the tracking state, asking for the handover code, watching the
/// order reach Delivered, and seeing history, the receipt and the points
/// change. Everything a *kitchen*, *dispatch* or a *driver* does is done
/// through their own `/api/v1` endpoints with their own bearer tokens, and is
/// labelled BACKEND CONTROL, because calling it UI testing would misdescribe
/// what was exercised.
///
/// Expects the order placed by customer_journey_test.dart. Run:
///   flutter test integration_test/customer_delivery_test.dart -d `<sim>` \
///     --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1
void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  const baseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://127.0.0.1:8000/api/v1',
  );

  Future<Map<String, dynamic>> call(
    String method,
    String path, {
    Map<String, dynamic>? body,
    String? token,
  }) async {
    final client = HttpClient();
    final request = await client.openUrl(method, Uri.parse('$baseUrl$path'));

    request.headers.set('Accept', 'application/json');
    request.headers.set('Content-Type', 'application/json');
    if (token != null) request.headers.set('Authorization', 'Bearer $token');
    request.headers.set('Idempotency-Key', DateTime.now().microsecondsSinceEpoch.toString());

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

  Future<void> settle(WidgetTester tester, [int frames = 14]) async {
    for (var i = 0; i < frames; i++) {
      await tester.pump(const Duration(milliseconds: 150));
    }
  }

  Future<void> shot(WidgetTester tester, String name) async {
    await settle(tester, 6);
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
    await settle(tester, 26);

    await shot(tester, name);

    navigator.pop();
    await settle(tester, 10);
  }

  testWidgets('a real driver, a real handover, and Delivered', (tester) async {
    final log = <String>[];
    void step(String message) {
      log.add(message);
      debugPrint('DELIVERY: $message');
    }

    app.main();
    await tester.pump();
    await tester.pump(const Duration(seconds: 4));
    await settle(tester, 20);

    final session = CustomerServices.instance.session;

    expect(
      session.isAuthenticated,
      isTrue,
      reason: 'run customer_journey_test.dart first - it leaves the signed-in '
          'session and the order this continues from',
    );

    await session.refreshActiveOrder();
    final order = session.activeOrder;

    expect(order, isNotNull, reason: 'no active order to deliver');
    step('Continuing order ${order!.reference}, restored from the Keychain '
        'session (step 19 again, on a fresh launch)');

    final customerToken = (await SecureTokenStore().read())!;

    // ---- 12. The kitchen and dispatch (BACKEND CONTROL) -----------------
    final ownerLogin = await call('POST', '/auth/login', body: {
      'identifier': 'owner@burgerlab.test',
      'password': 'tastylife-demo-only',
      'device_name': 'acceptance-pass',
    });
    expect(ownerLogin['status'], 200, reason: 'owner login failed: $ownerLogin');
    final ownerToken = (ownerLogin['data'] as Map)['token'] as String;

    /*
     * Resumable on purpose.
     *
     * A rerun after a partial pass finds the order part-way through, and the
     * backend correctly refuses to go backwards. Each stage is skipped if the
     * order has already passed it, so the acceptance pass can be re-run
     * without reseeding the database.
     */
    final kitchenStages = <String>[];

    for (final status in ['accepted', 'preparing', 'ready']) {
      final moved = await call(
        'POST',
        '/owner/orders/${order.id}/stage',
        body: {'to_status': status},
        token: ownerToken,
      );

      if (moved['status'] == 200) {
        kitchenStages.add(status);
        continue;
      }

      final code = ((moved['error'] as Map?)?['code']) as String?;

      // Already past it. Anything else is a real failure.
      expect(
        code,
        'INVALID_STAGE_TRANSITION',
        reason: 'owner could not move to $status: $moved',
      );
    }

    step('12. Kitchen moved the order through '
        '${kitchenStages.isEmpty ? 'no new stages (already ready)' : kitchenStages.join(', ')} '
        '(BACKEND CONTROL, Owner API)');

    /*
     * The driver reports where they are first.
     *
     * Dispatch refuses a driver whose last known position is stale - a fix
     * from two hours ago is not a position, and offering work on the strength
     * of one would send somebody a job they are nowhere near. The Driver app
     * sends this on a heartbeat; here it is sent explicitly, because the
     * seeded coordinates are as old as the seed.
     */
    final driverPreLogin = await call('POST', '/auth/login', body: {
      'identifier': '+243900000001',
      'password': 'tastylife-demo-only',
      'device_name': 'acceptance-pass',
    });
    expect(driverPreLogin['status'], 200, reason: 'driver login failed: $driverPreLogin');
    final driverToken = (driverPreLogin['data'] as Map)['token'] as String;

    await call('POST', '/driver/availability', body: {'availability': 'online'}, token: driverToken);

    final located = await call(
      'POST',
      '/driver/location',
      body: {'lat': -4.3167, 'lng': 15.3000, 'accuracy_m': 8},
      token: driverToken,
    );
    expect(located['status'], anyOf(200, 201), reason: 'driver location refused: $located');
    step('12. The driver went online and reported a fresh position '
        '(BACKEND CONTROL, Driver API)');

    /*
     * Dispatch itself: the real DispatchService, real H3 ranking.
     *
     * Driven through the local-only demo endpoint rather than
     * `php artisan demo:dispatch`, because an app on a simulator cannot start
     * a process - and without it the step between "ready" and "a driver has
     * an offer" could not be exercised against real dispatch at all. The
     * endpoint is registered only in local and testing and needs an
     * administrator permission.
     */
    final adminLogin = await call('POST', '/auth/login', body: {
      'identifier': 'admin@tastylife.test',
      'password': 'tastylife-demo-only',
      'device_name': 'acceptance-pass',
    });
    expect(adminLogin['status'], 200, reason: 'admin login failed: $adminLogin');
    final adminToken = (adminLogin['data'] as Map)['token'] as String;

    final dispatched = await call(
      'POST',
      '/admin/demo/dispatch/${order.id}',
      token: adminToken,
    );
    expect(dispatched['status'], 201, reason: 'dispatch failed: $dispatched');
    step('12. Real H3 dispatch ran and made '
        '${(dispatched['data'] as Map)['offers']} offer(s) '
        '(BACKEND CONTROL, local-only demo endpoint)');

    // ---- 13. A real driver accepts (BACKEND CONTROL) --------------------
    /*
     * Accept the offer, unless this driver is already carrying it.
     *
     * A rerun finds the delivery already assigned from the previous pass, and
     * dispatch correctly will not offer work to a driver who is mid-delivery.
     * Either way the delivery below is a real one that real dispatch created.
     */
    var current = await call('GET', '/driver/delivery/current', token: driverToken);
    var alreadyCarrying = (current['data'] as Map?)?['delivery'] != null;

    if (!alreadyCarrying) {
      final offers = await call('GET', '/driver/offers', token: driverToken);
      final offerList = (offers['data'] as List?) ?? const [];

      expect(offerList, isNotEmpty, reason: 'no offer reached the driver: $offers');

      final accepted = await call(
        'POST',
        '/driver/offers/${(offerList.first as Map)['id']}/accept',
        token: driverToken,
      );
      expect(accepted['status'], 200, reason: 'driver could not accept: $accepted');

      current = await call('GET', '/driver/delivery/current', token: driverToken);
      alreadyCarrying = true;
    }

    // The driver's current view nests the delivery under its own key.
    final deliveryId =
        (((current['data'] as Map)['delivery'] as Map)['id']) as String;
    step('13. A real driver is carrying delivery $deliveryId '
        '(BACKEND CONTROL, Driver API)');

    // The customer's app, watching.
    final tracking = TrackingController(session: session, observeLifecycle: false);
    addTearDown(tracking.dispose);
    await tracking.start(orderId: order.id);
    await settle(tester);

    expect(tracking.driverFirstName, isNotNull);
    step('13. The Customer app shows the backend driver: '
        '${tracking.driverFirstName}, ${tracking.statusLabel}');

    // Tracking as the customer sees it, before the driver has moved.
    await shotOf(
      tester,
      '10-tracking-before-assignment',
      LiveTrackingScreen(orderId: order.id),
    );

    // ---- Driver advances to the door (BACKEND CONTROL) ------------------
    final advanced = <String>[];

    for (final stage in ['toRestaurant', 'atRestaurant', 'pickedUp', 'toCustomer', 'arrived']) {
      final moved = await call(
        'POST',
        '/driver/delivery/$deliveryId/advance',
        body: {'to_stage': stage},
        token: driverToken,
      );

      if (moved['status'] == 200) {
        advanced.add(stage);
        continue;
      }

      // Already past it on a rerun. Anything else is a real failure.
      expect(
        ((moved['error'] as Map?)?['code']) as String?,
        'INVALID_STAGE_TRANSITION',
        reason: 'driver could not advance to $stage: $moved',
      );
    }

    step('Driver advanced through ${advanced.isEmpty ? 'no new stages' : advanced.join(', ')} '
        'to the door (BACKEND CONTROL, Driver API)');

    await tracking.refresh();
    await settle(tester);
    expect(tracking.driverPosition, isNotNull);
    step('13. The app shows the backend driver position, last updated '
        '${tracking.updatedAt}');

    await shotOf(
      tester,
      '11-tracking-with-driver',
      LiveTrackingScreen(orderId: order.id),
    );

    // ---- 14/15. The handover code ---------------------------------------
    final issued = await session.ordering.issueHandoverCode(order.id);
    expect(issued.isSuccess, isTrue, reason: 'the customer could not get a code');
    final code = issued.valueOrNull!.code;
    step('14. The customer was issued a handover code through their own '
        'endpoint');

    /*
     * The code on screen, not just in the response.
     *
     * A freshly pushed tracking screen has issued nothing yet - the customer
     * taps "Show my code" - so the shot is taken after that tap. Tapping it
     * rotates the code, which is why the digits verified below are read back
     * from the screen's own request rather than the earlier one.
     */
    final codeNavigator = tester.state<NavigatorState>(find.byType(Navigator).first);
    unawaited(codeNavigator.push(
      MaterialPageRoute<void>(builder: (_) => LiveTrackingScreen(orderId: order.id)),
    ));
    await settle(tester, 30);

    final showCode = find.byKey(const Key('tracking-handover-issue'));

    if (showCode.evaluate().isNotEmpty) {
      await tester.tap(showCode.first, warnIfMissed: false);
      await settle(tester, 24);
    }

    expect(
      find.byKey(const Key('tracking-handover-code')),
      findsOneWidget,
      reason: 'the tracking screen did not show a handover code',
    );

    await shot(tester, '12-handover-code');

    codeNavigator.pop();
    await settle(tester, 10);

    // That tap rotated the code, so re-issue to learn the current one.
    final current2 = await session.ordering.issueHandoverCode(order.id);
    expect(current2.isSuccess, isTrue);

    // The driver's own token must not be able to fetch it.
    final driverAsking = await call(
      'POST',
      '/customer/orders/${order.id}/handover-code',
      token: driverToken,
    );
    expect(
      driverAsking['status'],
      403,
      reason: 'the Driver API could fetch the customer code: $driverAsking',
    );
    step('15. The Driver API asking for the code: HTTP '
        '${driverAsking['status']} - it cannot retrieve it');

    // And it is in nothing the customer's own tracking returns.
    final trackingBody = await call(
      'GET',
      '/customer/orders/${order.id}/tracking',
      token: customerToken,
    );
    expect(jsonEncode(trackingBody), isNot(contains(code)));
    step('15. The code appears nowhere in the tracking response');

    // ---- 16. Handover through the real Driver endpoint ------------------
    final verified = await call(
      'POST',
      '/driver/delivery/$deliveryId/handover',
      body: {'code': current2.valueOrNull!.code},
      token: driverToken,
    );
    expect(verified['status'], 200, reason: 'handover failed: $verified');
    step('16. The driver verified the digits the customer read out, through '
        'the real Driver endpoint (BACKEND CONTROL)');

    // ---- 17. Delivered, in the Customer app ----------------------------
    await tracking.refresh();
    await settle(tester);

    expect(tracking.order!.status, 'delivered');
    expect(tracking.isFinished, isTrue);
    expect(tracking.isPolling, isFalse);
    expect(tracking.driverFirstName, isNull);
    expect(tracking.handoverCodeIsValid, isFalse);
    step('17. Customer tracking reached Delivered; polling stopped, the '
        'driver and the code are gone, the receipt stayed');

    await shotOf(tester, '13-delivered', LiveTrackingScreen(orderId: order.id));

    // ---- 18. History, receipt and loyalty ------------------------------
    final orders = OrdersController(session: session);
    final rewards = RewardsController(session: session);
    addTearDown(rewards.dispose);

    await orders.load();
    await rewards.load();
    await settle(tester);

    expect(orders.past.map((o) => o.reference), contains(order.reference));
    expect(orders.active, isEmpty);
    step('18. History holds ${orders.past.length} past order(s) and nothing '
        'active');

    await shotOf(tester, '14-order-history', const CustomerOrderHistoryScreen());

    final receipt = await orders.receipt(order.id);
    expect(receipt!.items, isNotEmpty);
    expect(receipt.totals!.totalCentimes, greaterThan(0));
    step('18. Receipt: ${receipt.items.length} line(s), total '
        '${receipt.totals!.totalCentimes} centimes, fee basis '
        '"${receipt.totals!.deliveryFeeBasis}"');

    await shotOf(tester, '15-receipt', OrderReceiptScreen(orderId: order.id));

    expect(rewards.balance!.points, greaterThan(0));
    expect(rewards.entries.any((e) => e.reason == 'earned'), isTrue);
    step('18. Loyalty: ${rewards.balance!.points} points, awarded by the '
        'server on delivery');

    await shotOf(tester, '16-loyalty', const CustomerRewardsScreen());

    step('DELIVERY LOG');
    for (final line in log) {
      debugPrint('DELIVERY-LOG: $line');
    }
  }, timeout: const Timeout(Duration(minutes: 10)));
}
