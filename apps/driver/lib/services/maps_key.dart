import 'package:flutter/services.dart';

/// Whether this phone's build carries a Google Maps key, asked of the native
/// side at launch (channel `tastylife/maps`, in MainActivity.kt and
/// AppDelegate.swift).
///
/// The key lives in native configuration that is never committed
/// (android/local.properties, ios/Flutter/Maps.xcconfig). The Dart side used
/// to rely on a second, separate switch (`--dart-define=GOOGLE_MAPS_CONFIGURED`)
/// to know about it; a build made with the key but without that switch showed
/// no street map at all. Asking the native side removes the second switch:
/// the map appears whenever the key is really there.
class MapsKey {
  const MapsKey({this.channel = const MethodChannel('tastylife/maps')});

  final MethodChannel channel;

  /// False when the key is missing or empty, and when there is no native side
  /// to ask (tests, a desktop build).
  Future<bool> present() async {
    try {
      return await channel.invokeMethod<bool>('hasKey') ?? false;
    } on MissingPluginException {
      return false;
    } on PlatformException {
      return false;
    }
  }
}
