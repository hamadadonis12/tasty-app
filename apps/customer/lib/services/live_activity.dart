import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import '../widgets/tasty_brand_logos.dart';
import 'live_order_card.dart';

/// The iPhone's Live Activity: the order card on the lock screen and in the
/// Dynamic Island (iOS 16.1 and later).
///
/// Drawn by the app's widget extension (ios/OrderWidgets); this side starts,
/// updates and ends it through the "tastylife/live_activity" channel, which
/// ios/Runner/LiveActivityBridge.swift answers:
///
///   isSupported            -> bool: iOS 16.1+, and Live Activities allowed
///   start {orderId, reference, restaurant, logoAsset, appLogoAsset, labels,
///          state} -> bool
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
/// [LiveOrderCardContent.toActivityState]). `logoAsset` and `appLogoAsset`
/// are logos bundled with the app: the native side copies them, made small,
/// into the App Group the widget extension shares, because a Live Activity
/// cannot load an image while it is drawn. Server updates reuse them.
/// `labels` are the card's few words of its own ("On time", "Track order"),
/// in the app's language, fixed for the life of the card.
///
/// On Android, on an older iPhone, or with Live Activities switched off,
/// nothing is started and the ordinary notification card is shown instead.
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

  /// The card's own words, in the app's language: the chip beside the
  /// arrival time, the button, and the short status the Dynamic Island shows
  /// when there is no arrival time yet.
  static Map<String, String> labels() => {
        'onTime': tr('On time'),
        'late': tr('Running late'),
        'track': tr('Track order'),
        'sent': tr('Sent'),
        'preparing': tr('Preparing'),
        'onTheWay': tr('On the way'),
        'delivered': tr('Delivered'),
        'cancelled': tr('Cancelled'),
      };

  /// The orders with a card on the lock screen, oldest first: one Live
  /// Activity per order, so a customer with a few orders on the way sees
  /// each (HungerStation pass).
  final Set<String> _activeOrderIds = <String>{};

  /// The newest order with a card on the lock screen, or null.
  String? get activeOrderId => _activeOrderIds.isEmpty ? null : _activeOrderIds.last;

  /// Every order with a card on the lock screen.
  Set<String> get activeOrderIds => Set.unmodifiable(_activeOrderIds);

  @override
  Future<bool> show(LiveOrderCardContent content) async {
    if (!_isIos()) return false;

    _supported ??= await _invoke<bool>('isSupported') ?? false;
    if (_supported != true) return false;

    final state = content.toActivityState();

    if (_activeOrderIds.contains(content.orderId)) {
      await _invoke<void>('update', {'orderId': content.orderId, 'state': state});
      return true;
    }

    // Another order gets a card of its own; the others stay until their
    // orders end.
    final started = await _invoke<bool>('start', {
          'orderId': content.orderId,
          'reference': content.reference,
          'restaurant': content.restaurantName,
          'logoAsset': content.logoAsset,
          'appLogoAsset': TastyLogoAssets.tastyLife,
          'labels': labels(),
          'state': state,
        }) ??
        false;

    if (started) _activeOrderIds.add(content.orderId);
    return started;
  }

  @override
  Future<void> clear(String orderId, {LiveOrderCardContent? last}) async {
    if (!_isIos()) return;
    _activeOrderIds.remove(orderId);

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
        _activeOrderIds.remove(orderId);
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
