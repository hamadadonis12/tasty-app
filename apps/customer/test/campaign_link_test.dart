import 'package:customer/domain/models/notification_models.dart';
import 'package:customer/features/rewards/rewards_screen.dart';
import 'package:customer/screens/customer/notifications_screen.dart';
import 'package:customer/screens/customer/offers_screen.dart';
import 'package:customer/screens/customer/restaurant_detail_screen.dart';
import 'package:customer/services/campaign_link.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// Marketing messages in the inbox open where they lead when tapped
/// (close-out, marketing inbox): a restaurant, a dish, an offer or a screen,
/// as set on the admin console (deep_link_type and deep_link_target).
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  tearDown(teardownFakeBackend);

  group('reading the link', () {
    test('each kind the console offers is understood', () {
      expect(
        CampaignLink.fromData({'deep_link_type': 'restaurant', 'deep_link_target': 'r-burger'}),
        const CampaignLink(type: CampaignLinkType.restaurant, target: 'r-burger'),
      );
      expect(CampaignLink.fromData({'deep_link_type': 'dish', 'deep_link_target': ' d-1 '})?.target, 'd-1');
      expect(CampaignLink.fromData({'deep_link_type': 'offer'}),
          const CampaignLink(type: CampaignLinkType.offer, target: ''));
      expect(CampaignLink.fromData({'deep_link_type': 'screen', 'deep_link_target': 'loyalty'})?.type,
          CampaignLinkType.screen);
    });

    test('no link, or a kind this version does not know, is no link', () {
      expect(CampaignLink.fromData(null), isNull);
      expect(CampaignLink.fromData({'type': 'campaign'}), isNull);
      expect(CampaignLink.fromData({'deep_link_type': 'video', 'deep_link_target': 'x'}), isNull);
    });

    test('an inbox message from the server carries its link', () {
      final message = InboxNotification.fromJson({
        'id': 'n-1',
        'type': 'campaign',
        'title': '20% off burgers',
        'body': 'Tonight only',
        'read': false,
        'created_at': '2026-12-12T10:00:00Z',
        'data': {'type': 'campaign', 'deep_link_type': 'restaurant', 'deep_link_target': 'r-burger'},
      });
      expect(message.link, const CampaignLink(type: CampaignLinkType.restaurant, target: 'r-burger'));
    });
  });

  group('tapping a message in the inbox', () {
    InboxNotification campaign(String type, String target) => InboxNotification(
          id: 'n-$type',
          type: 'campaign',
          title: 'A message about $type',
          body: 'Tap to see',
          read: false,
          createdAt: DateTime.now(),
          link: CampaignLink.fromData({'deep_link_type': type, 'deep_link_target': target}),
        );

    Future<void> openInbox(WidgetTester tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 1600));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(theme: TastyTheme.lightTheme, home: const NotificationsScreen()),
      );
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
    }

    Future<void> tap(WidgetTester tester, String text) async {
      await tester.tap(find.text(text));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 600));
    }

    testWidgets('a restaurant link opens that restaurant', (tester) async {
      final backend = FakeBackend()..inbox = [campaign('restaurant', 'r-burger')];
      await signedInSession(backend);
      await openInbox(tester);

      await tap(tester, 'A message about restaurant');

      final page = tester.widget<RestaurantDetailScreen>(find.byType(RestaurantDetailScreen));
      expect(page.restaurant.id, 'r-burger');
      expect(backend.calls, contains('markRead:n-restaurant'));
    });

    testWidgets('a dish link asks where the dish is sold and opens it there', (tester) async {
      final backend = FakeBackend()
        ..inbox = [campaign('dish', 'dish-wrap')]
        ..dishBranches = {'dish-wrap': 'branch-shawar'};
      await signedInSession(backend);
      await openInbox(tester);

      await tap(tester, 'A message about dish');

      expect(backend.calls, contains('dish:dish-wrap'));
      final page = tester.widget<RestaurantDetailScreen>(find.byType(RestaurantDetailScreen));
      expect(page.restaurant.branchId, 'branch-shawar');
      expect(page.openItemId, 'dish-wrap');
    });

    testWidgets('a restaurant that does not deliver here says so', (tester) async {
      final backend = FakeBackend()..inbox = [campaign('dish', 'dish-far')];
      await signedInSession(backend);
      await openInbox(tester);

      await tap(tester, 'A message about dish');

      expect(find.byType(RestaurantDetailScreen), findsNothing);
      expect(find.text('This offer is not available where you are.'), findsOneWidget);
    });

    testWidgets('a screen link opens that screen', (tester) async {
      final backend = FakeBackend()..inbox = [campaign('screen', 'loyalty')];
      await signedInSession(backend);
      await openInbox(tester);

      await tap(tester, 'A message about screen');

      expect(find.byType(CustomerRewardsScreen), findsOneWidget);
    });

    testWidgets('an offer that names no restaurant opens the Offers screen', (tester) async {
      final backend = FakeBackend()..inbox = [campaign('offer', 'WEEKEND20')];
      await signedInSession(backend);
      await openInbox(tester);

      await tap(tester, 'A message about offer');

      expect(find.byType(OffersScreen), findsOneWidget);
    });
  });

  test('a push tapped while the app starts opens once Home is ready', () async {
    final links = CampaignLinks();
    const link = CampaignLink(type: CampaignLinkType.screen, target: 'offers');
    final opened = <CampaignLink>[];
    Future<void> opener(CampaignLink l) async => opened.add(l);

    links.open(link);
    expect(links.hasPending, isTrue);
    expect(opened, isEmpty);

    links.attach(opener);
    expect(opened, [link]);
    expect(links.hasPending, isFalse);

    links.detach(opener);
    links.open(link);
    expect(opened, hasLength(1));
    expect(links.hasPending, isTrue);
  });
}
