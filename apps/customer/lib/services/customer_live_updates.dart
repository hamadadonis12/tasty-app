import 'dart:async';

import 'package:flutter/widgets.dart';

import '../features/session/customer_session.dart';
import '../features/chat/order_chat.dart';
import '../features/support/support_chat.dart';
import 'live_order_card.dart';
import 'live_socket.dart';

/// Live updates for the signed-in customer (tracker G-20).
///
/// While the app is open and someone is signed in, this listens on the
/// customer's own channel of the live-update server. When their order moves
/// it says so at once: the home screen's active order is read again, the
/// tracking screen checks straight away (see [orderChanges]), and the
/// lock-screen card follows (CA-10).
///
/// Where the socket is comes from the API's event feed, so there is nothing
/// to configure. With no socket offered, or none reachable, nothing changes:
/// the screens keep checking on their own, as before. In the background the
/// socket is closed - the phone would suspend it anyway - and push
/// notifications take over.
class CustomerLiveUpdates extends ChangeNotifier with WidgetsBindingObserver {
  CustomerLiveUpdates({
    required CustomerSession session,
    required Future<Map<String, dynamic>?> Function() readFeed,
    required LiveChannelAuthoriser authorise,
    required String apiBaseUrl,
    LiveSocketConnector? connect,
    LiveOrderCard? card,
    bool observeLifecycle = true,
    this.retryFeedAfter = const Duration(minutes: 1),
  })  : _session = session,
        _readFeed = readFeed,
        _apiBaseUrl = apiBaseUrl,
        _card = card,
        _observeLifecycle = observeLifecycle {
    _socket = LiveSocket(
      authorise: authorise,
      onEvent: _onEvent,
      onStateChanged: (_) => notifyListeners(),
      connect: connect,
    );
  }

  final CustomerSession _session;
  final Future<Map<String, dynamic>?> Function() _readFeed;
  final String _apiBaseUrl;
  final LiveOrderCard? _card;
  final bool _observeLifecycle;

  /// How long to wait before asking the feed again when it could not be read.
  final Duration retryFeedAfter;

  late final LiveSocket _socket;
  final _changes = StreamController<String?>.broadcast();
  Timer? _retry;
  bool _attached = false;
  bool _wanted = false;
  bool _paused = false;
  bool _disposed = false;

  /// An order changed: its id, or null when the event names a delivery
  /// rather than an order (then whatever is on screen is checked).
  Stream<String?> get orderChanges => _changes.stream;

  /// Whether the socket is connected and listening; screens check less often
  /// while it is.
  bool get connected => _socket.isConnected;

  LiveSocket get socket => _socket;

  /// Start following the session. Safe to call more than once.
  void attach() {
    if (_attached) return;
    _attached = true;
    _session.addListener(_onSession);
    if (_observeLifecycle) WidgetsBinding.instance.addObserver(this);
    _onSession();
  }

  void _onSession() {
    final signedIn = _session.isAuthenticated;
    if (signedIn == _wanted) return;
    _wanted = signedIn;

    if (signedIn) {
      unawaited(connect());
    } else {
      _retry?.cancel();
      _socket.stop();
      // Signed out: the card is about somebody else's order now.
      unawaited(_card?.clear());
    }
  }

  /// Ask the feed where the socket is and connect to it.
  Future<void> connect() async {
    _retry?.cancel();
    if (!_wanted || _paused || _disposed) return;

    Map<String, dynamic>? feed;
    try {
      feed = await _readFeed();
    } catch (_) {
      feed = null;
    }

    if (!_wanted || _paused || _disposed) return;

    if (feed == null) {
      _retry = Timer(retryFeedAfter, () => unawaited(connect()));
      return;
    }

    final socket = feed['socket'];
    final channels = feed['channels'];

    _socket.start(
      LiveSocketTarget.fromFeed(
        socket: socket is Map ? socket.cast<String, dynamic>() : null,
        channels: channels is List ? channels.whereType<String>().toList() : const [],
        apiBaseUrl: _apiBaseUrl,
        // The customer's own orders, and their login's channel (support
        // chat answers; close-out). Never a restaurant's, even for a
        // customer who also works in one.
        keep: (channel) => channel.startsWith('private-customer.') || channel.startsWith('private-user.'),
      ),
    );
  }

