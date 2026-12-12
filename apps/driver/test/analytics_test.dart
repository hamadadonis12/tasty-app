import 'dart:io';

import 'package:driver/core/result.dart';
import 'package:driver/features/privacy/analytics_consent.dart';
import 'package:driver/features/privacy/driver_privacy.dart';
import 'package:driver/services/analytics.dart';
import 'package:driver/services/crash_reporting.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tastylife_push/tastylife_push.dart' show FirebaseSettings;

import 'support/fake_repository.dart';
import 'support/harness.dart';

/// Crash reports and product analytics in the driver app (close-out B3):
/// analytics only with the driver's yes, never personal data, crash reports
/// from release builds only.
class _RecordingSink implements AnalyticsSink {
  final sent = <(String, Map<String, Object>)>[];
  final collection = <bool>[];
  final users = <String?>[];
  var forgotten = 0;

  @override
  Future<void> setCollection(bool on) async => collection.add(on);

  @override
  Future<void> forget() async => forgotten++;

  @override
  Future<void> send(String name, Map<String, Object> parameters) async => sent.add((name, parameters));

  @override
  Future<void> setUser(String? code) async => users.add(code);

  List<String> get names => [for (final (name, _) in sent) name];
}

class _FakePrivacy implements DriverPrivacyRepository {
  _FakePrivacy({this.answered = false, this.given = false, this.needsReview = false});

  bool answered;
  bool given;
  bool needsReview;
  final saved = <Map<String, bool>>[];

  List<DriverConsent> get _choices => [
        DriverConsent(purpose: 'analytics', given: given, answered: answered, needsReview: needsReview),
      ];

  @override
  Future<Result<List<DriverConsent>>> load() async => Success(_choices);

  @override
  Future<Result<List<DriverConsent>>> save(Map<String, bool> answers) async {
    saved.add(answers);
    answered = true;
    given = answers['analytics'] ?? given;
    return Success(_choices);
  }
}

