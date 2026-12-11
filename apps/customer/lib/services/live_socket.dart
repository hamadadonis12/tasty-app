import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';

import 'live_socket_stub.dart'
    if (dart.library.io) 'live_socket_io.dart' as platform;

/*
 * Live updates from TastyLife's live-update server (tracker G-20).
 *
 * The server (Laravel Reverb) speaks the Pusher protocol over a WebSocket.
 * This is a small client for the part of it the app needs: connect, answer
 * the server's pings, join private channels with a signature from the API,
 * and report the events that arrive. It reconnects by itself after a drop,
 * waiting a little longer each time.
 *
 * An event only ever means "something changed, look again now". The app
 * keeps checking on its own as well, more slowly while this is connected,
 * so a dropped connection costs seconds, never a missed change. Nothing
 * here holds the session token: channel signatures come from the API
 * through [LiveChannelAuthoriser], with the app's usual authenticated call.
 */

/// One open WebSocket, as [LiveSocket] needs it.
abstract class LiveSocketConnection {
  /// Text frames from the server. Done when the connection closes.
  Stream<String> get messages;

  void send(String text);

  /// The close code the server gave, once [messages] is done.
  int? get closeCode;

  Future<void> close();
}

/// Opens a WebSocket. The default uses dart:io; tests pass their own.
typedef LiveSocketConnector = Future<LiveSocketConnection> Function(Uri uri);

/// Asks the API to sign a channel subscription: the "auth" string, or null
/// when it refused or could not be reached.
typedef LiveChannelAuthoriser =
    Future<String?> Function(String socketId, String channel);

/// Where to connect, and which channels to join.
@immutable
class LiveSocketTarget {
  const LiveSocketTarget({required this.uri, required this.channels});

  final Uri uri;
  final List<String> channels;

  /// Built from what the API's event feed says (GET /events: "socket" and
  /// "channels"), or null when there is no socket to open - the app then
  /// keeps checking on its own, as it always has.
  ///
  /// The feed gives the socket's path on the API's own host, or a full
  /// address when the live-update server lives elsewhere. [keep] narrows the
  /// channels to the ones this app needs.
  static LiveSocketTarget? fromFeed({
    required Map<String, dynamic>? socket,
    required List<String> channels,
    required String apiBaseUrl,
    bool Function(String channel)? keep,
    bool release = kReleaseMode,
  }) {
    if (socket == null) return null;

    final key = socket['key'];
    if (key is! String || !RegExp(r'^[A-Za-z0-9_-]{1,100}$').hasMatch(key)) {
      return null;
    }

    final wanted = <String>[];
    for (final channel in channels) {
      if (!_channelPattern.hasMatch(channel)) continue;
      if (keep != null && !keep(channel)) continue;
      if (!wanted.contains(channel)) wanted.add(channel);
    }
    if (wanted.isEmpty) return null;

    Uri? uri;
    final url = socket['url'];

    if (url is String && url.isNotEmpty) {
      uri = Uri.tryParse(url);
    } else {
      final base = Uri.tryParse(apiBaseUrl);
      final path = socket['path'];
      if (base != null && base.host.isNotEmpty) {
        uri = Uri(
          scheme: base.scheme == 'https' ? 'wss' : 'ws',
          host: base.host,
          port: base.hasPort ? base.port : null,
          path: path is String && path.startsWith('/') ? path : '/app/$key',
        );
      }
    }

    if (uri == null || (uri.scheme != 'ws' && uri.scheme != 'wss')) return null;
    // A store build never listens in the clear (as with the API, CA-12).
    if (release && uri.scheme != 'wss') return null;

    return LiveSocketTarget(
      uri: uri.replace(
        queryParameters: const {
          'protocol': '7',
          'client': 'tastylife-dart',
          'version': '1.0.0',
        },
      ),
      channels: List.unmodifiable(wanted),
    );
  }

  static final _channelPattern = RegExp(r'^private-[a-z]+(\.\d{1,18})?$');

  @override
  bool operator ==(Object other) =>
      other is LiveSocketTarget &&
      other.uri == uri &&
      listEquals(other.channels, channels);

  @override
  int get hashCode => Object.hash(uri, Object.hashAll(channels));
}

/// Where the connection is.
///
/// [connected] means open *and* listening on at least one channel: only then
/// may the app check less often.
enum LiveSocketState { off, connecting, connected, waiting }

