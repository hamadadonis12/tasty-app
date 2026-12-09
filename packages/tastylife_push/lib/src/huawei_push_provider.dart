import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import 'push_provider.dart';

/// Push through Huawei Push Kit, for Huawei phones without Google services.
///
/// The token comes from the HMS SDK in the app's own Android code
/// (MainActivity and TastyHmsService, channel `tastylife/huawei_push`), with
/// the app id from AppGallery Connect passed as --dart-define=HMS_APP_ID.
/// Notifications are shown by the phone itself; this side only needs the
/// token, and hears about new tokens and messages while the app is open.
class HuaweiPushProvider implements PushProvider {
  HuaweiPushProvider({required this.appId, MethodChannel? channel})
      : _channel = channel ?? const MethodChannel(channelName) {
    _channel.setMethodCallHandler(_fromNative);
  }

  static const channelName = 'tastylife/huawei_push';

  /// From AppGallery Connect > your app > App information.
  static const String appIdFromEnvironment = String.fromEnvironment('HMS_APP_ID');

  /// A provider for this build, or null when it has no Huawei app id.
  static HuaweiPushProvider? fromEnvironment() =>
      appIdFromEnvironment.isEmpty || kIsWeb || defaultTargetPlatform != TargetPlatform.android
          ? null
          : HuaweiPushProvider(appId: appIdFromEnvironment);

  final String appId;
  final MethodChannel _channel;
  final _tokens = StreamController<String>.broadcast();
  final _notices = StreamController<PushNotice>.broadcast();

  @override
  String? get service => 'hms';

  @override
  Future<bool> requestPermission() async {
    try {
      return await _channel.invokeMethod<bool>('requestPermission') ?? false;
    } catch (e) {
      debugPrint('Notification permission request failed: $e');
      return false;
    }
  }

  @override
  Future<String?> token() async {
    try {
      final token = await _channel.invokeMethod<String>('token', {'appId': appId});
      return token == null || token.isEmpty ? null : token;
    } catch (e) {
      debugPrint('Huawei push token unavailable: $e');
      return null;
    }
  }

  @override
  Stream<String> get tokenRefreshes => _tokens.stream;

  @override
  Stream<PushNotice> get notices => _notices.stream;

  @override
  Stream<PushNotice> get opened => const Stream.empty();

  Future<void> _fromNative(MethodCall call) async {
    switch (call.method) {
      case 'onNewToken':
        final token = call.arguments as String?;
        if (token != null && token.isNotEmpty) _tokens.add(token);
      case 'onMessage':
        final map = (call.arguments as Map?)?.cast<String, dynamic>() ?? const {};
        _notices.add(PushNotice(
          title: map['title'] as String?,
          body: map['body'] as String?,
          data: ((map['data'] as Map?) ?? const {}).map((k, v) => MapEntry('$k', '$v')),
        ));
    }
  }
}