void main() {
  late Analytics analytics;
  late _RecordingSink sink;

  setUp(() {
    analytics = Analytics();
    sink = _RecordingSink();
  });

  group('the facade respects consent', () {
    test('a yes sends events; a no sends and keeps nothing', () async {
      await analytics.attach(sink, allowed: true);
      analytics.track(AnalyticsEvent.goOnline);
      expect(sink.names, ['go_online']);

      await analytics.setAllowed(false);
      analytics.track(AnalyticsEvent.goOffline);
      expect(sink.names, ['go_online']);
      expect(sink.forgotten, 1);
      expect(analytics.waiting, isEmpty);
    });

    test('sign-up steps taken before the question wait, and go only after a yes', () async {
      await analytics.attach(sink, allowed: null);
      analytics.track(AnalyticsEvent.signUpStart);
      analytics.track(AnalyticsEvent.signUpCodeSent, {'vehicle': 'moto'});
      analytics.track(AnalyticsEvent.signUpComplete);
      expect(sink.sent, isEmpty);

      await analytics.setAllowed(true);
      expect(sink.names, ['sign_up_start', 'sign_up_code_sent', 'sign_up_complete']);
    });

    test('a no throws the waiting steps away', () async {
      await analytics.attach(sink, allowed: null);
      analytics.track(AnalyticsEvent.signUpStart);
      await analytics.setAllowed(false);
      await analytics.setAllowed(true);
      expect(sink.sent, isEmpty);
    });

    test('the driver code goes to Firebase only with a yes', () async {
      await analytics.attach(sink, allowed: null);
      await analytics.setUser('abc');
      expect(sink.users, isEmpty);

      await analytics.setAllowed(true);
      expect(sink.users, ['abc']);

      await analytics.setAllowed(false);
      expect(sink.users.last, isNull);
    });

    test('an offer shown on a rebuilt screen counts once', () async {
      await analytics.attach(sink, allowed: true);
      for (var i = 0; i < 3; i++) {
        analytics.trackOnce(AnalyticsEvent.offerShown, 'o1', {'offer_id': 'o1'});
      }
      expect(sink.names, ['offer_shown']);
    });

    test('debug builds and tests never start Firebase Analytics', () async {
      expect(await Analytics.start(consent: () async => true), isFalse);
    });
  });

  group('no personal data', () {
    const personal = [
      'name', 'phone', 'email', 'address', 'lat', 'lng', 'latitude', 'longitude', 'location', 'password', 'token',
      'code', 'plate', 'model', 'licence', 'comment', 'user_id', 'driver_id',
    ];

    test('no allowed parameter is personal', () {
      for (final key in Analytics.allowedParameters) {
        for (final word in personal) {
          expect(key.split('_').contains(word) || key == word, isFalse, reason: '$key looks personal ($word)');
        }
      }
    });

    test('personal or unknown parameters are left out', () async {
      await analytics.attach(sink, allowed: true);
      analytics.track(AnalyticsEvent.signUpCodeSent, {'vehicle': 'moto', for (final key in personal) key: 'x'});
      expect(sink.sent.single.$2, {'vehicle': 'moto'});
    });

    test('the driver id is never sent as it is', () {
      final code = CrashReporting.pseudonymousId('42');
      expect(code, hasLength(32));
      expect(code, isNot('42'));
      expect(CrashReporting.pseudonymousId('42'), code);
      expect(CrashReporting.pseudonymousId('43'), isNot(code));
    });
  });

  group('the answer', () {
    late DriverPrivacyRepository? savedRepository;
    late AnalyticsConsentStore savedStore;
    late Analytics savedAnalytics;

    setUp(() {
      savedRepository = DriverPrivacy.repository;
      savedStore = AnalyticsConsent.store;
      savedAnalytics = Analytics.instance;
      AnalyticsConsent.store = MemoryAnalyticsConsentStore();
      AnalyticsConsent.needsAnswer.value = false;
      Analytics.instance = analytics;
    });

    tearDown(() {
      DriverPrivacy.repository = savedRepository;
      AnalyticsConsent.store = savedStore;
      Analytics.instance = savedAnalytics;
      AnalyticsConsent.needsAnswer.value = false;
    });

    test("the account's answer is kept on the phone and applied", () async {
      DriverPrivacy.repository = _FakePrivacy(answered: true, given: true);
      await analytics.attach(sink, allowed: null);

      await AnalyticsConsent.sync();

      expect(analytics.allowed, isTrue);
      expect(await AnalyticsConsent.stored(), isTrue);
      expect(AnalyticsConsent.needsAnswer.value, isFalse);
    });

    test('an answer given on this phone goes to an account without one', () async {
      final privacy = _FakePrivacy();
      DriverPrivacy.repository = privacy;
      AnalyticsConsent.store = MemoryAnalyticsConsentStore('no');

      await AnalyticsConsent.sync();

      expect(privacy.saved.single, {'analytics': false});
      expect(AnalyticsConsent.needsAnswer.value, isFalse);
    });

    test('with no answer anywhere, the driver is asked', () async {
      DriverPrivacy.repository = _FakePrivacy();
      await AnalyticsConsent.sync();
      expect(AnalyticsConsent.needsAnswer.value, isTrue);
    });

    test('a yes to an older wording sends nothing until asked again', () async {
      DriverPrivacy.repository = _FakePrivacy(answered: true, given: true, needsReview: true);
      await analytics.attach(sink, allowed: true);

      await AnalyticsConsent.sync();
      analytics.track(AnalyticsEvent.goOnline);

      expect(sink.sent, isEmpty);
      expect(AnalyticsConsent.needsAnswer.value, isTrue);
    });

    testWidgets('the dashboard asks once, and "No thanks" is saved and applied', (tester) async {
      final privacy = _FakePrivacy();
      DriverPrivacy.repository = privacy;
      await analytics.attach(sink, allowed: null);
      AnalyticsConsent.needsAnswer.value = true;

      await mount(
        tester,
        const AnalyticsConsentPrompt(child: Scaffold(body: Text('dashboard'))),
        session: buildSession(FakeDriverRepository()),
      );
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('analytics-consent')), findsOneWidget);
      expect(find.text('Help improve the app?'), findsOneWidget);
      expect(find.text('Yes, share'), findsOneWidget);

      await tester.tap(find.byKey(const Key('analytics-consent-no')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('analytics-consent')), findsNothing);
      expect(privacy.saved.single, {'analytics': false});
      expect(analytics.allowed, isFalse);
      expect(await AnalyticsConsent.stored(), isFalse);
    });
  });

  group('crash reports', () {
    const settings = FirebaseSettings(
      projectId: 'tastylife-test',
      messagingSenderId: '123',
      androidApiKey: 'test-key',
      androidAppId: '1:123:android:abc',
      iosApiKey: '',
      iosAppId: '',
      iosBundleId: '',
    );

    test('stay off in a debug build and in tests', () async {
      final before = FlutterError.onError;
      expect(await CrashReporting.start(settings: settings, platform: TargetPlatform.android), isFalse);
      expect(FlutterError.onError, same(before));
    });

    test('stay off in a release build without Firebase settings', () async {
      final before = FlutterError.onError;
      expect(await CrashReporting.start(release: true, settings: settings, platform: TargetPlatform.iOS), isFalse);
      expect(FlutterError.onError, same(before));
    });

    test('an error caught by the zone with reporting off does not throw', () {
      expect(() => CrashReporting.recordZoneError(StateError('test'), StackTrace.current), returnsNormally);
    });

    test('main runs the app inside a guarded zone', () {
      final main = File('lib/main.dart').readAsStringSync();
      expect(main, contains('runZonedGuarded(_start, CrashReporting.recordZoneError)'));
      expect(main, contains('await CrashReporting.start();'));
    });
  });

  group('the native SDKs wait to be turned on', () {
    test('Android: Crashlytics and analytics off, no build id required, no advertising id', () {
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
      expect(manifest, matches(RegExp(r'android:name="firebase_crashlytics_collection_enabled"\s+android:value="false"')));
      expect(manifest, matches(RegExp(r'android:name="firebase_analytics_collection_enabled"\s+android:value="false"')));
      expect(manifest, matches(RegExp(r'android:name="google_analytics_adid_collection_enabled"\s+android:value="false"')));
      expect(manifest, matches(RegExp(r'android:name="com.google.android.gms.permission.AD_ID"\s+tools:node="remove"')));

      final resources = File('android/app/src/main/res/values/crashlytics.xml').readAsStringSync();
      expect(resources, contains('<bool name="com.crashlytics.RequireBuildId">false</bool>'));

      // Firebase starts from google-services.json, as in the customer app.
      final gradle = File('android/app/build.gradle.kts').readAsStringSync();
      expect(gradle, contains('"com.tastylife.driver"'));
      expect(gradle, contains('resValue("string", name, value)'));
    });

    test('iPhone: Crashlytics and analytics off', () {
      final plist = File('ios/Runner/Info.plist').readAsStringSync();
      expect(plist, matches(RegExp(r'<key>FirebaseCrashlyticsCollectionEnabled</key>\s*<false/>')));
      expect(plist, matches(RegExp(r'<key>FIREBASE_ANALYTICS_COLLECTION_ENABLED</key>\s*<false/>')));
      expect(plist, matches(RegExp(r'<key>GOOGLE_ANALYTICS_IDFV_COLLECTION_ENABLED</key>\s*<false/>')));
    });
  });

  test('every event and parameter is documented in docs/events/client-events.md', () {
    final doc = File('../../docs/events/client-events.md').readAsStringSync();
    for (final event in AnalyticsEvent.values) {
      expect(event.wireName, matches(RegExp(r'^[a-z][a-z0-9_]{0,39}$')));
      expect(doc, contains('`${event.wireName}`'), reason: event.wireName);
    }
    for (final key in Analytics.allowedParameters) {
      expect(doc, contains('`$key`'), reason: key);
    }
  });
}
