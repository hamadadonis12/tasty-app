import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import '../l10n/tr.dart';
import '../widgets/tasty_brand_logos.dart';
import 'card_logo_store.dart';
import 'live_order_card.dart';

/// The iPhone's Live Activity: the order card on the lock screen and in the
/// Dynamic Island (iOS 16.1 and later).
///
/// Drawn by the app's widget extension (ios/OrderWidgets); this side starts,
/// updates and ends it through the "tastylife/live_activity" channel, which
/// ios/Runner/LiveActivityBridge.swift answers:
///
///   isSupported            -> bool: iOS 16.1+, and Live Activities allowed
///   start {orderId, reference, restaurant, logoAsset, logoFile?,
///          appLogoAsset, labels, state} -> bool
///   update {orderId, state}
///   end {orderId, state?, dismissAfterMinutes}
///   appGroup -> {id, reachable, imagesPath?}  the App Group the app and
///                               the widget extension share (APP_GROUP_ID in
///                               ios/Flutter/AppGroup.xcconfig), whether it
///                               really is shared with this app, and the
///                               folder the card's images are kept in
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
/// `logoFile` is the restaurant's own logo, downloaded by the app into that
/// folder just before (CardLogoStore, close-out); the native side prefers
/// it and falls back to `logoAsset`.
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
    CardLogoStore? logos,
  })  : _channel = channel ?? const MethodChannel(channelName),
        _logos = logos ?? CardLogoStore(),
        _isIos = isIos ?? (() => !kIsWeb && defaultTargetPlatform == TargetPlatform.iOS) {
    if (_isIos()) _channel.setMethodCallHandler(_fromNative);
  }

  static const channelName = 'tastylife/live_activity';

  /// How long a finished order's card stays on the lock screen.
  static const dismissAfterMinutes = 15;

  final MethodChannel _channel;
  final bool Function() _isIos;

  /// Downloads restaurants' logos for the card.
  final CardLogoStore _logos;

  /// Hands a card's push token to the API.
  final Future<void> Function(String orderId, String token) sendToken;

  /// Tells the API to stop sending to an order's card.
  final Future<void> Function(String orderId) forgetToken;

  bool? _supported;

  /// The App Group's id when nothing else says so: the same default as
  /// ios/Flutter/AppGroup.xcconfig and Swift's TastyAppGroup.defaultId (a
  /// test checks they agree). The iPhone app is com.hagobsarkissian.tastylife.
  static const defaultAppGroupId = 'group.com.hagobsarkissian.tastylife';

  /// The App Group the native side reported, once asked; null before.
  String? get appGroupId => _appGroupId;
  String? _appGroupId;

  /// Whether the App Group is shared with the app; null until asked or when
  /// the native side could not say.
  bool? get appGroupReachable => _appGroupReachable;
  bool? _appGroupReachable;
  bool _appGroupAsked = false;

  /// The App Group's folder for the card's images, when it is shared with
  /// the app; null otherwise (no logo is downloaded then).
  String? get imagesPath => _imagesPath;
  String? _imagesPath;

  /// Asks the native side for the App Group once. When it is not shared with
  /// the app (a signing set-up mistake), the card still works but shows a
  /// bag instead of logos and the home screen widget stays empty: say so in
  /// the log, where whoever builds on the Mac looks.
  Future<void> checkAppGroup() async {
    if (_appGroupAsked || !_isIos()) return;
    _appGroupAsked = true;

    Object? answer;
    try {
      answer = await _channel.invokeMethod<Object?>('appGroup');
    } on MissingPluginException {
      // A native side from before "appGroup": the cards still work.
      return;
    } on PlatformException catch (e) {
      debugPrint('Live Activity appGroup failed: ${e.code}');
      return;
    }
    if (answer is! Map) return;
    final id = answer['id'];
    final reachable = answer['reachable'];
    _appGroupId = id is String && id.isNotEmpty ? id : null;
    _appGroupReachable = reachable is bool ? reachable : null;
    final images = answer['imagesPath'];
    _imagesPath = _appGroupReachable == true && images is String && images.isNotEmpty ? images : null;

    if (_appGroupReachable == false) {
      debugPrint('Live Activity: the App Group ${_appGroupId ?? defaultAppGroupId} is not shared with this app; '
          'the card shows no logos and the widget no order (docs/ops/ios-live-activity.md).');
    }
  }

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

    await checkAppGroup();

    final state = content.toActivityState();

    if (_activeOrderIds.contains(content.orderId)) {
      await _invoke<void>('update', {'orderId': content.orderId, 'state': state});
      return true;
    }

    // The restaurant's own logo, downloaded now: the card cannot load it
    // later. Without it the bundled logo is used.
    final logoFile = await _downloadLogo(content.logoUrl);

    // Another order gets a card of its own; the others stay until their
    // orders end.
    final started = await _invoke<bool>('start', {
          'orderId': content.orderId,
          'reference': content.reference,
          'restaurant': content.restaurantName,
          'logoAsset': content.logoAsset,
          if (logoFile != null) 'logoFile': logoFile,
          'appLogoAsset': TastyLogoAssets.tastyLife,
          'labels': labels(),
          'state': state,
        }) ??
        false;

    if (started) _activeOrderIds.add(content.orderId);
    return started;
  }

  Future<String?> _downloadLogo(String? url) async {
    final folder = _imagesPath;
    if (url == null || url.isEmpty || folder == null) return null;
    return _logos.fetch(url, imagesPath: folder);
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
