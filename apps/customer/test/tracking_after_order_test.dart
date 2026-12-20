import 'package:customer/api/api_error.dart';
import 'package:customer/api/app_config.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/tracking/customer_map.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_after_order.dart';
import 'support/fake_backend.dart';

/// Following an order after placing it (plan T1-T7, D2, A1): the map with
/// the order on a sheet, its steps, the arrival window, help one tap away,
/// the delivered state, and a call-back while the driver can still take one.
void main() {
  late FakeBackend backend;
  late FakeCases cases;

  setUp(() async {
    backend = FakeBackend();
    await signedInSession(backend);
    cases = installCases();
  });

  tearDown(() {
    TrackingController.now = DateTime.now;
    teardownFakeBackend();
  });

  /// One order on the fake server, and tracking that agrees with it.
  CustomerOrder add({
    String status = 'preparing',
    bool active = true,
    ArrivalWindow? arrival,
    String? failure,
    String? driver,
    String stage = 'toCustomer',
  }) {
    final order = CustomerOrder(
      id: 'order-1',
      reference: 'TL-1000',
      status: status,
      isActive: active,
      totalCentimes: 1000000,
      itemCount: 1,
      restaurant: 'Burger Lab',
      branch: 'Gombe',
      placedAt: DateTime.now().subtract(const Duration(minutes: 20)),
      arrival: arrival,
      deliveryFailureMessage: failure,
      items: const [OrderLine(name: 'Cheese Burger', quantity: 1, unitPriceCentimes: 1000000, lineTotalCentimes: 1000000)],
    );
    backend.orders
      ..clear()
      ..add(order);
    backend.orderStatus = status;
    backend.trackingActive = active;
    backend.trackingDriverFirstName = driver;
    backend.deliveryStage = stage;
    return order;
  }

  Future<void> show(WidgetTester tester, {Size size = const Size(390, 1600), double text = 1}) async {
    await tester.binding.setSurfaceSize(size);
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      builder: (context, child) => MediaQuery(
        data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(text)),
        child: child!,
      ),
      home: const LiveTrackingScreen(orderId: 'order-1'),
    ));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
  }

  /// The next check, on the server's cadence.
  Future<void> nextPoll(WidgetTester tester) async {
    await tester.pump(const Duration(seconds: 6));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
  }

  /// Stops polling before the test ends.
  Future<void> leave(WidgetTester tester) async {
    await tester.pumpWidget(const SizedBox());
    await tester.pump(const Duration(seconds: 10));
  }

  testWidgets('Help is the headset over the top, and offers what fits where the order is', (tester) async {
    add(status: 'preparing');
    await show(tester);

    // The steps, with the kitchen at work, and no code before a driver has
    // the order (T6).
    expect(find.byKey(const Key('tracking-timeline')), findsOneWidget);
    expect(find.byKey(const Key('tracking-progress-1-now')), findsOneWidget);
    // HungerStation's layout: no top bar, the restaurant's photo across the
    // top (no map in tests), round back and help buttons over it.
    expect(find.byType(AppBar), findsNothing);
    expect(find.byKey(const Key('tracking-photo-header')), findsOneWidget);
    expect(find.byKey(const Key('tracking-back')), findsOneWidget);
    expect(find.byKey(const Key('tracking-time-card')), findsOneWidget);
    expect(find.byKey(const Key('tracking-handover')), findsNothing);

    await tester.tap(find.byKey(const Key('tracking-help')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 400));

    expect(find.byKey(const Key('help-sheet')), findsOneWidget);
    expect(find.byKey(const Key('help-choice-change')), findsOneWidget);
    // Twenty minutes in, before any promised time: not "late" yet.
    expect(find.byKey(const Key('help-choice-late')), findsNothing);

    await leave(tester);
  });

  testWidgets('the window, on time; moved twice, it says so and offers help (T3)', (tester) async {
    final from = DateTime.now().add(const Duration(minutes: 20));
    add(
      status: 'picked_up',
      driver: 'Papy',
      arrival: ArrivalWindow(from: from, to: from.add(const Duration(minutes: 15)), status: 'on_time'),
    );
    backend.trackingDropoffEtaAt = from;
    await show(tester);

    expect(find.byKey(const Key('tracking-window')), findsOneWidget);
    expect(find.textContaining(' – '), findsWidgets);
    expect(find.byKey(const Key('tracking-on-time')), findsOneWidget);
    expect(find.byKey(const Key('tracking-late-help')), findsNothing);

    // The estimate moves later, and the order's window with it.
    for (final minutes in [10, 20]) {
      final later = from.add(Duration(minutes: minutes));
      backend.orders[0] = CustomerOrder(
        id: 'order-1',
        reference: 'TL-1000',
        status: 'picked_up',
        isActive: true,
        totalCentimes: 1000000,
        itemCount: 1,
        arrival: ArrivalWindow(from: later, to: later.add(const Duration(minutes: 15))),
      );
      backend.trackingDropoffEtaAt = later;
      await nextPoll(tester);
    }

    expect(find.byKey(const Key('tracking-late')), findsOneWidget);
    expect(find.byKey(const Key('tracking-late-help')), findsOneWidget);

    await leave(tester);
  });

  testWidgets('once the driver has it, the code is in the driver card (T6)', (tester) async {
    add(status: 'picked_up', driver: 'Papy', stage: 'toCustomer');
    await show(tester);

    expect(find.byKey(const Key('tracking-driver')), findsOneWidget);
    // In the time card, by name, with the step line on the driver.
    expect(
      find.descendant(of: find.byKey(const Key('tracking-time-card')), matching: find.byKey(const Key('tracking-driver'))),
      findsOneWidget,
    );
    expect(find.descendant(of: find.byKey(const Key('tracking-driver')), matching: find.text('Papy')), findsOneWidget);
    expect(find.byKey(const Key('tracking-progress-2-now')), findsOneWidget);
    expect(
      find.descendant(of: find.byKey(const Key('tracking-driver')), matching: find.byKey(const Key('tracking-handover'))),
      findsOneWidget,
    );

    await leave(tester);
  });

  testWidgets('a driver still on the way to the restaurant shows no code', (tester) async {
    add(status: 'dispatched', driver: 'Papy', stage: 'toRestaurant');
    await show(tester);

    expect(find.byKey(const Key('tracking-driver')), findsOneWidget);
    expect(find.byKey(const Key('tracking-handover')), findsNothing);

    await leave(tester);
  });

  testWidgets('delivered: the tick, the time, the points, rating and "Order again" (T5, A1)', (tester) async {
    final order = add(status: 'picked_up', driver: 'Papy');
    await show(tester);

    backend.loyaltyOrderReference = order.reference;
    backend.finishOrder('delivered', awardPoints: 120);
    await nextPoll(tester);
    await tester.pump(const Duration(milliseconds: 100));

    expect(find.byKey(const Key('tracking-delivered')), findsOneWidget);
    expect(find.byKey(const Key('tracking-delivered-at')), findsOneWidget);
    expect(find.text('+120 points'), findsOneWidget);
    expect(find.byKey(const Key('order-rating')), findsOneWidget);
    expect(find.byKey(const Key('tracking-order-again')), findsOneWidget);
    // The status card still says it, and the steps are over.
    expect(tester.widget<Text>(find.byKey(const Key('tracking-status'))).data, 'Delivered');
    expect(find.byKey(const Key('tracking-timeline')), findsNothing);
    // No way to call in this build: no call-back row.
    expect(find.byKey(const Key('tracking-call-back')), findsNothing);

    await leave(tester);
  });

  testWidgets('after delivery, the driver can still be called back for a while', (tester) async {
    add(status: 'picked_up', driver: 'Papy');
    backend.trackingDriverContact = '+243 81 000 0000';
    await show(tester);

    backend.finishOrder('delivered');
    await nextPoll(tester);

    expect(find.byKey(const Key('tracking-call-back')), findsOneWidget);
    expect(find.textContaining('Papy'), findsWidgets);

    await leave(tester);
  });

  testWidgets('the call-back window is the API\'s 30 minutes after the end', (tester) async {
    add(status: 'picked_up', driver: 'Papy');
    final tracking = TrackingController(session: CustomerServices.instance.session, observeLifecycle: false);
    addTearDown(tracking.dispose);

    await tracking.start(orderId: 'order-1');
    final during = DateTime.now();
    expect(tracking.canCallDriverAt(during), isTrue);

    backend.finishOrder('delivered');
    await tracking.refresh();
    final ended = tracking.finishedAt!;

    expect(tracking.isFinished, isTrue);
    expect(tracking.canCallDriverAt(ended.add(const Duration(minutes: 29))), isTrue);
    expect(tracking.canCallDriverAt(ended.add(const Duration(minutes: 31))), isFalse);
  });

  testWidgets('a failed delivery says why, with a way to get help (D2)', (tester) async {
    add(status: 'picked_up', driver: 'Papy', failure: 'Nobody answered at the gate.');
    await show(tester);

    expect(find.byKey(const Key('tracking-delivery-failed')), findsOneWidget);
    expect(find.text('Nobody answered at the gate.'), findsOneWidget);
    // Neither in-app calls nor a masked number here: no call button.
    expect(find.byKey(const Key('tracking-failed-call')), findsNothing);

    await tester.ensureVisible(find.byKey(const Key('tracking-failed-help')));
    await tester.tap(find.byKey(const Key('tracking-failed-help')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.byKey(const Key('help-sheet')), findsOneWidget);

    await leave(tester);
  });

  testWidgets('two minutes without news: the last state stays, and a Refresh appears (T7)', (tester) async {
    add(status: 'preparing');
    await show(tester);
    expect(find.byKey(const Key('tracking-refresh')), findsNothing);

    backend.trackingFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
    await nextPoll(tester);
    expect(find.textContaining('reconnecting'), findsOneWidget);
    expect(find.byKey(const Key('tracking-refresh')), findsNothing);

    // Two minutes later, still failing.
    TrackingController.now = () => DateTime.now().add(const Duration(minutes: 3));
    await nextPoll(tester);
    expect(find.byKey(const Key('tracking-refresh')), findsOneWidget);
    expect(tester.widget<Text>(find.byKey(const Key('tracking-status'))).data, isNotEmpty);

    // Back: one tap, and it is gone.
    backend.trackingFailure = null;
    await tester.tap(find.byKey(const Key('tracking-refresh')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 100));
    expect(find.byKey(const Key('tracking-refresh')), findsNothing);

    await leave(tester);
  });

  group('with a map in the build', () {
    setUp(() {
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(
        config: const AppConfig(
          apiBaseUrl: 'https://fake.test/api/v1',
          showSimulatedOtp: true,
          developmentTools: true,
          googleMapsConfigured: true,
        ),
        session: current.session,
        engagement: cases,
      ));
    });

    testWidgets('the map fills the top and the order sits on a sheet over it (T1)', (tester) async {
      add(status: 'picked_up', driver: 'Papy');
      await show(tester, size: const Size(390, 844));

      expect(find.byKey(const Key('map-google')), findsOneWidget);
      expect(find.byKey(const Key('tracking-sheet')), findsOneWidget);
      final sheet = tester.widget<DraggableScrollableSheet>(find.byType(DraggableScrollableSheet));
      expect(sheet.initialChildSize, LiveTrackingScreen.sheetStart);
      expect(sheet.maxChildSize, 1);
      // Collected: the camera follows the driver and home.
      expect(tester.widget<CustomerMap>(find.byType(CustomerMap)).frameIds, ['driver', 'dropoff']);

      await leave(tester);
    });

    testWidgets('before pickup the camera frames the restaurant and home', (tester) async {
      add(status: 'preparing');
      await show(tester, size: const Size(390, 844));

      expect(tester.widget<CustomerMap>(find.byType(CustomerMap)).frameIds, ['pickup', 'dropoff']);

      await leave(tester);
    });

    testWidgets('at 320 px with double-size text, the sheet still lays out', (tester) async {
      add(status: 'picked_up', driver: 'Papy');
      await show(tester, size: const Size(320, 640), text: 2);

      expect(find.byKey(const Key('tracking-sheet')), findsOneWidget);
      expect(tester.takeException(), isNull);

      // Dragged to the top, everything on it can be read.
      await tester.drag(find.byKey(const Key('tracking-status')), const Offset(0, -400));
      await tester.pump(const Duration(milliseconds: 500));
      expect(tester.takeException(), isNull);

      await leave(tester);
    });
  });

  testWidgets('delivered at 320 px with double-size text lays out', (tester) async {
    final order = add(status: 'picked_up', driver: 'Papy');
    await show(tester, size: const Size(320, 640), text: 2);

    backend.loyaltyOrderReference = order.reference;
    backend.finishOrder('delivered', awardPoints: 5);
    await nextPoll(tester);

    expect(find.byKey(const Key('tracking-delivered')), findsOneWidget);
    expect(tester.takeException(), isNull);

    await leave(tester);
  });

  group('the driver pin', () {
    Widget map(List<MapMarker> markers, {required bool still}) => MaterialApp(
          home: MediaQuery(
            data: MediaQueryData(size: const Size(390, 844), disableAnimations: still),
            child: Scaffold(body: CustomerMap(markers: markers, configuredOverride: true)),
          ),
        );

    MapMarker driverAt(double lat) =>
        MapMarker(id: 'driver', lat: lat, lng: 15.3, label: 'Papy', kind: MapMarkerKind.driver);

    testWidgets('glides from one fix to the next', (tester) async {
      await tester.pumpWidget(map([driverAt(-4.31)], still: false));
      await tester.pumpWidget(map([driverAt(-4.32)], still: false));
      expect(tester.hasRunningAnimations, isTrue);
      await tester.pump(const Duration(seconds: 1));
      expect(tester.hasRunningAnimations, isFalse);
    });

    testWidgets('simply moves with reduce motion on', (tester) async {
      await tester.pumpWidget(map([driverAt(-4.31)], still: true));
      await tester.pumpWidget(map([driverAt(-4.32)], still: true));
      expect(tester.hasRunningAnimations, isFalse);
    });
  });
}
