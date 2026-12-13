import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/api/api_error.dart';
import 'package:customer/data/api_engagement_repository.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/models/after_order_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/rewards/referral_card.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/support/dispute_form.dart';
import 'package:customer/features/support/my_cases_screen.dart';
import 'package:customer/screens/customer/help_support_screen.dart';
import 'package:customer/widgets/help_sheet.dart';
import 'package:customer/widgets/order_timeline.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'catalogue_engagement_test.dart' show FakeEngagement;
import 'support/fake_after_order.dart';
import 'support/fake_backend.dart';

/// After ordering (plan package 3): the order's steps, "Get help" on one
/// order, reporting a problem, and the customer's cases in one list.
void main() {
  final now = DateTime(2026, 12, 11, 12);

  CustomerOrder order({
    String status = 'delivered',
    bool active = false,
    DateTime? placedAt,
    String fulfilment = 'delivery',
    List<OrderStatusChange> history = const [],
    List<OrderLine> items = const [],
    bool? canCancel,
    DateTime? scheduledFor,
  }) =>
      CustomerOrder(
        id: 'o-1',
        reference: 'TL-ABC123',
        status: status,
        isActive: active,
        totalCentimes: 1000000,
        itemCount: 2,
        restaurant: 'Burger Lab',
        placedAt: placedAt ?? now.subtract(const Duration(hours: 1)),
        fulfilment: fulfilment,
        statusHistory: history,
        items: items,
        canCancel: canCancel,
        scheduledFor: scheduledFor,
        isScheduled: scheduledFor != null && status == 'scheduled',
      );

  group('the order and the API', () {
    test('status_history is read, and a step without it has no time', () {
      final parsed = CustomerOrder.fromJson({
        'id': 'o-9',
        'reference': 'TL-HIST01',
        'status': 'picked_up',
        'is_active': true,
        'placed_at': '2026-12-11T10:00:00Z',
        'status_history': [
          {'status': 'placed', 'at': '2026-12-11T10:00:00Z'},
          {'status': 'accepted', 'at': '2026-12-11T10:02:00Z'},
          {'status': 'picked_up', 'at': '2026-12-11T10:20:00Z'},
          {'status': 'ready'},
          'nonsense',
        ],
      });

      expect(parsed.statusHistory.map((c) => c.status), ['placed', 'accepted', 'picked_up']);
      expect(parsed.reachedAt('accepted')!.isAtSameMomentAs(DateTime.utc(2026, 12, 11, 10, 2)), isTrue);
      expect(parsed.reachedAt('ready'), isNull);

      // Without the field: what the order itself says, and nothing more.
      final bare = CustomerOrder.fromJson(const {'id': 'o-8', 'reference': 'TL-BARE01', 'status': 'preparing', 'is_active': true});
      expect(bare.statusHistory, isEmpty);
      expect(bare.reachedAt('accepted'), isNull);
    });

    test('a settled report says how much comes back, how and by when (QA D8)', () {
      final cash = OrderDispute.fromJson(const {
        'id': 'd-2',
        'reason_code': 'not_delivered',
        'status': 'resolved',
        'resolution_code': 'refund_customer',
        'refund': {'amount_minor': 500000, 'currency': 'CDF', 'route': 'support_pays', 'expected_by': '2026-12-15T10:00:00Z'},
      });
      final label = disputeResolutionLabel(cash)!;
      expect(label, contains('You paid in cash'));
      expect(label, contains('5 000 FC'));
      expect(label, contains('15/12'));

      final online = OrderDispute.fromJson(const {
        'id': 'd-3',
        'reason_code': 'missing_items',
        'status': 'resolved',
        'resolution_code': 'refund_customer',
        'refund': {'amount_minor': 300000, 'currency': 'CDF', 'route': 'mobile_money', 'expected_by': '2026-12-16T10:00:00Z'},
      });
      expect(disputeResolutionLabel(online), contains('mobile money account you paid with by 16/12'));

      final points = OrderDispute.fromJson(const {
        'id': 'd-4',
        'reason_code': 'missing_items',
        'status': 'resolved',
        'resolution_code': 'credit_customer_points',
        'refund': {'amount_minor': 300000, 'currency': 'CDF', 'route': 'points', 'points': 30},
      });
      expect(disputeResolutionLabel(points), '30 points (3 000 FC) were added to your account.');

      // The order carries the same refunds, for a line under its total.
      final withRefund = CustomerOrder.fromJson(const {
        'id': 'o-7',
        'reference': 'TL-ZKOW5F',
        'status': 'delivered',
        'refunds': [
          {'dispute_id': 'd-2', 'resolution_code': 'refund_customer', 'amount_centimes': 500000, 'currency': 'CDF', 'route': 'support_pays'},
        ],
      });
      expect(withRefund.refunds.single.amountMinor, 500000);
      expect(withRefund.refunds.single.route, 'support_pays');
    });

    test('the tier bar is drawn only from the thresholds the API sent', () {
      final halfway = TierProgress.fromJson(const {
        'tier': {'code': 'bronze', 'name': 'Bronze', 'min_points': 0},
        'next_tier': {'code': 'silver', 'name': 'Silver', 'min_points': 1000, 'points_needed': 500},
      });
      expect(halfway.fraction, closeTo(0.5, 0.001));

      final unknown = TierProgress.fromJson(const {
        'tier': {'name': 'Bronze'},
        'next_tier': {'name': 'Silver', 'points_needed': 500},
      });
      expect(unknown.fraction, isNull);

      final top = TierProgress.fromJson(const {'tier': {'name': 'Gold', 'min_points': 5000}});
      expect(top.isTop, isTrue);
    });

    test('reports, help and the referral go to the right addresses', () async {
      final sent = <http.Request>[];
      final client = ApiClient(
        baseUrl: 'https://api.test/api/v1',
        tokenStore: InMemoryTokenStore(),
        httpClient: MockClient((request) async {
          sent.add(request);
          final body = switch (request.url.path) {
            '/api/v1/customer/orders/o-1/disputes' => {
                'data': {'id': 'd-1', 'order_reference': 'TL-ABC123', 'reason_code': 'missing_items', 'status': 'open'},
              },
            '/api/v1/customer/disputes' => {
                'data': [
                  {'id': 'd-1', 'order_reference': 'TL-ABC123', 'reason_code': 'missing_items', 'status': 'resolved', 'resolution_code': 'refund_customer'},
                ],
              },
            '/api/v1/customer/orders/o-1/help' => {
                'data': {'reference': 'SC-1', 'status': 'open', 'respond_by': '2026-12-11T13:00:00Z'},
              },
            _ => {
                'data': {
                  'code': 'ABCD2345',
                  'tier': {'name': 'Bronze', 'min_points': 0},
                  'next_tier': {'name': 'Silver', 'min_points': 1000, 'points_needed': 250},
                },
              },
          };
          return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json'});
        }),
      );
      final repository = ApiEngagementRepository(client: client);
      expect(afterOrderRepository(repository), same(repository));
      expect(afterOrderRepository(FakeEngagement()), isNull);

      final opened = await repository.openDispute('o-1', reasonCode: 'missing_items', description: '1 × Fries', idempotencyKey: 'k-1');
      expect(opened.valueOrNull!.reasonCode, 'missing_items');
      expect(sent.last.method, 'POST');
      expect(jsonDecode(sent.last.body), {'reason_code': 'missing_items', 'description': '1 × Fries'});
      expect(sent.last.headers['Idempotency-Key'] ?? sent.last.headers['idempotency-key'], 'k-1');

      final list = (await repository.disputes()).valueOrNull!;
      expect(list.single.isClosed, isTrue);
      expect(disputeResolutionLabel(list.single), 'A refund was agreed.');

      final help = (await repository.helpOnOrder('o-1', topic: 'order_late', idempotencyKey: 'k-2')).valueOrNull!;
      expect(help.reference, 'SC-1');
      expect(help.respondBy, DateTime.utc(2026, 12, 11, 13).toLocal());
      expect(jsonDecode(sent.last.body), {'topic': 'order_late'});

      final tiers = (await repository.referralWithTiers()).valueOrNull!;
      expect(tiers.status.code, 'ABCD2345');
      expect(tiers.tiers.fraction, closeTo(0.75, 0.001));
    });
  });

  group('the order timeline', () {
    test('the shared status words, the current one marked, a pickup says "Ready to collect"', () {
      // Staging report P9, R8: the same steps as the restaurant portal,
      // with "Accepted" apart from "Being prepared" and a "Ready" step.
      final steps = OrderTimeline.stepsFor(order(status: 'preparing', active: true));
      expect(steps.map((s) => s.id), ['received', 'accepted', 'preparing', 'ready', 'on-the-way', 'delivered']);
      expect(steps.map((s) => s.label), ['Order received', 'Accepted', 'Being prepared', 'Ready', 'On the way', 'Delivered']);
      expect(steps.map((s) => s.state), [
        TimelineStepState.done,
        TimelineStepState.done,
        TimelineStepState.current,
        TimelineStepState.upcoming,
        TimelineStepState.upcoming,
        TimelineStepState.upcoming,
      ]);

      // Just accepted (automatic acceptance): "Accepted", not yet "Being prepared".
      final accepted = OrderTimeline.stepsFor(order(status: 'accepted', active: true));
      expect(accepted.firstWhere((s) => s.id == 'accepted').state, TimelineStepState.current);
      expect(accepted.firstWhere((s) => s.id == 'preparing').state, TimelineStepState.upcoming);

      // Ready, a driver on the way to the restaurant: still the "Ready" step.
      final waiting = OrderTimeline.stepsFor(order(status: 'dispatched', active: true));
      expect(waiting.firstWhere((s) => s.id == 'ready').state, TimelineStepState.current);

      final pickup = OrderTimeline.stepsFor(order(status: 'ready', active: true, fulfilment: 'pickup'));
      expect(pickup.map((s) => s.label), contains('Ready to collect'));
      expect(pickup.map((s) => s.id), isNot(contains('on-the-way')));
      expect(pickup.firstWhere((s) => s.id == 'ready').state, TimelineStepState.current);
    });

    test('a driver on the way moves it on even before the order row does', () {
      final steps = OrderTimeline.stepsFor(order(status: 'ready', active: true), stage: 'toCustomer');
      expect(steps.firstWhere((s) => s.id == 'on-the-way').state, TimelineStepState.current);
    });

    test('an order for later starts with its booking', () {
      final steps = OrderTimeline.stepsFor(order(status: 'scheduled', scheduledFor: now.add(const Duration(hours: 3))));
      expect(steps.first.id, 'booked');
      expect(steps.first.label, startsWith('Booked for'));
      expect(steps.first.state, TimelineStepState.current);
    });

    test('a cancelled order stops where its history says it got to', () {
      final steps = OrderTimeline.stepsFor(order(
        status: 'cancelled',
        history: [
          OrderStatusChange(status: 'placed', at: now),
          OrderStatusChange(status: 'accepted', at: now),
          OrderStatusChange(status: 'cancelled', at: now),
        ],
      ));
      expect(steps.map((s) => s.id), ['received', 'accepted', 'cancelled']);
      expect(steps.last.state, TimelineStepState.stopped);
    });

    testWidgets('times show on finished steps, and the current dot is still with reduce motion', (tester) async {
      await tester.binding.setSurfaceSize(const Size(320, 900));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      final placed = DateTime(2026, 12, 11, 18, 2);

      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        home: MediaQuery(
          data: const MediaQueryData(size: Size(320, 900), textScaler: TextScaler.linear(2), disableAnimations: true),
          child: Scaffold(
            body: SingleChildScrollView(
              child: OrderTimeline(
                order: order(status: 'preparing', active: true, history: [OrderStatusChange(status: 'placed', at: placed)]),
              ),
            ),
          ),
        ),
      ));
      await tester.pump();

      expect(find.byKey(const Key('timeline-time-received')), findsOneWidget);
      expect(find.text('18:02'), findsOneWidget);
      expect(find.byKey(const Key('timeline-time-preparing')), findsNothing);
      expect(find.byKey(const Key('timeline-dot-preparing-current')), findsOneWidget);
      // No pulse with reduce motion on, and nothing overflowing at 320 px
      // with double-size text.
      expect(tester.hasRunningAnimations, isFalse);
      expect(tester.takeException(), isNull);
    });
  });

  group('the choices on "Get help"', () {
    test('follow where the order is', () {
      expect(helpChoicesFor(order(status: 'placed', active: true, canCancel: true), now: now),
          [HelpChoice.cancel, HelpChoice.other]);
      // Ten minutes in: too soon to be "late".
      expect(
        helpChoicesFor(order(status: 'preparing', active: true, placedAt: now.subtract(const Duration(minutes: 10))), now: now),
        [HelpChoice.change, HelpChoice.other],
      );
      expect(
        helpChoicesFor(order(status: 'picked_up', active: true), now: now, canCallDriver: true,
            promisedBy: now.subtract(const Duration(minutes: 5))),
        [HelpChoice.callDriver, HelpChoice.late, HelpChoice.other],
      );
      expect(helpChoicesFor(order(status: 'delivered'), now: now), [
        HelpChoice.missingItems,
        HelpChoice.wrongItems,
        HelpChoice.quality,
        HelpChoice.neverArrived,
        HelpChoice.overcharged,
        HelpChoice.other,
      ]);
    });

    test('a cancelled order is never "late" (QA TL-041), and asks where the refund is', () {
      final cancelled = order(status: 'cancelled', placedAt: now.subtract(const Duration(hours: 3)));
      expect(helpChoicesFor(cancelled, now: now, promisedBy: now.subtract(const Duration(hours: 1))),
          [HelpChoice.refund, HelpChoice.other]);
    });

    test('a problem can be reported for 30 days, and a collected order never "never arrived"', () {
      final old = order(status: 'delivered', placedAt: now.subtract(const Duration(days: 31)));
      expect(helpChoicesFor(old, now: now), [HelpChoice.other]);
      final collected = order(status: 'delivered', fulfilment: 'pickup');
      expect(helpChoicesFor(collected, now: now), isNot(contains(HelpChoice.neverArrived)));
    });
  });

  group('screens', () {
    late FakeCases cases;
    late FakeBackend backend;

    setUp(() {
      backend = FakeBackend();
      installFakeBackend(backend, signedIn: true);
      cases = installCases();
    });

    tearDown(teardownFakeBackend);

    Future<void> open(WidgetTester tester, Widget screen, {Size size = const Size(390, 1400), double text = 1}) async {
      await tester.binding.setSurfaceSize(size);
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(text)),
          child: child!,
        ),
        home: screen,
      ));
      await tester.pumpAndSettle();
    }

    const lines = [
      OrderLine(name: 'Cheese Burger', quantity: 2, unitPriceCentimes: 850000, lineTotalCentimes: 1700000),
      OrderLine(name: 'Fries', quantity: 1, unitPriceCentimes: 300000, lineTotalCentimes: 300000),
    ];

    testWidgets('"Items missing" opens the form; ticked lines and counts go to support', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      final delivered = order(items: lines, placedAt: DateTime.now().subtract(const Duration(hours: 2)));
      await open(tester, Scaffold(body: Builder(
        builder: (context) => TextButton(
          onPressed: () => showOrderHelpSheet(context, delivered),
          child: const Text('help'),
        ),
      )));

      await tester.tap(find.text('help'));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('help-sheet')), findsOneWidget);
      expect(find.byKey(const Key('help-choice-late')), findsNothing);

      await tester.tap(find.byKey(const Key('help-choice-missingItems')));
      await tester.pumpAndSettle();
      expect(find.byType(DisputeFormScreen), findsOneWidget);

      // Nothing ticked: said under the list, nothing sent.
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('dispute-lines-error')), findsOneWidget);
      expect(cases.opened, isEmpty);

      // Both burgers ticked, then one of them taken back off.
      await tester.tap(find.byKey(const Key('dispute-line-0')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('dispute-line-0-count')), findsOneWidget);
      await tester.tap(find.byKey(const Key('dispute-line-0-less')));
      await tester.enterText(find.byKey(const Key('dispute-comment')), 'The bag was open.');
      await tester.ensureVisible(find.byKey(const Key('dispute-send')));
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();

      expect(cases.opened.single.reasonCode, 'missing_items');
      expect(cases.opened.single.description, '1 × Cheese Burger\n\nThe bag was open.');
      expect(find.byKey(const Key('dispute-sent')), findsOneWidget);
      // The reference the server gave the report's order.
      expect(find.textContaining('TL-o-1'), findsWidgets);
    });

    testWidgets('"Never arrived" needs a few words before it is sent (QA D7)', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      await open(tester, DisputeFormScreen(order: order(items: lines), reasonCode: 'not_delivered'));

      await tester.ensureVisible(find.byKey(const Key('dispute-send')));
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();
      expect(cases.opened, isEmpty);
      // The box asks for words, not "optional".
      expect(find.text('What happened?'), findsOneWidget);

      await tester.enterText(find.byKey(const Key('dispute-comment')), 'The driver never came to the door.');
      await tester.ensureVisible(find.byKey(const Key('dispute-send')));
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();
      expect(cases.opened.single.description, 'The driver never came to the door.');
    });

    testWidgets('a second report on the same order points to the one already open', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      cases.held.add(const OrderDispute(id: 'd-0', orderReference: 'TL-o-1', reasonCode: 'quality', status: 'open'));

      await open(tester, DisputeFormScreen(order: order(items: lines), reasonCode: 'quality'));
      await tester.enterText(find.byKey(const Key('dispute-comment')), 'Cold and soggy.');
      await tester.tap(find.byKey(const Key('dispute-send')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('dispute-failure')), findsOneWidget);
      expect(find.byKey(const Key('dispute-open-cases')), findsOneWidget);
    });

    testWidgets('"My order is late" tells support in one tap and says when it answers', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      cases.respondBy = DateTime(2026, 12, 11, 20, 30);
      final late = order(status: 'preparing', active: true, placedAt: DateTime.now().subtract(const Duration(hours: 2)));
      await open(tester, Scaffold(body: Builder(
        builder: (context) => TextButton(onPressed: () => showOrderHelpSheet(context, late), child: const Text('help')),
      )));

      await tester.tap(find.text('help'));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('help-choice-late')));
      await tester.pumpAndSettle();

      expect(cases.helped.single.topic, 'order_late');
      expect(find.byKey(const Key('help-late-opened')), findsOneWidget);
      expect(find.textContaining('SC-HELP1'), findsOneWidget);
      expect(find.textContaining('20:30'), findsOneWidget);
    });

    testWidgets('My cases lists reports and messages together, newest first', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      cases.held.add(OrderDispute(
        id: 'd-1',
        orderReference: 'TL-ABC123',
        reasonCode: 'wrong_items',
        status: 'resolved',
        resolutionCode: 'refund_customer',
        createdAt: DateTime.now(),
      ));
      await open(tester, const MyCasesScreen());

      expect(find.byKey(const Key('case-dispute-d-1')), findsOneWidget);
      expect(find.text('Wrong items'), findsOneWidget);
      expect(find.textContaining('A refund was agreed.'), findsOneWidget);

      await tester.tap(find.byKey(const Key('case-dispute-d-1')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('dispute-detail')), findsOneWidget);
    });

    testWidgets('one list failing still shows the other, and says some are missing', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      cases.disputesFailure = const ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      await cases.contactSupport(topic: 'payment', message: 'Charged twice.', idempotencyKey: 'k');
      await open(tester, const MyCasesScreen());

      expect(find.byKey(const Key('cases-partly')), findsOneWidget);
      expect(find.byKey(const Key('case-request-case-1')), findsOneWidget);
    });

    testWidgets('Help opens My cases from the same row as before', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      await open(tester, const HelpSupportScreen());
      await tester.tap(find.byKey(const Key('help-my-requests')));
      await tester.pumpAndSettle();
      expect(find.byType(MyCasesScreen), findsOneWidget);
      expect(find.byKey(const Key('cases-empty')), findsOneWidget);
    });

    testWidgets('the tier bar shows how far to the next tier, at 320 px with large text', (tester) async {
      await open(tester, const Scaffold(body: SingleChildScrollView(child: ReferralCard())), size: const Size(320, 1600), text: 2);

      final bar = tester.widget<LinearProgressIndicator>(find.byKey(const Key('loyalty-tier-bar')));
      expect(bar.value, closeTo(0.75, 0.001));
      expect(tester.takeException(), isNull);
    });

    testWidgets('without the thresholds there is no bar, only the words', (tester) async {
      installCasesWithoutTiers();
      await open(tester, const Scaffold(body: SingleChildScrollView(child: ReferralCard())));

      expect(find.byKey(const Key('loyalty-tier')), findsOneWidget);
      expect(find.byKey(const Key('loyalty-tier-bar')), findsNothing);
    });
  });
}

/// A plain engagement fake: no after-ordering calls at all.
void installCasesWithoutTiers() {
  final current = CustomerServices.instance;
  CustomerServices.install(CustomerServices(config: current.config, session: current.session, engagement: FakeEngagement()));
}
