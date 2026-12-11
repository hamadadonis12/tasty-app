import 'package:customer/domain/models/engagement_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/features/support/support_screens.dart';
import 'package:customer/screens/customer/help_support_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'catalogue_engagement_test.dart' show FakeEngagement;
import 'support/fake_backend.dart';

/// Writing to support inside the app, keeping the reference and reading the
/// answer (TL-011, TL-012).
void main() {
  CustomerOrder order({required bool active, DateTime? placedAt}) => CustomerOrder(
        id: 'o-1',
        reference: 'TL-ABC123',
        status: active ? 'preparing' : 'delivered',
        isActive: active,
        totalCentimes: 1000000,
        itemCount: 1,
        restaurant: 'Burger Lab',
        placedAt: placedAt,
      );

  group('"My order is late" is offered only when it is', () {
    final now = DateTime(2026, 12, 11, 12);

    test('not a minute after ordering', () {
      expect(lateIsOffered(order(active: true, placedAt: now.subtract(const Duration(minutes: 1))), now: now), isFalse);
    });

    test('once the promised time has passed', () {
      final o = order(active: true, placedAt: now.subtract(const Duration(minutes: 20)));
      expect(lateIsOffered(o, promisedBy: now.subtract(const Duration(minutes: 1)), now: now), isTrue);
      expect(lateIsOffered(o, promisedBy: now.add(const Duration(minutes: 10)), now: now), isFalse);
    });

    test('an hour after ordering when no time was promised', () {
      expect(lateIsOffered(order(active: true, placedAt: now.subtract(const Duration(minutes: 61))), now: now), isTrue);
    });

    test('never for a finished order', () {
      expect(lateIsOffered(order(active: false, placedAt: now.subtract(const Duration(hours: 3))), now: now), isFalse);
      expect(lateIsOffered(null, now: now), isFalse);
    });
  });

  group('screens', () {
    late FakeEngagement engagement;

    setUp(() {
      installFakeBackend(FakeBackend(), signedIn: true);
      engagement = FakeEngagement();
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(config: current.config, session: current.session, engagement: engagement));
    });

    tearDown(teardownFakeBackend);

    Future<void> open(WidgetTester tester, Widget screen) async {
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: screen));
      await tester.pumpAndSettle();
    }

    testWidgets('every missing part is shown at once, under its field', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      await open(tester, const ContactSupportScreen());

      await tester.tap(find.byKey(const Key('support-send')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('support-topic-error')), findsOneWidget);
      expect(find.text('Tell us what happened.'), findsOneWidget);
      expect(engagement.requests, isEmpty);
    });

    testWidgets('a message about an order gives a reference that stays on screen', (tester) async {
      await CustomerServices.instance.session.bootstrap();
      final about = order(active: false, placedAt: DateTime.now().subtract(const Duration(days: 1)));
      await open(tester, ContactSupportScreen(order: about));

      // A delivered order cannot be "late".
      expect(find.byKey(const Key('support-topic-order_late')), findsNothing);

      await tester.tap(find.byKey(const Key('support-topic-order_wrong')));
      await tester.enterText(find.byKey(const Key('support-message')), 'The fries were missing.');
      await tester.tap(find.byKey(const Key('support-send')));
      await tester.pumpAndSettle();

      expect(engagement.lastTopic, 'order_wrong');
      expect(engagement.lastOrderId, 'o-1');
      expect(find.byKey(const Key('support-sent')), findsOneWidget);
      expect(find.textContaining('SC-TEST0001'), findsWidgets);
      expect(find.text('The fries were missing.'), findsOneWidget);
    });

    testWidgets('My requests lists them, with support\'s answers in each', (tester) async {
      engagement.requests.add(const SupportRequest(
        id: 'case-9',
        reference: 'SC-REPLIED1',
        topic: 'payment',
        status: 'acknowledged',
        replies: 1,
        messages: [
          SupportMessage(fromSupport: false, body: 'I was charged twice.'),
          SupportMessage(fromSupport: true, body: 'We refunded the second payment.'),
        ],
      ));
      await CustomerServices.instance.session.bootstrap();

      await open(tester, const SupportRequestsScreen());
      expect(find.textContaining('SC-REPLIED1'), findsOneWidget);
      expect(find.textContaining('1 reply'), findsOneWidget);

      await tester.tap(find.byKey(const Key('support-request-case-9')));
      await tester.pumpAndSettle();
      expect(find.text('We refunded the second payment.'), findsOneWidget);
      expect(find.text('TastyLife support'), findsOneWidget);
    });

    testWidgets('Help shows the full phone number and email, and the way to write', (tester) async {
      await open(tester, const HelpSupportScreen());

      expect(find.text('+243 89 700 5500'), findsOneWidget);
      expect(find.text('support@tastylife.cd'), findsOneWidget);
      expect(find.byKey(const Key('help-send-message')), findsOneWidget);
      expect(find.byKey(const Key('help-my-requests')), findsOneWidget);
    });

    testWidgets('help answers are searched in their text too, and none says "demo"', (tester) async {
      await open(tester, const HelpSupportScreen());

      await tester.enterText(find.byType(TextField).first, 'refund');
      await tester.pumpAndSettle();
      expect(find.text('How do refunds work?'), findsOneWidget);

      await tester.enterText(find.byType(TextField).first, 'demo');
      await tester.pumpAndSettle();
      expect(find.textContaining('0 matches'), findsOneWidget);
    });
  });
}
