import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import 'live_order_card.dart';

/// The iPhone's Live Activity: the order card on the lock screen and in the
/// Dynamic Island (iOS 16.1 and later).
///
/// Drawn by the app's widget extension (ios/OrderWidgets); this side starts,
/// updates and ends it through the "tastylife/live_activity" channel, which
/// ios/Runner/LiveActivityBridge.swift answers:
///
///   isSupported            -> bool: iOS 16.1+, and Live Activities allowed
///   start {orderId, reference, restaurant, etaLabel, state} -> bool
///   update {orderId, state}
///   end {orderId, state?, dismissAfterMinutes}
///
/// and the native side calls back:
///
///   pushToken {orderId, token}  the card's own push token: sent to the API so
///                               the card stays current while the app is
///                               closed
///   ended {orderId}             the customer removed the card
///
/// `state` has the fields of the Swift ContentState (see
/// [LiveOrderCardContent.toActivityState]). On Android, on an older iPhone,
/// or with Live Activities switched off, nothing is started and the ordinary
/// notification card is shown instead.
class LiveActivityMirror implements LiveOrderMirror {
  LiveActivityMirror({
    required this.sendToken,
    required this.forgetToken,
    MethodChannel? channel,
    bool Function()? isIos,
  })  : _channel = channel ?? const MethodChannel(channelName),
        _isIos = isIos ?? (() => !kIsWeb && defaultTargetPlatform == TargetPlatform.iOS) {
    if (_isIos()) _channel.setMethodCallHandler(_fromNative);
  }

  static const channelName = 'tastylife/live_activity';

  /// How long a finished order's card stays on the lock screen.
  static const dismissAfterMinutes = 15;

  final MethodChannel _channel;
  final bool Function() _isIos;

  /// Hands a card's push token to the API.
  final Future<void> Function(String orderId, String token) sendToken;

  /// Tells the API to stop sending to an order's card.
  final Future<void> Function(String orderId) forgetToken;

  bool? _supported;
  String? _activeOrderId;

  /// The order whose card is on the lock screen, or null.
  String? get activeOrderId => _activeOrderId;

  @override
  Future<bool> show(LiveOrderCardContent content) async {
    if (!_isIos()) return false;

    _supported ??= await _invoke<bool>('isSupported') ?? false;
    if (_supported != true) return false;

    final state = content.toActivityState();

    if (_activeOrderId == content.orderId) {
      await _invoke<void>('update', {'orderId': content.orderId, 'state': state});
      return true;
    }

    // Another order's card: that one is over as far as this phone knows.
    final previous = _activeOrderId;
    if (previous != null) await clear(previous);

    final started = await _invoke<bool>('start', {
          'orderId': content.orderId,
          'reference': content.reference,
          'restaurant': content.restaurantName,
          // Shown beside the time on the card; the card itself has no words of
          // its own, so it is always in the app's language.
          'etaLabel': tr('Arriving around'),
          'state': state,
        }) ??
        false;

    if (started) _activeOrderId = content.orderId;
    return started;
  }

  @override
  Future<void> clear(String orderId, {LiveOrderCardContent? last}) async {
    if (!_isIos()) return;
    if (_activeOrderId == orderId) _activeOrderId = null;

    await _invoke<void>('end', {
      'orderId': orderId,
      if (last != null) 'state': last.toActivityState(),
      // A delivered order says so for a while; signing out removes it now.
      'dismissAfterMinutes': last == null ? 0 : dismissAfterMinutes,
    });

    try {
      await forgetToken(orderId);
    } catch (_) {
      // The API forgets it anyway when the order ends.
    }
  }

  Future<Object?> _fromNative(MethodCall call) async {
    final args = call.arguments is Map ? (call.arguments as Map).cast<String, Object?>() : const <String, Object?>{};
    final orderId = args['orderId'];
    if (orderId is! String || orderId.isEmpty) return null;

    switch (call.method) {
      case 'pushToken':
        final token = args['token'];
        if (token is String && token.isNotEmpty) await sendToken(orderId, token);
      case 'ended':
        if (_activeOrderId == orderId) _activeOrderId = null;
        await forgetToken(orderId);
    }
    return null;
  }

  /// Handles a call from the native side. Exposed for tests.
  @visibleForTesting
  Future<Object?> handleNativeCall(MethodCall call) => _fromNative(call);

  Future<T?> _invoke<T>(String method, [Map<String, Object?>? arguments]) async {
    try {
      return await _channel.invokeMethod<T>(method, arguments);
    } on MissingPluginException {
      // A build without the native side (or a test): nothing to show.
      _supported = false;
      return null;
    } on PlatformException catch (e) {
      debugPrint('Live Activity $method failed: ${e.code}');
      return null;
    }
  }
}
