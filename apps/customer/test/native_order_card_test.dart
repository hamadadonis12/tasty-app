import 'dart:io';

import 'package:customer/services/live_activity.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:customer/services/order_widget.dart';
import 'package:flutter_test/flutter_test.dart';

/// The order card's native halves, read as files.
///
/// The Swift and Kotlin sides cannot be compiled or run here, and a name that
/// differs between Dart, Swift, Kotlin and the API fails silently on a phone:
/// the card simply never appears, or a server update stops decoding. So the
/// names that must agree are checked to agree.
void main() {
  String read(String path) => File(path).readAsStringSync();

  // The Live Activity's content state (Live Activity v2): what the app and
  // the API send, what Swift decodes and what Android stores.
  const stateFields = [
    'restaurant', 'headline', 'status', 'step', 'stepFraction', 'etaFrom', 'etaTo', 'onTime',
    'driverName', 'vehicleModel', 'plate', 'driverAvatar', 'reference', 'deepLink',
  ];

  test('the Live Activity state has the same fields, in the same order, in Dart, Swift and the API', () {
    final swift = read('ios/Shared/OrderActivityAttributes.swift');
    final dart = read('lib/services/live_order_card.dart');
    // contentState only: pushData (order pushes, above it) also writes
    // 'status' =>, 'restaurant' => and others, in its own order.
    final apiFile = read('../api/app/Application/Notifications/LiveActivities.php');
    final api = apiFile.substring(apiFile.indexOf('function contentState('));
    final kotlin = read('android/app/src/main/kotlin/com/tastylife/customer/MainActivity.kt');

    for (final field in stateFields) {
      expect(swift, contains('var $field:'), reason: 'Swift OrderCardState lacks $field');
      expect(swift, anyOf(contains('map["$field"]'), contains('text("$field")')), reason: 'OrderCardState.from does not read $field');
      expect(dart, contains("'$field':"), reason: 'toActivityState lacks $field');
      expect(api, contains("'$field' =>"), reason: 'LiveActivities::contentState lacks $field');
    }

    // The same order: the API's test compares its keys with this list too.
    int at(String source, String field, String pattern) => source.indexOf(pattern.replaceAll('#', field));
    for (var i = 1; i < stateFields.length; i++) {
      expect(at(dart, stateFields[i - 1], "'#':"), lessThan(at(dart, stateFields[i], "'#':")), reason: 'Dart order at ${stateFields[i]}');
      expect(at(api, stateFields[i - 1], "'#' =>"), lessThan(at(api, stateFields[i], "'#' =>")), reason: 'API order at ${stateFields[i]}');
    }

    // Android keeps the fields its card draws, by the same names.
    for (final field in stateFields.where((f) => f != 'driverAvatar')) {
      expect(kotlin, contains('"$field"'), reason: 'MainActivity.kt does not read $field');
    }
  });

  test('the card is started with the logos and its own words, which Swift reads', () {
    final bridge = read('ios/Runner/LiveActivityBridge.swift');
    final dart = read('lib/services/live_activity.dart');
    for (final key in ['logoAsset', 'appLogoAsset', 'labels']) {
      expect(dart, contains("'$key':"));
      expect(bridge, contains('args["$key"]'));
    }
    final card = read('ios/OrderWidgets/OrderCardView.swift');
    for (final label in LiveActivityMirror.labels().keys) {
      expect('$card${read('ios/OrderWidgets/OrderLiveActivity.swift')}', contains('label("$label"'), reason: 'the card never shows label $label');
    }
    // A label the app sends in English has a French fallback in the widget.
    final english = read('ios/OrderWidgets/en.lproj/Localizable.strings');
    final french = read('ios/OrderWidgets/fr.lproj/Localizable.strings');
    for (final key in RegExp(r'^"([^"]+)" =', multiLine: true).allMatches(english).map((m) => m.group(1)!)) {
      expect(french, contains('"$key" ='), reason: '$key has no French in the widget');
    }
  });

  test('the channels and their calls are the same on both sides', () {
    final bridge = read('ios/Runner/LiveActivityBridge.swift');
    final kotlin = read('android/app/src/main/kotlin/com/tastylife/customer/MainActivity.kt');

    expect(bridge, contains('"${LiveActivityMirror.channelName}"'));
    for (final method in ['isSupported', 'start', 'update', 'end', 'appGroup', 'pushToken', 'ended']) {
      expect(bridge, contains('"$method"'), reason: 'LiveActivityBridge.swift does not handle $method');
    }

    expect(bridge, contains('"${OrderWidgetMirror.channelName}"'));
    expect(kotlin, contains('"${OrderWidgetMirror.channelName}"'));
    for (final method in ['update', 'clear']) {
      expect(kotlin, contains('"$method" ->'), reason: 'MainActivity.kt does not handle $method');
    }

    // Registered with the app's engine.
    expect(read('ios/Runner/AppDelegate.swift'), contains('LiveActivityBridge.shared.attach'));
  });

  test('the iPhone app declares Live Activities, the link scheme and the shared App Group', () {
    final plist = read('ios/Runner/Info.plist');
    expect(plist, contains('<key>NSSupportsLiveActivities</key>'));
    expect(plist, contains('<string>tastylife</string>'));
    expect(plist, contains('<key>FlutterDeepLinkingEnabled</key>'));

    expect(read('ios/OrderWidgets/Info.plist'), contains('com.apple.widgetkit-extension'));
  });

  test('the App Group and the bundle ids come from one place, ios/Flutter/AppGroup.xcconfig', () {
    final xcconfig = read('ios/Flutter/AppGroup.xcconfig');
    String setting(String name) =>
        RegExp('^$name = (.+)\$', multiLine: true).firstMatch(xcconfig)?.group(1)?.trim() ?? '';

    // The iPhone app is com.hagobsarkissian.tastylife (Android stays
    // com.tastylife.customer); the group and the widget follow it.
    expect(setting('CUSTOMER_BUNDLE_ID'), 'com.hagobsarkissian.tastylife');
    expect(setting('APP_GROUP_ID'), r'group.$(CUSTOMER_BUNDLE_ID)');
    expect(setting('WIDGET_BUNDLE_ID'), r'$(CUSTOMER_BUNDLE_ID).OrderWidgets');
    final group = 'group.${setting('CUSTOMER_BUNDLE_ID')}';

    // Both targets get the settings: the app through Debug/Release.xcconfig.
    for (final config in ['ios/Flutter/Debug.xcconfig', 'ios/Flutter/Release.xcconfig']) {
      expect(read(config), contains('#include "AppGroup.xcconfig"'), reason: config);
    }

    // Entitlements and Info.plist take it from the setting, never a copy.
    for (final file in [
      'ios/Runner/Runner.entitlements',
      'ios/OrderWidgets/OrderWidgets.entitlements',
      'ios/Runner/Info.plist',
      'ios/OrderWidgets/Info.plist',
    ]) {
      final text = read(file);
      expect(text, contains(r'<string>$(APP_GROUP_ID)</string>'), reason: file);
      expect(text, isNot(contains('group.com.')), reason: '$file has a written-out App Group');
    }
    for (final plist in ['ios/Runner/Info.plist', 'ios/OrderWidgets/Info.plist']) {
      expect(read(plist), contains('<key>TastyLifeAppGroupId</key>'), reason: plist);
    }

    // Swift reads that Info.plist key; its fallback and Dart's are the same.
    final swift = read('ios/Shared/OrderActivityAttributes.swift');
    expect(swift, contains('infoPlistKey = "TastyLifeAppGroupId"'));
    expect(swift, contains('defaultId = "$group"'));
    expect(LiveActivityMirror.defaultAppGroupId, group);

    // The server sends the card's updates to the same app.
    final bundle = setting('CUSTOMER_BUNDLE_ID');
    expect(read('../push-notifications/src/config.ts'), contains("DEFAULT_CUSTOMER_BUNDLE_ID = '$bundle'"));
    expect(read('../../deploy/compose.yml'), contains('APNS_CUSTOMER_BUNDLE_ID: \${APNS_CUSTOMER_BUNDLE_ID:-$bundle}'));
  });

  test('the Android app registers the widget, the push receiver and the links', () {
    final manifest = read('android/app/src/main/AndroidManifest.xml');

    expect(manifest, contains('android:name=".OrderWidgetProvider"'));
    expect(manifest, contains('android.appwidget.action.APPWIDGET_UPDATE'));
    expect(manifest, contains('@xml/order_widget_info'));
    expect(manifest, contains('android:name=".OrderPushReceiver"'));
    // Only Google Play services may send it the push broadcast.
    expect(manifest, contains('android:permission="com.google.android.c2dm.permission.SEND"'));
    expect(manifest, contains('android:scheme="tastylife"'));

    // The widget's words exist in English and French.
    final english = read('android/app/src/main/res/values/strings.xml');
    final french = read('android/app/src/main/res/values-fr/strings.xml');
    for (final name in RegExp(r'<string name="([a-z_]+)"').allMatches(english).map((m) => m.group(1)!)) {
      expect(french, contains('<string name="$name">'), reason: '$name has no French');
    }
  });

  test('the three-part bar steps are the same in the app, the API and the Android widget', () {
    final dart = read('lib/services/live_order_card.dart');
    final kotlin = read('android/app/src/main/kotlin/com/tastylife/customer/OrderWidget.kt');
    final api = read('../api/app/Application/Notifications/LiveActivities.php');

    const steps = {
      'scheduled': ('Scheduled', 0, '0.1'),
      'placed': ('Placed', 0, '0.35'),
      'accepted': ('Accepted', 0, '0.7'),
      'preparing': ('Preparing', 1, '0.3'),
      'ready': ('Ready', 1, '0.65'),
      'dispatched': ('Dispatched', 1, '0.85'),
      'picked_up': ('PickedUp', 2, '0.25'),
    };
    for (final MapEntry(key: status, value: (enumCase, part, fraction)) in steps.entries) {
      expect(dart, contains("'$status' => ($part, $fraction)"), reason: 'Dart step for $status');
      expect(kotlin, contains('"$status" -> Step($part, $fraction)'), reason: 'Kotlin step for $status');
      expect(api, contains('OrderStatus::$enumCase => [$part, $fraction]'), reason: 'API step for $status');
      final (dartPart, dartFraction) = LiveOrderCard.stepFor(status, null);
      expect((dartPart, dartFraction), (part, double.parse(fraction)));
    }
  });
}
