import 'dart:async';

import 'package:flutter/foundation.dart';

/// A notification that arrived while the app was open.
@immutable
class PushNotice {
  const PushNotice({this.title, this.body, this.data = const {}});

  final String? title;
  final String? body;
  final Map<String, String> data;
}

/// Where this phone's push token comes from.
abstract class PushProvider {
  /// `fcm` or `hms`, as the API names them; null when push is off.
  String? get service;

  /// Asks the person to allow notifications. True when allowed.
  Future<bool> requestPermission();

  /// The current token, or null when there is none (push not set up for this
  /// build, permission refused, provider unreachable). Never throws.
  Future<String?> token();

  /// New tokens, when the provider replaces the old one.
  Stream<String> get tokenRefreshes;

  /// Notifications that arrive while the app is open. (With the app closed,
  /// the phone shows them itself.)
  Stream<PushNotice> get notices;

  /// Notifications the person tapped to open the app.
  Stream<PushNotice> get opened;
}

/// Push is not set up for this build (no Firebase settings), or not
/// available on this platform. Everything else keeps working; the app relies
/// on its live updates.
class NoPushProvider implements PushProvider {
  const NoPushProvider();

  @override
  String? get service => null;

  @override
  Future<bool> requestPermission() async => false;

  @override
  Future<String?> token() async => null;

  @override
  Stream<String> get tokenRefreshes => const Stream.empty();

  @override
  Stream<PushNotice> get notices => const Stream.empty();

  @override
  Stream<PushNotice> get opened => const Stream.empty();
}
