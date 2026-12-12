import 'dart:convert';
import 'dart:typed_data';

import 'package:customer/api/api_client.dart';
import 'package:customer/api/api_error.dart';
import 'package:customer/data/api_engagement_repository.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/models/after_order_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/order_words.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/support/dispute_form.dart';
import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/features/tracking/tracking_controller.dart';
import 'package:customer/services/cases_link.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'catalogue_engagement_test.dart' show FakeEngagement;
import 'support/fake_after_order.dart';
import 'support/fake_backend.dart';

/// Support extras (plan S2, S4): photos on a problem report, the case's
/// reference and reply-by time, a push about a case opening My cases, and
/// cancelling a very late order for a full refund.
void main() {
  group('the API', () {
    test('a report reads its case reference, reply-by time and photos', () {
      final dispute = OrderDispute.fromJson(const {
        'id': 'd-1',
        'order_reference': 'TL-ABC123',
        'reason_code': 'missing_items',
        'status': 'open',
        'case_reference': 'SC-7Q2X',
        'reply_by': '2026-12-12T15:00:00Z',
        'photos': [
          {'id': 'p-1', 'url': 'https://api.test/files/dispute-photos/p-1?signature=x', 'expires_at': '2026-12-12T12:05:00Z', 'removed': false},
          {'id': 'p-2', 'url': null, 'removed': true},
          'nonsense',
        ],
      });

      expect(dispute.caseReference, 'SC-7Q2X');
      expect(dispute.replyBy, DateTime.utc(2026, 12, 12, 15).toLocal());
      expect(dispute.photos.map((p) => p.id), ['p-1', 'p-2']);
      expect(dispute.photos.first.url, startsWith('https://'));
      expect(dispute.photos.last.removed, isTrue);

      // From an API that does not send them: none, as before.
      final bare = OrderDispute.fromJson(const {'id': 'd-2', 'reason_code': 'quality', 'status': 'open'});
      expect(bare.caseReference, isNull);
      expect(bare.replyBy, isNull);
      expect(bare.photos, isEmpty);
    });

    test('a photo goes up as a form, with its own key, to the report', () async {
      final sent = <http.Request>[];
      final client = ApiClient(
        baseUrl: 'https://api.test/api/v1',
        tokenStore: InMemoryTokenStore(),
        httpClient: MockClient((request) async {
          sent.add(request);
          return http.Response(
            jsonEncode({
              'data': {
                'id': 'd-1',
                'reason_code': 'quality',
                'status': 'open',
                'case_reference': 'SC-1',
                'photos': [
                  {'id': 'p-1', 'url': 'https://api.test/p-1', 'removed': false},
                ],
              },
            }),
            201,
            headers: {'content-type': 'application/json'},
          );
        }),
      );
      final repository = ApiEngagementRepository(client: client);
      expect(disputePhotoRepository(repository), same(repository));
      expect(disputePhotoRepository(FakeEngagement()), isNull);

      final result = await repository.addDisputePhoto('d-1', bytes: [1, 2, 3, 4], filename: 'bag.jpg', idempotencyKey: 'k-photo');

      expect(result.valueOrNull!.photos.single.id, 'p-1');
      final request = sent.single;
      expect(request.method, 'POST');
      expect(request.url.path, '/api/v1/customer/disputes/d-1/photos');
      expect(request.headers['content-type'], startsWith('multipart/form-data; boundary='));
      expect(request.headers['Idempotency-Key'] ?? request.headers['idempotency-key'], 'k-photo');
      final body = latin1.decode(request.bodyBytes);
      expect(body, contains('name="photo"'));
      expect(body, contains('filename="bag.jpg"'));
    });

    test('an order reads its late rule, and the time can come after it was read', () {
      final order = CustomerOrder.fromJson(const {
        'id': 'o-1',
        'reference': 'TL-LATE01',
        'status': 'preparing',
        'is_active': true,
        'late_cancel': {
          'promised_by': '2026-12-12T11:00:00Z',
          'opens_at': '2026-12-12T11:20:00Z',
          'available': false,
          'support_instead': false,
          'refund_centimes': 1250000,
        },
      });

      final rule = order.lateCancel!;
      expect(rule.opensAt, DateTime.utc(2026, 12, 12, 11, 20).toLocal());
      expect(rule.promisedBy, DateTime.utc(2026, 12, 12, 11).toLocal());
      expect(rule.refundCentimes, 1250000);
      expect(rule.isLateAt(DateTime.utc(2026, 12, 12, 11, 19)), isFalse);
      expect(rule.isLateAt(DateTime.utc(2026, 12, 12, 11, 20)), isTrue);

      // Where the rule does not apply, or from an older API: nothing.
      expect(CustomerOrder.fromJson(const {'id': 'o-2', 'status': 'placed', 'late_cancel': null}).lateCancel, isNull);
      expect(CustomerOrder.fromJson(const {'id': 'o-3', 'status': 'preparing', 'late_cancel': {'opens_at': 'soon'}}).lateCancel, isNull);
    });

    test('the money is worded by how the order was paid', () {
      final rule = LateCancelRule(opensAt: DateTime(2026, 12, 12, 11, 20), refundCentimes: 1250000);
      const paid = CustomerOrder(
        id: 'o-1',
        reference: 'TL-1',
        status: 'preparing',
        isActive: true,
        totalCentimes: 1250000,
        itemCount: 1,
        paymentMethod: 'mpesa',
      );
      expect(OrderWords.moneyIfLateCancel(paid, rule), allOf(contains('M-Pesa'), contains('12')));

      final nothingBack = LateCancelRule(opensAt: DateTime(2026, 12, 12, 11, 20));
      const cash = CustomerOrder(id: 'o-2', reference: 'TL-2', status: 'preparing', isActive: true, totalCentimes: 1, itemCount: 1, paymentMethod: 'cash');
      expect(OrderWords.moneyIfLateCancel(cash, nothingBack), 'You pay nothing: a cash order is paid only when it arrives.');
      const unpaid = CustomerOrder(id: 'o-3', reference: 'TL-3', status: 'preparing', isActive: true, totalCentimes: 1, itemCount: 1, paymentMethod: 'airtel_money');
      expect(OrderWords.moneyIfLateCancel(unpaid, nothingBack), 'Nothing was charged, so you pay nothing.');

      const cancelled = CustomerOrder(
        id: 'o-4',
        reference: 'TL-4',
        status: 'cancelled',
        isActive: false,
        totalCentimes: 1,
        itemCount: 1,
        cancellationCode: 'late_order',
      );
      expect(OrderWords.cancellationReason(cancelled), 'You cancelled this order because it was late.');
    });
  });

  group('a push about a case', () {
    test('opens My cases once Home is there, and only for case pushes', () {
      final link = CasesLink();
      final opened = <String?>[];

      expect(link.openFromPush(const {'type': 'order.status_changed', 'order_id': 'o-1'}), isFalse);
      expect(link.hasPending, isFalse);

      // Tapped while the app was starting: kept, the latest only.
      expect(link.openFromPush(const {'type': 'support.case_changed', 'case_id': 'c-1'}), isTrue);
      expect(link.openFromPush(const {'type': 'support.case_changed', 'case_id': 'c-2'}), isTrue);
      expect(link.hasPending, isTrue);

      void opener(String? id) => opened.add(id);
      link.attach(opener);
      expect(opened, ['c-2']);
      expect(link.hasPending, isFalse);

      // With Home on screen: at once.
      link.openFromPush(const {'type': 'support.case_changed'});
      expect(opened, ['c-2', null]);

      link.detach(opener);
      link.open('c-3');
      expect(opened, ['c-2', null]);
      expect(link.hasPending, isTrue);
    });
  });

  group('photos on a problem report', () {
    late FakeCases cases;
    late DisputePhotoPicker originalPicker;
    final picked = <String>[];

    setUp(() {
      installFakeBackend(FakeBackend(), signedIn: true);
      cases = installCases();
      originalPicker = DisputeFormScreen.pickPhoto;
      picked.clear();
      var n = 0;
      DisputeFormScreen.pickPhoto = (source) async {
        picked.add(source.name);
        n++;
        return (bytes: Uint8List.fromList([0x89, 0x50, 0x4E, 0x47, n]), name: 'photo-$n.jpg');
      };
    });

    tearDown(() {
      DisputeFormScreen.pickPhoto = originalPicker;
      teardownFakeBackend();
    });

    const lines = [
      OrderLine(name: 'Cheese Burger', quantity: 2, unitPriceCentimes: 850000, lineTotalCentimes: 1700000),
    ];
    const delivered = CustomerOrder(
      id: 'o-1',
      reference: 'TL-ABC123',
      status: 'delivered',
      isActive: false,
      totalCentimes: 1700000,
      itemCount: 2,
      restaurant: 'Burger Lab',
      items: lines,
    );

    Future<void> open(WidgetTester tester, {Size size = const Size(390, 1400), double text = 1}) async {
      await tester.binding.setSurfaceSize(size);
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(text)),
          child: child!,
        ),
        home: const DisputeFormScreen(order: delivered, reasonCode: 'quality'),
      ));
      await tester.pumpAndSettle();
    }

    Future<void> addPhoto(WidgetTester tester, {String from = 'dispute-photo-gallery'}) async {
      await tester.ensureVisible(find.byKey(const Key('dispute-add-photo')));
      await tester.tap(find.byKey(const Key('dispute-add-photo')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(Key(from)));
      await tester.pumpAndSettle();
    }

    testWidgets('up to three photos, each removable, sent with the report; the case and its time are named', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      final today = DateTime.now();
      cases.caseReference = 'SC-REP1';
      cases.replyBy = DateTime(today.year, today.month, today.day, 23, 45);
      await open(tester);

      expect(find.byKey(const Key('dispute-photos')), findsOneWidget);
      await addPhoto(tester, from: 'dispute-photo-camera');
      await addPhoto(tester);
      expect(picked, ['camera', 'gallery']);
      expect(find.byKey(const Key('dispute-photo-0')), findsOneWidget);
      expect(find.byKey(const Key('dispute-photo-1')), findsOneWidget);

      // The first one taken back out.
      await tester.tap(find.byKey(const Key('dispute-photo-0-remove')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('dispute-photo-1')), findsNothing);

      // Three is the most: no button for a fourth.
      await addPhoto(tester);
      await addPhoto(tester);
      expect(find.byKey(const Key('dispute-photo-2')), findsOneWidget);
      expect(find.byKey(const Key('dispute-add-photo')), findsNothing);

      await tester.enterText(find.byKey(const Key('dispute-comment')), 'Cold and soggy.');
      await tester.ensureVisible(find.byKey(const Key('dispute-send')));
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();

      expect(cases.opened.single.reasonCode, 'quality');
      expect(cases.photos.map((p) => p.filename), ['photo-2.jpg', 'photo-3.jpg', 'photo-4.jpg']);
      expect(cases.photos.map((p) => p.disputeId).toSet(), {'dispute-1'});
      expect(cases.photos.map((p) => p.key).toSet(), hasLength(3));
      expect(find.byKey(const Key('dispute-photos-sent')), findsOneWidget);
      expect(find.textContaining('SC-REP1'), findsOneWidget);
      expect(find.textContaining('23:45'), findsOneWidget);
    });

    testWidgets('a photo that does not go up can be sent again, and the report stands', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      cases.caseReference = 'SC-REP2';
      cases.photoFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection. Check your signal and try again.');
      await open(tester);

      await addPhoto(tester);
      await tester.enterText(find.byKey(const Key('dispute-comment')), 'Cold and soggy.');
      await tester.ensureVisible(find.byKey(const Key('dispute-send')));
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();

      // The report is open; the photo is not with it yet.
      expect(find.byKey(const Key('dispute-sent')), findsOneWidget);
      expect(find.textContaining('SC-REP2'), findsOneWidget);
      expect(find.byKey(const Key('dispute-photos-failed')), findsOneWidget);
      expect(find.text('One photo could not be sent. No connection. Check your signal and try again.'), findsOneWidget);
      expect(cases.photos, isEmpty);

      cases.photoFailure = null;
      await tester.tap(find.byKey(const Key('dispute-photos-retry')));
      await tester.pumpAndSettle();

      expect(cases.photos, hasLength(1));
      expect(find.byKey(const Key('dispute-photos-sent')), findsOneWidget);
      expect(find.byKey(const Key('dispute-photos-failed')), findsNothing);
    });

    testWidgets('a camera that cannot open says so under the photos', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      DisputeFormScreen.pickPhoto = (source) async => throw StateError('no camera');
      await open(tester);

      await addPhoto(tester, from: 'dispute-photo-camera');

      expect(find.byKey(const Key('dispute-photo-error')), findsOneWidget);
      expect(find.text("Couldn't open the camera. Check app permissions."), findsOneWidget);
    });

    testWidgets('without the photo call there is no photo section', (tester) async {
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(config: current.config, session: current.session, engagement: FakeEngagement()));
      await open(tester);

      expect(find.byKey(const Key('dispute-form')), findsOneWidget);
      expect(find.byKey(const Key('dispute-photos')), findsNothing);
    });

    testWidgets('the form with three photos and the retry fit 320 px at twice the text size', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      cases.caseReference = 'SC-REP3';
      cases.replyBy = DateTime.now().add(const Duration(days: 1));
      await open(tester, size: const Size(320, 1600), text: 2);

      await addPhoto(tester);
      await addPhoto(tester);
      await addPhoto(tester);
      expect(tester.takeException(), isNull);

      cases.photoFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      await tester.enterText(find.byKey(const Key('dispute-comment')), 'Cold and soggy.');
      await tester.ensureVisible(find.byKey(const Key('dispute-send')));
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('dispute-photos-failed')), findsOneWidget);
      expect(find.text('3 photos could not be sent. No connection.'), findsOneWidget);
      // Another day: the date is named with the time.
      expect(find.textContaining('/'), findsWidgets);
      expect(tester.takeException(), isNull);
    });
  });

  group('a very late order', () {
    late FakeBackend backend;
    late DateTime clock;

    setUp(() async {
      backend = FakeBackend();
      await signedInSession(backend);
      installCases();
      clock = DateTime.now();
      TrackingController.now = () => clock;
    });

    tearDown(() {
      TrackingController.now = DateTime.now;
      teardownFakeBackend();
    });

    CustomerOrder add({
      String status = 'preparing',
      bool available = true,
      bool supportInstead = false,
      int refund = 0,
      String? method,
      DateTime? paidAt,
      Duration opensIn = const Duration(minutes: -1),
    }) {
      final order = CustomerOrder(
        id: 'order-1',
        reference: 'TL-1000',
        status: status,
        isActive: true,
        totalCentimes: 1250000,
        amountDueCentimes: 1250000,
        itemCount: 1,
        restaurant: 'Burger Lab',
        placedAt: clock.subtract(const Duration(minutes: 90)),
        paymentMethod: method,
        paidAt: paidAt,
        lateCancel: LateCancelRule(
          opensAt: clock.add(opensIn),
          promisedBy: clock.add(opensIn).subtract(const Duration(minutes: 20)),
          available: available,
          supportInstead: supportInstead,
          refundCentimes: refund,
        ),
        items: const [OrderLine(name: 'Cheese Burger', quantity: 1, unitPriceCentimes: 1250000, lineTotalCentimes: 1250000)],
      );
      backend.orders
        ..clear()
        ..add(order);
      backend.orderStatus = status;
      backend.trackingActive = true;
      backend.trackingDriverFirstName = status == 'picked_up' ? 'Papy' : null;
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

    Future<void> settle(WidgetTester tester) async {
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));
    }

    Future<void> leave(WidgetTester tester) async {
      await tester.pumpWidget(const SizedBox());
      await tester.pump(const Duration(seconds: 10));
    }

    testWidgets('paid by mobile money: cancel it for all the money back', (tester) async {
      add(refund: 1250000, method: 'mpesa', paidAt: clock.subtract(const Duration(minutes: 89)));
      await show(tester);

      expect(find.byKey(const Key('tracking-late')), findsOneWidget);
      expect(find.text('Your order is late'), findsOneWidget);
      final money = tester.widget<Text>(find.byKey(const Key('tracking-late-money'))).data!;
      expect(money, contains('M-Pesa'));
      expect(find.text('Cancel and get a refund'), findsOneWidget);
      expect(find.text('Keep waiting'), findsOneWidget);

      await tester.ensureVisible(find.byKey(const Key('tracking-late-cancel')));
      await tester.tap(find.byKey(const Key('tracking-late-cancel')));
      await settle(tester);
      expect(find.byKey(const Key('tracking-late-dialog')), findsOneWidget);
      expect(find.text('Your order will not be delivered.\n\n$money'), findsOneWidget);

      await tester.tap(find.byKey(const Key('tracking-late-confirm')));
      await settle(tester);
      await settle(tester);

      expect(backend.calls.where((c) => c == 'cancelOrder'), hasLength(1));
      expect(find.byKey(const Key('tracking-cancelled')), findsOneWidget);
      expect(find.text('You cancelled this order because it was late.'), findsOneWidget);
      expect(find.byKey(const Key('tracking-late')), findsNothing);

      await leave(tester);
    });

    testWidgets('cash: nothing to refund, so the button does not promise one; "Keep waiting" puts it away', (tester) async {
      add(method: 'cash');
      await show(tester);

      expect(find.text('You pay nothing: a cash order is paid only when it arrives.'), findsOneWidget);
      expect(find.text('Cancel and get a refund'), findsNothing);
      expect(find.descendant(of: find.byKey(const Key('tracking-late-cancel')), matching: find.text('Cancel order')), findsOneWidget);

      await tester.ensureVisible(find.byKey(const Key('tracking-late-wait')));
      await tester.tap(find.byKey(const Key('tracking-late-wait')));
      await settle(tester);

      expect(find.byKey(const Key('tracking-late')), findsNothing);
      expect(backend.calls.where((c) => c == 'cancelOrder'), isEmpty);

      await leave(tester);
    });

    testWidgets('picked up: support instead of a cancel', (tester) async {
      add(status: 'picked_up', available: false, supportInstead: true);
      await show(tester);

      expect(find.byKey(const Key('tracking-late')), findsOneWidget);
      expect(find.byKey(const Key('tracking-late-on-its-way')), findsOneWidget);
      expect(find.byKey(const Key('tracking-late-cancel')), findsNothing);

      await tester.ensureVisible(find.byKey(const Key('tracking-late-help')));
      await tester.tap(find.byKey(const Key('tracking-late-help')));
      await settle(tester);
      expect(find.byKey(const Key('help-sheet')), findsOneWidget);

      await leave(tester);
    });

    testWidgets('the driver picking it up first: the server says so on the card', (tester) async {
      add(refund: 1250000, method: 'mpesa', paidAt: clock.subtract(const Duration(minutes: 89)));
      await show(tester);

      await tester.ensureVisible(find.byKey(const Key('tracking-late-cancel')));
      await tester.tap(find.byKey(const Key('tracking-late-cancel')));
      await settle(tester);
      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.invalidStageTransition,
        message: 'Your driver has already picked up this order. Contact TastyLife support about it.',
        details: {'hint': 'picked_up', 'support_instead': true},
      );
      await tester.tap(find.byKey(const Key('tracking-late-confirm')));
      await settle(tester);

      expect(find.byKey(const Key('tracking-late-error')), findsOneWidget);
      expect(find.text('Your driver has already picked up this order. Contact TastyLife support about it.'), findsOneWidget);
      expect(backend.orders.single.status, 'preparing');

      await leave(tester);
    });

    testWidgets('not late yet: nothing, until the time comes with no news from the server', (tester) async {
      add(available: false, opensIn: const Duration(minutes: 2));
      await show(tester);
      expect(find.byKey(const Key('tracking-late')), findsNothing);

      clock = clock.add(const Duration(minutes: 3));
      await tester.pump(const Duration(minutes: 2, seconds: 2));
      await tester.pump();

      expect(find.byKey(const Key('tracking-late')), findsOneWidget);

      await leave(tester);
    });

    testWidgets('the late card fits 320 px at twice the text size', (tester) async {
      add(refund: 1250000, method: 'orange_money', paidAt: clock.subtract(const Duration(minutes: 89)));
      await show(tester, size: const Size(320, 2400), text: 2);

      expect(find.byKey(const Key('tracking-late')), findsOneWidget);
      expect(tester.takeException(), isNull);

      await leave(tester);
    });
  });
}
