import 'package:flutter/widgets.dart';

import 'order_link.dart';

/// Links into the app from its own cards: the iPhone's Live Activity and
/// home screen widget, and the Android home screen widget.
///
///   tastylife://open/order/<id>   that order's tracker
///   tastylife://open/home         the app as it opens normally
///
/// Flutter hands such a link to the app as a route ("/order/<id>"), at launch
/// and while running (FlutterDeepLinkingEnabled on the iPhone,
/// flutter_deeplinking_enabled on Android). The order is opened through
/// [OrderLink], which waits for Home when the link is what launched the app.
class OrderDeepLinks with WidgetsBindingObserver {
  OrderDeepLinks({OrderLink? link}) : _link = link ?? OrderLink.instance;

  final OrderLink _link;

  /// The order a link points at, or null when it points at no order.
  /// Accepts the full link and the route Flutter makes of it.
  static String? orderIdFrom(Uri uri) {
    final segments = [if (uri.host.isNotEmpty) uri.host, ...uri.pathSegments];
    final at = segments.indexOf('order');
    if (at < 0 || at + 1 >= segments.length) return null;
    final id = segments[at + 1];
    return RegExp(r'^[A-Za-z0-9-]{1,64}$').hasMatch(id) ? id : null;
  }

  /// Whether [uri] is one of this app's links at all.
  static bool isOurs(Uri uri) =>
      uri.scheme == 'tastylife' || (uri.scheme.isEmpty && (uri.path.startsWith('/order') || uri.path == '/home'));

  /// Start listening, and act on the link that launched the app, if any.
  void attach(WidgetsBinding binding) {
    binding.addObserver(this);
    final launch = Uri.tryParse(binding.platformDispatcher.defaultRouteName);
    if (launch != null && launch.path != '/') handle(launch);
  }

  /// Open what [uri] points at. True when it was one of this app's links.
  bool handle(Uri uri) {
    if (!isOurs(uri)) return false;
    final orderId = orderIdFrom(uri);
    if (orderId != null) _link.open(orderId);
    return true;
  }

  @override
  Future<bool> didPushRouteInformation(RouteInformation routeInformation) async => handle(routeInformation.uri);
}