class LiveSocket {
  LiveSocket({
    required LiveChannelAuthoriser authorise,
    required this.onEvent,
    this.onStateChanged,
    LiveSocketConnector? connect,
    Duration Function(int attempt)? backoff,
    this.pongTimeout = const Duration(seconds: 30),
    this.connectTimeout = const Duration(seconds: 15),
    this.longestQuiet = const Duration(seconds: 120),
  }) : _authorise = authorise,
       _connect = connect ?? platform.connectLiveSocket,
       _backoff = backoff ?? defaultBackoff;

  final LiveChannelAuthoriser _authorise;
  final LiveSocketConnector _connect;
  final Duration Function(int attempt) _backoff;

  /// An event arrived: its name ("order.changed") and its data.
  final void Function(String type, Map<String, dynamic> data) onEvent;

  final void Function(LiveSocketState state)? onStateChanged;

  /// How long to wait for the server's answer to our ping before treating
  /// the connection as dead.
  final Duration pongTimeout;

  final Duration connectTimeout;

  /// The longest silence before we ping, whatever the server asks for.
  final Duration longestQuiet;

  LiveSocketTarget? _target;
  LiveSocketConnection? _connection;
  StreamSubscription<String>? _subscription;
  Timer? _quietTimer;
  Timer? _pongTimer;
  Timer? _reconnectTimer;
  Duration _quiet = const Duration(seconds: 30);
  String? _socketId;
  int _attempt = 0;
  bool _running = false;
  LiveSocketTarget? _refused;

  /// Bumped whenever a connection is abandoned, so late answers from it -
  /// a signature, a close - are ignored.
  int _generation = 0;

  LiveSocketState _state = LiveSocketState.off;
  final Set<String> _joined = {};
  final Set<String> _seen = {};
  static const _seenLimit = 200;

  LiveSocketState get state => _state;

  bool get isConnected => _state == LiveSocketState.connected;

  LiveSocketTarget? get target => _target;

  /// Connect to [target], or stop when it is null. Asking again for the
  /// target already in use changes nothing, so this can be called after
  /// every check of the feed.
  void start(LiveSocketTarget? target) {
    if (target == null) {
      stop();
      return;
    }
    if (_running && target == _target) return;
    // The server refused this very address for good (see [_closed]): asking
    // again after every check of the feed would only be refused again.
    if (target == _refused) return;

    _target = target;
    _running = true;
    _attempt = 0;
    _abandon();
    unawaited(_open());
  }

  /// Disconnect and stay disconnected until [start] is called again.
  void stop() {
    _running = false;
    _target = null;
    _abandon();
    _setState(LiveSocketState.off);
  }

  Future<void> _open() async {
    final target = _target;
    if (!_running || target == null) return;

    final generation = ++_generation;
    _setState(LiveSocketState.connecting);

    final LiveSocketConnection connection;
    try {
      connection = await _connect(target.uri).timeout(connectTimeout);
    } catch (_) {
      if (generation == _generation) _retry();
      return;
    }

    if (generation != _generation || !_running) {
      unawaited(connection.close());
      return;
    }

    _connection = connection;
    _subscription = connection.messages.listen(
      (text) => unawaited(handleMessage(text)),
      onDone: () => _closed(generation, connection.closeCode),
      onError: (Object _) => _closed(generation, null),
      cancelOnError: true,
    );
    _armQuietTimer();
  }

  /// One message from the server. Exposed so tests can drive the protocol.
  @visibleForTesting
  Future<void> handleMessage(String text) async {
    final generation = _generation;
    final message = _decode(text);
    if (message == null) return;

    // Anything from the server shows the connection is alive.
    _pongTimer?.cancel();
    _pongTimer = null;
    _armQuietTimer();

    final event = message['event'];
    if (event is! String) return;

    final data = _decode(message['data']) ?? const <String, dynamic>{};

    switch (event) {
      case 'pusher:connection_established':
        final socketId = data['socket_id'];
        if (socketId is! String || socketId.isEmpty) return;
        _socketId = socketId;
        final seconds = data['activity_timeout'];
        if (seconds is int && seconds > 0) {
          final asked = Duration(seconds: seconds);
          _quiet = asked < longestQuiet ? asked : longestQuiet;
          _armQuietTimer();
        }
        await _joinAll(generation, socketId);

      case 'pusher:ping':
        _send({'event': 'pusher:pong', 'data': <String, dynamic>{}});

      case 'pusher_internal:subscription_succeeded':
        final joined = message['channel'];
        if (joined is String && (_target?.channels.contains(joined) ?? false)) {
          _joined.add(joined);
          // Working again: the next drop starts from a short wait.
          _attempt = 0;
          _setState(LiveSocketState.connected);
        }

      default:
        // The protocol's own messages (pong, errors) need nothing more.
        if (event.startsWith('pusher:') || event.startsWith('pusher_internal:')) {
          return;
        }

        final from = message['channel'];
        if (from is! String || !_joined.contains(from)) return;

        // One change can arrive on two channels (a restaurant's and its
        // branch's) or twice after a reconnect: once is enough.
        final eventId = data['event_id'];
        if (eventId is String && eventId.isNotEmpty) {
          if (!_seen.add(eventId)) return;
          if (_seen.length > _seenLimit) _seen.remove(_seen.first);
        }

        onEvent(event, data);
    }
  }

