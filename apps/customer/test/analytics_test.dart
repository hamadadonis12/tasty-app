import 'dart:io';

import 'package:customer/features/privacy/consent_gate.dart';
import 'package:customer/services/analytics.dart';
import 'package:customer/state/local_store.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';

/// Product analytics only with the customer's yes, and never personal data
/// (close-out B3).
class _RecordingSink implements AnalyticsSink {
  final sent = <(String, Map<String, Object>)>[];
  final collection = <bool>[];
  var forgotten = 0;

  @override
  Future<void> setCollection(bool on) async => collection.add(on);

  @override
  Future<void> forget() async => forgotten++;

  @override
  Future<void> send(String name, Map<String, Object> parameters) async => sent.add((name, parameters));

  List<String> get names => [for (final (name, _) in sent) name];
}

void main() {
  late Analytics analytics;
  late _RecordingSink sink;

  setUp(() {
    analytics = Analytics();
    sink = _RecordingSink();
  });

  group('consent', () {
    test('a yes sends events', () async {
      await analytics.attach(sink, allowed: true);
      analytics.track(AnalyticsEvent.viewRestaurant, {'restaurant_id': 'r1'});

      expect(sink.collection, [true]);
      expect(sink.sent.single.$1, 'view_restaurant');
      expect(sink.sent.single.$2, {'restaurant_id': 'r1'});
    });

    test('a no sends nothing and keeps nothing', () async {
      await analytics.attach(sink, allowed: false);
      analytics.track(AnalyticsEvent.appOpen);
      analytics.track(AnalyticsEvent.addToBag, {'item_id': 'i1'});

      expect(sink.sent, isEmpty);
      expect(sink.collection, [false]);
      expect(analytics.waiting, isEmpty);
    });

    test('while unanswered, events wait in memory and go only after a yes', () async {
      await analytics.attach(sink, allowed: null);
      analytics.track(AnalyticsEvent.appOpen);
      analytics.track(AnalyticsEvent.viewRestaurant, {'restaurant_id': 'r1'});

      expect(sink.sent, isEmpty);
      expect(sink.collection, isEmpty);
      expect(analytics.waiting, ['app_open', 'view_restaurant']);

      await analytics.setAllowed(true);
      expect(sink.names, ['app_open', 'view_restaurant']);
      expect(analytics.waiting, isEmpty);
    });

    test('a no after waiting throws the waiting events away', () async {
      await analytics.attach(sink, allowed: null);
      analytics.track(AnalyticsEvent.appOpen);
      await analytics.setAllowed(false);
      await analytics.setAllowed(true);

      expect(sink.sent, isEmpty);
    });

    test('no more than maxWaiting events wait', () async {
      await analytics.attach(sink, allowed: null);
      for (var i = 0; i < Analytics.maxWaiting + 10; i++) {
        analytics.track(AnalyticsEvent.search, {'results': i});
      }
      expect(analytics.waiting, hasLength(Analytics.maxWaiting));
    });

    test('changing a yes to a no stops events and deletes the analytics id', () async {
      await analytics.attach(sink, allowed: true);
      analytics.track(AnalyticsEvent.appOpen);
      await analytics.setAllowed(false);
      analytics.track(AnalyticsEvent.placeOrder, {'order_id': 'o1'});

      expect(sink.names, ['app_open']);
      expect(sink.collection, [true, false]);
      expect(sink.forgotten, 1);
    });

    test('the answer in Privacy choices reaches analytics at once', () async {
      final saved = Analytics.instance;
      addTearDown(() => Analytics.instance = saved);
      Analytics.instance = analytics;
      final savedStore = ConsentPrompts.store;
      addTearDown(() => ConsentPrompts.store = savedStore);
      ConsentPrompts.store = MemoryLocalStore();
      await analytics.attach(sink, allowed: null);

      await ConsentPrompts.rememberAnalytics(true);
      expect(analytics.allowed, isTrue);
      await ConsentPrompts.rememberAnalytics(false);
      expect(analytics.allowed, isFalse);
    });

    test('debug builds and tests never start Firebase Analytics', () async {
      expect(await Analytics.start(consent: () async => true), isFalse);
      // A release build without Firebase settings does not start either.
      expect(await Analytics.start(consent: () async => true, release: true, platform: TargetPlatform.iOS), isFalse);
    });

    test('trackOnce sends once per key', () async {
      await analytics.attach(sink, allowed: true);
      analytics.trackOnce(AnalyticsEvent.orderDelivered, 'o1', {'order_id': 'o1'});
      analytics.trackOnce(AnalyticsEvent.orderDelivered, 'o1', {'order_id': 'o1'});
      analytics.trackOnce(AnalyticsEvent.orderDelivered, 'o2', {'order_id': 'o2'});

      expect(sink.names, ['order_delivered', 'order_delivered']);
    });
  });

  group('no personal data', () {
    const personal = [
      'name',
      'first_name',
      'phone',
      'email',
      'address',
      'lat',
      'lng',
      'latitude',
      'longitude',
      'location',
      'password',
      'token',
      'code',
      'comment',
      'note',
      'instructions',
      'search_term',
      'query',
      'user_id',
      'customer_id',
    ];

    test('no allowed parameter is personal', () {
      for (final key in Analytics.allowedParameters) {
        // How many characters were typed ("query_length") is a count, not
        // the text: it says nothing about the person.
        if (key.endsWith('_length')) continue;
        for (final word in personal) {
          expect(key.split('_').contains(word) || key == word, isFalse, reason: '$key looks personal ($word)');
        }
      }
    });

    test('personal or unknown parameters are left out', () async {
      await analytics.attach(sink, allowed: true);
      analytics.track(AnalyticsEvent.placeOrder, {
        'order_id': 'o1',
        for (final key in personal) key: 'x',
      });

      expect(sink.sent.single.$2, {'order_id': 'o1'});
    });

    test('values are cut, converted or left out', () {
      final clean = Analytics.cleanParameters({
        'reason': 'x' * 150,
        'no_results': true,
        'value': 12.5,
        'items': 3,
        'source': '',
        'method': null,
        'branch_id': const ['not', 'a', 'value'],
      });

      expect(clean, {'reason': 'x' * 100, 'no_results': 1, 'value': 12.5, 'items': 3});
    });
  });

  group('event names', () {
    // Names Firebase keeps for itself, and refuses from apps.
    const reserved = {
      'ad_activeview', 'ad_click', 'ad_exposure', 'ad_query', 'ad_reward', 'adunit_exposure', 'app_background',
      'app_clear_data', 'app_exception', 'app_remove', 'app_store_refund', 'app_store_subscription_cancel',
      'app_store_subscription_convert', 'app_store_subscription_renew', 'app_uninstall', 'app_update',
      'app_upgrade', 'dynamic_link_app_open', 'dynamic_link_app_update', 'dynamic_link_first_open', 'error',
      'first_open', 'first_visit', 'in_app_purchase', 'notification_dismiss', 'notification_foreground',
      'notification_open', 'notification_receive', 'os_update', 'session_start', 'session_start_with_rollout',
      'user_engagement',
    };

    test('are short, lower case and not kept by Firebase', () {
      for (final event in AnalyticsEvent.values) {
        expect(event.wireName, matches(RegExp(r'^[a-z][a-z0-9_]{0,39}$')));
        expect(reserved, isNot(contains(event.wireName)));
      }
    });

    test('every event is documented in docs/events/client-events.md', () {
      final doc = File('../../docs/events/client-events.md').readAsStringSync();
      for (final event in AnalyticsEvent.values) {
        expect(doc, contains('`${event.wireName}`'), reason: event.wireName);
      }
      for (final key in Analytics.allowedParameters) {
        expect(doc, contains('`$key`'), reason: key);
      }
    });
  });

  group('the native SDKs collect nothing on their own', () {
    test('Android: analytics and advertising id off, no AD_ID permission', () {
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
      expect(manifest, matches(RegExp(r'android:name="firebase_analytics_collection_enabled"\s+android:value="false"')));
      expect(manifest, matches(RegExp(r'android:name="google_analytics_adid_collection_enabled"\s+android:value="false"')));
      expect(
        manifest,
        matches(RegExp(r'android:name="google_analytics_default_allow_ad_personalization_signals"\s+android:value="false"')),
      );
      expect(manifest, matches(RegExp(r'android:name="com.google.android.gms.permission.AD_ID"\s+tools:node="remove"')));
    });

    test('iPhone: analytics and advertising signals off', () {
      final plist = File('ios/Runner/Info.plist').readAsStringSync();
      expect(plist, matches(RegExp(r'<key>FIREBASE_ANALYTICS_COLLECTION_ENABLED</key>\s*<false/>')));
      expect(plist, matches(RegExp(r'<key>GOOGLE_ANALYTICS_DEFAULT_ALLOW_AD_PERSONALIZATION_SIGNALS</key>\s*<false/>')));
      expect(plist, matches(RegExp(r'<key>GOOGLE_ANALYTICS_IDFV_COLLECTION_ENABLED</key>\s*<false/>')));
    });
  });
}
