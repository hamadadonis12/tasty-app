import 'dart:io';

import 'package:customer/services/live_activity.dart';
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

  const stateFields = ['headline', 'status', 'progress', 'etaEpoch', 'driverName'];

  test('the Live Activity state has the same fields in Dart, Swift and the API', () {
    final swift = read('ios/Shared/OrderActivityAttributes.swift');
    final dart = read('lib/services/live_order_card.dart');
    final api = read('../api/app/Application/Notifications/LiveActivities.php');

    for (final field in stateFields) {
      expect(swift, contains('var $field:'), reason: 'Swift ContentState lacks $field');
      expect(dart, contains("'$field':"), reason: 'toActivityState lacks $field');
      expect(api, contains("'$field' =>"), reason: 'LiveActivities::contentState lacks $field');
    }
  });

  test('the channels and their calls are the same on both sides', () {
    final bridge = read('ios/Runner/LiveActivityBridge.swift');
    final kotlin = read('android/app/src/main/kotlin/com/tastylife/customer/MainActivity.kt');

    expect(bridge, contains('"${LiveActivityMirror.channelName}"'));
    for (final method in ['isSupported', 'start', 'update', 'end', 'pushToken', 'ended']) {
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

    final group = RegExp(r'static let id = "([^"]+)"').firstMatch(read('ios/Shared/OrderActivityAttributes.swift'))!.group(1)!;
    expect(read('ios/Runner/Runner.entitlements'), contains(group));
    expect(read('ios/OrderWidgets/OrderWidgets.entitlements'), contains(group));
    expect(read('ios/OrderWidgets/Info.plist'), contains('com.apple.widgetkit-extension'));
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

  test('the progress steps are the same in the app, the API and the Android widget', () {
    final kotlin = read('android/app/src/main/kotlin/com/tastylife/customer/OrderWidget.kt');
    final api = read('../api/app/Application/Notifications/LiveActivities.php');

    for (final step in {'placed': '0.1', 'accepted': '0.25', 'preparing': '0.4', 'ready': '0.55', 'dispatched': '0.65', 'picked_up': '0.8'}.entries) {
      expect(kotlin, contains('"${step.key}" -> ${step.value}'));
      expect(api, contains('=> ${step.value},'));
    }
  });
}