  Future<void> _joinAll(int generation, String socketId) async {
    final channels = _target?.channels ?? const <String>[];
    var asked = 0;

    for (final channel in channels) {
      String? auth;
      try {
        auth = await _authorise(socketId, channel);
      } catch (_) {
        auth = null;
      }

      // The connection was dropped or replaced while we waited.
      if (generation != _generation || _socketId != socketId) return;
      if (auth == null || auth.isEmpty) continue;

      asked++;
      _send({
        'event': 'pusher:subscribe',
        'data': {'auth': auth, 'channel': channel},
      });
    }

    // Not one channel allowed (signed out, or the API unreachable): a
    // connection that hears nothing is no use. Try again later.
    if (asked == 0 && generation == _generation) _drop();
  }

  void _armQuietTimer() {
    _quietTimer?.cancel();
    if (_connection == null) return;

    _quietTimer = Timer(_quiet, () {
      // Nothing heard for a while: ask the server whether it is there.
      _send({'event': 'pusher:ping', 'data': <String, dynamic>{}});
      _pongTimer?.cancel();
      _pongTimer = Timer(pongTimeout, _drop);
    });
  }

  void _closed(int generation, int? code) {
    if (generation != _generation) return;
    _abandon();
    if (!_running) return;

    // 4000-4099: the server will never accept this connection (wrong key,
    // app switched off). Stop; the app keeps checking on its own.
    if (code != null && code >= 4000 && code < 4100) {
      _refused = _target;
      _running = false;
      _setState(LiveSocketState.off);
      return;
    }

    // 4200-4299: the server asks for a reconnect straight away.
    if (code != null && code >= 4200 && code < 4300) {
      _attempt = 0;
      _setState(LiveSocketState.waiting);
      _reconnectTimer = Timer(Duration.zero, () => unawaited(_open()));
      return;
    }

    _retry();
  }

  /// Give up on this connection and try again after a wait.
  void _drop() {
    _abandon();
    if (_running) _retry();
  }

  void _retry() {
    _attempt++;
    _setState(LiveSocketState.waiting);
    _reconnectTimer?.cancel();
    _reconnectTimer = Timer(_backoff(_attempt), () => unawaited(_open()));
  }

  /// Forget the current connection, if any, and every timer.
  void _abandon() {
    _generation++;
    _quietTimer?.cancel();
    _pongTimer?.cancel();
    _reconnectTimer?.cancel();
    _quietTimer = _pongTimer = _reconnectTimer = null;
    unawaited(_subscription?.cancel());
    _subscription = null;
    final connection = _connection;
    _connection = null;
    if (connection != null) unawaited(connection.close().catchError((Object _) {}));
    _socketId = null;
    _joined.clear();
  }

  void _send(Map<String, dynamic> message) {
    try {
      _connection?.send(jsonEncode(message));
    } catch (_) {
      // A send on a closing socket: the close itself will be reported.
    }
  }

  void _setState(LiveSocketState state) {
    if (_state == state) return;
    _state = state;
    onStateChanged?.call(state);
  }

  /// A message or its data: the protocol sends data as a JSON string inside
  /// the JSON message, though some servers send an object.
  static Map<String, dynamic>? _decode(Object? value) {
    try {
      final decoded = value is String ? jsonDecode(value) : value;
      if (decoded is Map<String, dynamic>) return decoded;
      if (decoded is Map) return decoded.cast<String, dynamic>();
    } catch (_) {
      // Not JSON: ignored.
    }
    return null;
  }

  /// 1, 2, 5, 10, 30 s, then every minute: a phone in a dead zone should not
  /// spend its battery redialling, and should still come back on its own.
  static Duration defaultBackoff(int attempt) {
    const steps = [1, 2, 5, 10, 30, 60];
    final index = (attempt - 1).clamp(0, steps.length - 1);
    return Duration(seconds: steps[index]);
  }
}
