import 'dart:io';

import 'package:driver/features/dashboard/dashboard_screen.dart';
import 'package:driver/services/offer_alert_settings.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/harness.dart';

/// A new delivery offer that a driver cannot miss (RM-47).
///
/// The offer push reaches Android as data (apps/push-notifications), and the
/// app's own Android code builds a notification that rings until answered
/// and opens full screen. Little of that runs in a Dart test, so what can be
/// checked is checked here: the native side is declared, it reads what the
/// push service writes, and the dashboard says when Android would keep an
/// offer quiet.
void main() {
  final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
  final kotlin = File('android/app/src/main/kotlin/com/tastylife/driver/OfferAlerts.kt').readAsStringSync();

  group('Android declarations', () {
    test('may vibrate, and open an offer full screen on a locked phone', () {
      expect(manifest, contains('<uses-permission android:name="android.permission.VIBRATE"/>'));
      expect(manifest, contains('<uses-permission android:name="android.permission.USE_FULL_SCREEN_INTENT"/>'));
      expect(manifest, contains('<uses-permission android:name="android.permission.POST_NOTIFICATIONS"/>'));
    });

    test('only the offer screen shows over the lock screen, and only the app opens it (security review M4)', () {
      final offerScreen = RegExp(r'<activity\s+android:name="\.OfferActivity"\s+android:exported="false"');
      expect(manifest, matches(offerScreen));

      final mainActivity = File('android/app/src/main/kotlin/com/tastylife/driver/MainActivity.kt').readAsStringSync();
      expect(mainActivity, isNot(contains('setShowWhenLocked')));
      expect(mainActivity, isNot(contains('FLAG_SHOW_WHEN_LOCKED')));

      final offerActivity = File('android/app/src/main/kotlin/com/tastylife/driver/OfferActivity.kt').readAsStringSync();
      expect(offerActivity, contains('requestDismissKeyguard'));
      expect(kotlin, contains('Intent(context, OfferActivity::class.java)'));
    });

    test('a newer offer replaces the one on the lock screen, with its own timer (NF-164)', () {
      expect(manifest, matches(RegExp(r'android:name="\.OfferActivity"[^>]*android:launchMode="singleTop"')));
      final offerActivity = File('android/app/src/main/kotlin/com/tastylife/driver/OfferActivity.kt').readAsStringSync();
      final onNewIntent = RegExp(r'override fun onNewIntent\(intent: Intent\) \{[\s\S]*?setIntent\(intent\)[\s\S]*?show\(\)');
      expect(offerActivity, matches(onNewIntent));
      // The old offer's timer is dropped before the new one is set.
      expect(offerActivity, matches(RegExp(r'handler\.removeCallbacksAndMessages\(null\)\s+val ttlSeconds')));
    });

    test('hears offer pushes with the app closed, the way Firebase does', () {
      final receiver = RegExp(
        r'<receiver\s+android:name="\.OfferPushReceiver"\s+android:exported="true"\s+'
        r'android:permission="com\.google\.android\.c2dm\.permission\.SEND">\s*<intent-filter>\s*'
        r'<action android:name="com\.google\.android\.c2dm\.intent\.RECEIVE"/>',
      );
      expect(manifest, matches(receiver));
    });

    test('other notifications go on the "Delivery updates" channel, with a status bar icon', () {
      expect(
        manifest,
        matches(RegExp(r'default_notification_channel_id"\s+android:value="driver_updates"')),
      );
      expect(kotlin, contains('const val UPDATES_CHANNEL = "driver_updates"'));
      expect(manifest, contains('@drawable/ic_notification'));
      expect(File('android/app/src/main/res/drawable/ic_notification.xml').existsSync(), isTrue);
    });

    test('the channel names are in English and French', () {
      for (final folder in ['values', 'values-fr', 'values-ln']) {
        final strings = File('android/app/src/main/res/$folder/strings.xml').readAsStringSync();
        for (final name in ['offers_channel_name', 'offers_channel_description', 'updates_channel_name', 'offer_fallback_title', 'offer_unlock_to_answer']) {
          expect(strings, contains('name="$name"'), reason: '$folder: $name');
        }
      }
      expect(File('android/app/src/main/res/values-fr/strings.xml').readAsStringSync(), contains('Offres de livraison'));
    });
  });

  group('the push service and the app agree', () {
    final sender = File('../push-notifications/src/senders/fcm.ts').readAsStringSync();
    final types = File('../push-notifications/src/senders/types.ts').readAsStringSync();

    test('on the offers channel', () {
      expect(types, contains("OFFER_CHANNEL = 'delivery_offers'"));
      expect(kotlin, contains('const val OFFERS_CHANNEL = "delivery_offers"'));
    });

    test('on what an offer is, and the data it carries', () {
      expect(types, contains("data.type === 'offer.created'"));
      expect(kotlin, contains('OFFER_TYPE = "offer.created"'));

      for (final key in ['title', 'body', 'ttl_seconds']) {
        expect(sender, contains(key));
        expect(kotlin, contains('extras.getString("$key")'), reason: key);
      }
    });
  });

  group('the dashboard warns when an offer could not ring', () {
    const channel = MethodChannel('tastylife/offer_alerts');
    late List<String> calls;

    void answer(Map<String, bool> status) {
      calls = [];
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(channel, (call) async {
        calls.add(call.method);
        return call.method == 'status' ? status : true;
      });
      addTearDown(
        () => TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(channel, null),
      );
    }

    Future<void> show(WidgetTester tester) async {
      await mount(
        tester,
        const Scaffold(body: OfferAlertCheck()),
        session: buildSession(FakeDriverRepository()),
      );
      await tester.pumpAndSettle();
    }

    testWidgets('nothing when offers can ring and open full screen', (tester) async {
      answer({'notifications': true, 'fullScreen': true});
      await show(tester);

      expect(find.byKey(const Key('offer-alerts-check')), findsNothing);
    });

    testWidgets('notifications turned off: says so and opens the settings', (tester) async {
      answer({'notifications': false, 'fullScreen': true});
      await show(tester);

      expect(find.textContaining('Notifications are off'), findsOneWidget);
      await tester.tap(find.byKey(const Key('offer-alerts-settings')));
      expect(calls, contains('openSettings'));
    });

    testWidgets('Android 14 without full screen: asks for it', (tester) async {
      answer({'notifications': true, 'fullScreen': false});
      await show(tester);

      expect(find.textContaining('light up your screen'), findsOneWidget);
      expect(find.text('Allow full screen'), findsOneWidget);
    });

    testWidgets('no native side (an iPhone, a test): nothing', (tester) async {
      await show(tester);

      expect(find.byKey(const Key('offer-alerts-check')), findsNothing);
    });

    test('anything but Android reports all is well', () async {
      debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
      addTearDown(() => debugDefaultTargetPlatformOverride = null);

      expect((await const OfferAlertSettings().status()).needsAttention, isFalse);
    });
  });
}
