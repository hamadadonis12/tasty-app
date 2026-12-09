import 'package:device_info_plus/device_info_plus.dart';
import 'package:flutter/foundation.dart';

/// What the API is told about the phone at sign-up, sign-in and on
/// registering for push. Never includes anything that identifies the person.
@immutable
class DeviceIdentity {
  const DeviceIdentity({
    required this.installId,
    required this.platform,
    required this.appVersion,
    this.model,
    this.osVersion,
  });

  /// This install's own random id, kept on the phone. Identifies the phone
  /// to the API even before it has a push token.
  final String installId;

  /// `ios`, `android`, `huawei` (a Huawei phone: pushed through Huawei Push
  /// Kit, as recent ones have no Google services) or `web`.
  final String platform;

  final String appVersion;
  final String? model;
  final String? osVersion;

  bool get isHuawei => platform == 'huawei';

  /// The `device` block the API's sign-up and sign-in endpoints accept, and
  /// the body of POST /devices (with `app` added).
  Map<String, dynamic> toJson({String? pushToken, String? pushService}) => {
        'install_id': installId,
        'platform': platform,
        'app_version': _clip(appVersion, 20),
        if (model != null) 'model': _clip(model!, 80),
        if (osVersion != null) 'os_version': _clip(osVersion!, 40),
        if (pushToken != null && pushToken.isNotEmpty) 'push_token': pushToken,
        if (pushToken != null && pushToken.isNotEmpty && pushService != null) 'push_service': pushService,
      };

  static String _clip(String value, int max) => value.length <= max ? value : value.substring(0, max);
}

/// Reads the phone's details. Replaced by a fixed one in tests.
abstract class DeviceInfoReader {
  Future<({String platform, String? model, String? osVersion})> read();
}

/// The real phone, through device_info_plus.
class PluginDeviceInfoReader implements DeviceInfoReader {
  PluginDeviceInfoReader([DeviceInfoPlugin? plugin]) : _plugin = plugin ?? DeviceInfoPlugin();

  final DeviceInfoPlugin _plugin;

  @override
  Future<({String platform, String? model, String? osVersion})> read() async {
    try {
      if (kIsWeb) return (platform: 'web', model: null, osVersion: null);

      switch (defaultTargetPlatform) {
        case TargetPlatform.android:
          final info = await _plugin.androidInfo;
          return (
            platform: isHuaweiBrand(info.manufacturer, info.brand) ? 'huawei' : 'android',
            model: '${info.manufacturer} ${info.model}'.trim(),
            osVersion: 'Android ${info.version.release}',
          );
        case TargetPlatform.iOS:
          final info = await _plugin.iosInfo;
          return (
            platform: 'ios',
            model: info.utsname.machine,
            osVersion: '${info.systemName} ${info.systemVersion}',
          );
        default:
          return (platform: 'web', model: null, osVersion: null);
      }
    } catch (e) {
      debugPrint('Device details unavailable: $e');
      return (platform: defaultTargetPlatform == TargetPlatform.iOS ? 'ios' : 'android', model: null, osVersion: null);
    }
  }

  /// Huawei phones go through Huawei Push Kit. Honor is a separate company
  /// since 2020 and ships Google services, so it stays on Firebase.
  static bool isHuaweiBrand(String manufacturer, String brand) =>
      manufacturer.toUpperCase() == 'HUAWEI' || brand.toUpperCase() == 'HUAWEI';
}