  /// In-app calls (docs/ops/in-app-calls.md, features/calls): told about
  /// call events on the customer's channel. Null in tests and without calls.
  static void Function(String type, Map<String, dynamic> data)? onCallEvent;

  /// Chat with the driver (docs/ops/order-chat.md, features/chat): told
  /// about chat events on the customer's channel. Null in tests.
  static void Function(String type, Map<String, dynamic> data)? onChatEvent;

  /// The customer's wallet changed (docs/ops/wallet.md): an open Wallet page
  /// and the balance on Profile read it again. Null in tests.
  static void Function()? onWalletEvent;

  /// The driver moved or a chat message came (package "After ordering"): the
  /// order on screen is checked again at once - the map moves, the chat
  /// button's count changes - without reading every order again.
  static const _onlyTheScreen = {'driver.location', 'chat.message', 'order_chat.message'};

  void _onEvent(String type, Map<String, dynamic> data) {
    if (type.startsWith('call.')) {
      onCallEvent?.call(type, data);
      return;
    }
    if (type.startsWith('chat.') || type.startsWith('order_chat.')) onChatEvent?.call(type, data);
    // The restaurant wrote: its messages card shows up or counts up.
    if (type == 'order_chat.message') RestaurantMessagesCard.changed?.call(data);
    // Support answered in the live chat (close-out): an open chat reads itself again.
    if (type == 'support_chat.changed') {
      SupportChatScreen.onChanged?.call();
      return;
    }
    if (type == 'wallet.changed') {
      onWalletEvent?.call();
      return;
    }
    if (_onlyTheScreen.contains(type)) {
      final orderId = data['order_id'];
      if (orderId is String && orderId.isNotEmpty) _changes.add(orderId);
      return;
    }
    if (type != 'order.changed' && !type.startsWith('delivery.')) return;

    final orderId = data['order_id'];
    _changes.add(orderId is String && orderId.isNotEmpty ? orderId : null);
    unawaited(_refreshOrder());
  }

  bool _refreshing = false;
  bool _refreshAgain = false;

  /// Read the active order again, and bring the lock-screen card up to date.
  /// One at a time; changes arriving meanwhile make one more read.
  Future<void> _refreshOrder() async {
    if (_refreshing) {
      _refreshAgain = true;
      return;
    }
    _refreshing = true;

    try {
      do {
        _refreshAgain = false;
        await _session.refreshActiveOrder();
        final active = _session.activeOrders;
        final card = _card;
        if (card == null || _disposed) continue;

        if (active.isEmpty) {
          // The server says nothing is on its way any more (a failed read
          // leaves the last order in place, so this is an answer): the order
          // on the card was delivered or cancelled.
          if (_session.activeOrderFailure == null) await card.clear();
          continue;
        }

        // An order no longer on its way ended: its card says how, then goes
        // (HungerStation pass: the others stay).
        if (_session.activeOrderFailure == null) {
          final live = {for (final o in active) o.id};
          for (final gone in card.shownOrderIds.where((id) => !live.contains(id)).toList()) {
            final ended = await _session.ordering.order(gone);
            final order = ended.valueOrNull;
            if (order != null && (order.status == 'delivered' || order.status == 'cancelled')) {
              await card.show(order, null);
            } else {
              await card.clearOrder(gone);
            }
          }
        }

        // Every order on its way, the newest last so the notification card
        // and the home screen widgets end on it.
        for (final order in active.reversed) {
          final tracking = await _session.ordering.tracking(order.id);
          await card.show(order, tracking.valueOrNull, primary: order.id == active.first.id);
        }
      } while (_refreshAgain && !_disposed);
    } finally {
      _refreshing = false;
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    final paused = state != AppLifecycleState.resumed;
    if (paused == _paused) return;
    _paused = paused;

    if (paused) {
      _retry?.cancel();
      _socket.stop();
    } else {
      unawaited(connect());
      // Events sent while the app was away were missed: read the orders
      // again and bring the lock-screen card and widgets up to date at once
      // (docs/ops/live-updates.md), not at the next event.
      if (_wanted) unawaited(_refreshOrder());
    }
  }

  @override
  void dispose() {
    _disposed = true;
    _retry?.cancel();
    _socket.stop();
    if (_attached) {
      _session.removeListener(_onSession);
      if (_observeLifecycle) WidgetsBinding.instance.removeObserver(this);
    }
    unawaited(_changes.close());
    super.dispose();
  }
}
