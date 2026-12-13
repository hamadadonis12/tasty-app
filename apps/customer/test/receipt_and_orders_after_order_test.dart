import 'package:customer/domain/models/engagement_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/orders/order_history_screen.dart';
import 'package:customer/features/orders/order_rating_card.dart';
import 'package:customer/features/orders/order_receipt_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/state/local_store.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_after_order.dart';
import 'support/fake_backend.dart';

/// The receipt and the Orders tab after ordering (plan §2.12, RO2, S1, D3,
/// QA TL-041): "Order again" and "Help" on every finished order, the
/// order's steps, who sold it, the time zone, and one rating prompt.
void main() {
  late FakeBackend backend;
  late FakeCases cases;

  setUp(() async {
    backend = FakeBackend();
    await signedInSession(backend);
    cases = installCases();
    RatingPrompt.store = MemoryLocalStore();
    RatingPrompt.reset();
  });

  tearDown(teardownFakeBackend);

  CustomerOrder order(
    String id, {
    String status = 'delivered',
    bool active = false,
    DateTime? placedAt,
    DateTime? deliveredAt,
    ArrivalWindow? arrival,
  }) =>
      CustomerOrder(
        id: id,
        reference: 'TL-${id.toUpperCase()}',
        status: status,
        isActive: active,
        totalCentimes: 1000000,
        itemCount: 1,
        restaurant: 'Burger Lab',
        branch: 'Gombe',
        placedAt: placedAt ?? DateTime.now().subtract(const Duration(hours: 2)),
        deliveredAt: deliveredAt ?? (status == 'delivered' ? DateTime.now().subtract(const Duration(hours: 1)) : null),
        arrival: arrival,
        items: const [OrderLine(name: 'Cheese Burger', quantity: 1, unitPriceCentimes: 1000000, lineTotalCentimes: 1000000)],
      );

  Future<void> open(WidgetTester tester, Widget screen, {Size size = const Size(390, 1600), double text = 1}) async {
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

  group('the receipt', () {
    test('the time zone reads like UTC+01:00', () {
      expect(timeZoneLabel(DateTime.now()), matches(RegExp(r'^UTC[+-]\d\d:\d\d$')));
    });

    testWidgets('a delivered order: its steps, who sold it, the zone, Help and "Order again"', (tester) async {
      backend.orders.add(order('o-1'));
      await open(tester, const OrderReceiptScreen(orderId: 'o-1'));

      expect(find.byKey(const Key('receipt-timeline')), findsOneWidget);
      expect(find.byKey(const Key('timeline-dot-delivered-done')), findsOneWidget);
      expect(find.textContaining('(UTC'), findsOneWidget);
      expect(find.byKey(const Key('receipt-business')), findsOneWidget);
      expect(find.text('Burger Lab · Gombe'), findsOneWidget);
      expect(find.byKey(const Key('receipt-support-contact')), findsOneWidget);

      // "Order again" is the one reorder; this restaurant is not in the
      // fake's catalogue, so it says so rather than opening another.
      await tester.ensureVisible(find.byKey(const Key('receipt-order-again')));
      await tester.tap(find.byKey(const Key('receipt-order-again')));
      await tester.pumpAndSettle();
      expect(find.text('Burger Lab is not delivering to you right now.'), findsOneWidget);

      await tester.tap(find.byKey(const Key('receipt-help')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('help-sheet')), findsOneWidget);
      expect(find.byKey(const Key('help-choice-missingItems')), findsOneWidget);
    });

    testWidgets('a cancelled order: "Order again", and help is about the refund, never "late"', (tester) async {
      backend.orders.add(order('o-2', status: 'cancelled', placedAt: DateTime.now().subtract(const Duration(hours: 3))));
      await open(tester, const OrderReceiptScreen(orderId: 'o-2'));

      // The same food can be ordered again (staging QA R13).
      expect(find.byKey(const Key('receipt-order-again')), findsOneWidget);
      await tester.ensureVisible(find.byKey(const Key('receipt-get-help')));
      await tester.tap(find.byKey(const Key('receipt-get-help')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('help-choice-refund')), findsOneWidget);
      expect(find.byKey(const Key('help-choice-late')), findsNothing);
    });

    testWidgets('lays out at 320 px with double-size text', (tester) async {
      backend.orders.add(order('o-1'));
      await open(tester, const OrderReceiptScreen(orderId: 'o-1'), size: const Size(320, 640), text: 2);
      expect(tester.takeException(), isNull);
    });
  });

  group('the Orders tab', () {
    // Nothing left to rate here, so no rating prompt over the list.
    setUp(() => cases.state = const OrderRatingState(rateable: false));

    testWidgets('finished orders have "Order again" and Help; one on its way says where it is', (tester) async {
      final soon = DateTime.now().add(const Duration(minutes: 25));
      backend.orders.addAll([
        order('o-1'),
        order('o-2', status: 'cancelled'),
        order('o-3', status: 'picked_up', active: true, arrival: ArrivalWindow(from: soon, to: soon.add(const Duration(minutes: 15)))),
      ]);
      // The session follows the orders on their way.
      await CustomerServices.instance.session.refreshActiveOrder();
      await open(tester, const CustomerOrderHistoryScreen());

      expect(find.byKey(const Key('history-order-again-o-1')), findsOneWidget);
      expect(find.byKey(const Key('history-help-o-1')), findsOneWidget);
      // A cancelled order can be ordered again too (staging QA R13).
      expect(find.byKey(const Key('history-order-again-o-2')), findsOneWidget);
      expect(find.byKey(const Key('history-help-o-2')), findsOneWidget);
      // On its way: the sentence and the window, no "Order again".
      expect(find.byKey(const Key('history-live-o-3')), findsOneWidget);
      expect(find.text('Your order is on its way'), findsOneWidget);
      expect(find.byKey(const Key('history-window-o-3')), findsOneWidget);
      expect(find.byKey(const Key('history-order-again-o-3')), findsNothing);

      await tester.tap(find.byKey(const Key('history-help-o-1')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('help-sheet')), findsOneWidget);
    });

    testWidgets('"Load more" fetches the next page', (tester) async {
      backend.historyPageSize = 2;
      backend.orders.addAll([for (var i = 1; i <= 3; i++) order('o-$i')]);
      await open(tester, const CustomerOrderHistoryScreen(), size: const Size(390, 2400));

      expect(find.byKey(const Key('history-help-o-1')), findsNothing);
      await tester.tap(find.byKey(const Key('history-load-more')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('history-help-o-1')), findsOneWidget);
      expect(find.byKey(const Key('history-load-more')), findsNothing);
    });

    testWidgets('an empty list can be pulled to look again', (tester) async {
      await open(tester, const CustomerOrderHistoryScreen());
      expect(find.byKey(const Key('history-empty')), findsOneWidget);
      final before = backend.calls.where((c) => c == 'history').length;

      backend.orders.add(order('o-1'));
      await tester.fling(find.byKey(const Key('history-empty')), const Offset(0, 400), 1000);
      await tester.pumpAndSettle();

      expect(backend.calls.where((c) => c == 'history').length, greaterThan(before));
      expect(find.byKey(const Key('history-help-o-1')), findsOneWidget);
    });

    testWidgets('lays out at 320 px with double-size text', (tester) async {
      backend.orders.addAll([order('o-1'), order('o-2', status: 'cancelled')]);
      await open(tester, const CustomerOrderHistoryScreen(), size: const Size(320, 640), text: 2);
      expect(tester.takeException(), isNull);
    });
  });

  group('the rating prompt (D3)', () {
    testWidgets('asks once for the newest delivered order not rated, and not again', (tester) async {
      backend.orders.add(order('o-1'));
      await open(tester, const CustomerOrderHistoryScreen());

      expect(find.byKey(const Key('rating-prompt')), findsOneWidget);
      await tester.tap(find.byKey(const Key('rating-prompt-later')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('rating-prompt')), findsNothing);

      // The next time the app opens: the same order is not asked about.
      RatingPrompt.reset();
      await tester.pumpWidget(const SizedBox());
      await open(tester, const CustomerOrderHistoryScreen());
      expect(find.byKey(const Key('rating-prompt')), findsNothing);
    });

    testWidgets('rating from the prompt sends it and closes', (tester) async {
      backend.orders.add(order('o-1'));
      await open(tester, const CustomerOrderHistoryScreen());

      await tester.tap(find.byKey(const Key('rate-restaurant-4')));
      await tester.pump();
      await tester.tap(find.byKey(const Key('rate-send')));
      await tester.pumpAndSettle();

      expect(cases.sent, [4, null]);
      expect(find.byKey(const Key('rating-prompt')), findsNothing);
      expect(find.text('Thank you for your rating.'), findsOneWidget);
    });

    testWidgets('an order already rated, or too old, is not asked about', (tester) async {
      cases.state = const OrderRatingState(rateable: false, restaurantScore: 5);
      backend.orders.add(order('o-1'));
      await open(tester, const CustomerOrderHistoryScreen());
      expect(find.byKey(const Key('rating-prompt')), findsNothing);

      RatingPrompt.reset();
      RatingPrompt.store = MemoryLocalStore();
      cases.state = const OrderRatingState(rateable: true);
      backend.orders
        ..clear()
        ..add(order('o-old', deliveredAt: DateTime.now().subtract(const Duration(days: 20))));
      await tester.pumpWidget(const SizedBox());
      await open(tester, const CustomerOrderHistoryScreen());
      expect(find.byKey(const Key('rating-prompt')), findsNothing);
    });

    testWidgets('a phone that cannot remember asking is never asked', (tester) async {
      RatingPrompt.store = _BrokenStore();
      backend.orders.add(order('o-1'));
      await open(tester, const CustomerOrderHistoryScreen());
      expect(find.byKey(const Key('rating-prompt')), findsNothing);
    });
  });
}

/// Preferences that cannot be read, like a widget test's.
class _BrokenStore implements LocalStore {
  @override
  Future<String?> getString(String key) => throw StateError('no store');

  @override
  Future<void> setString(String key, String value) => throw StateError('no store');

  @override
  Future<void> remove(String key) => throw StateError('no store');
}
