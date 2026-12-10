import 'package:customer/services/live_socket.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_live_connection.dart';

final target = LiveSocketTarget(
  uri: Uri.parse('wss://api.example.com/app/live-key'),
  channels: const ['private-customer.3'],
);

/// The live-update socket (tracker G-20): the Pusher protocol as the
/// live-update server speaks it, and what the app does when the connection
/// drops, is refused or goes quiet.
void main() {
  group('where to listen', () {
    test('the socket is on the API host, over wss when the API is https', () {
      final found = LiveSocketTarget.fromFeed(
        socket: const {'key': 'live-key', 'path': '/app/live-key', 'url': null},
        channels: const ['private-user.9', 'private-customer.3', 'private-customer.3'],
        apiBaseUrl: 'https://api.example.com/api/v1',
        keep: (c) => c.startsWith('private-customer.'),
        release: true,
      )!;

      expect(found.uri.scheme, 'wss');
      expect(found.uri.host, 'api.example.com');
      expect(found.uri.path, '/app/live-key');
      expect(found.uri.queryParameters['protocol'], '7');
      expect(found.channels, ['private-customer.3']);
    });

    test('a local API on a port gives ws on the same port; a full address wins', () {
      final local = LiveSocketTarget.fromFeed(
        socket: const {'key': 'k', 'path': '/app/k'},
        channels: const ['private-customer.3'],
        apiBaseUrl: 'http://10.0.2.2:8000/api/v1',
        release: false,
      )!;
      expect(local.uri.scheme, 'ws');
      expect(local.uri.port, 8000);

      final elsewhere = LiveSocketTarget.fromFeed(
        socket: const {'key': 'k', 'url': 'wss://live.example.com/app/k'},
        channels: const ['private-customer.3'],
        apiBaseUrl: 'https://api.example.com/api/v1',
        release: true,
      )!;
      expect(elsewhere.uri.host, 'live.example.com');
    });

    test('no socket, no channel, a bad key, or plain ws in a store build: nothing to open', () {
      LiveSocketTarget? find(Map<String, dynamic>? socket, List<String> channels, {bool release = false}) =>
          LiveSocketTarget.fromFeed(socket: socket, channels: channels, apiBaseUrl: 'http://127.0.0.1:8000/api/v1', release: release);

      expect(find(null, const ['private-customer.3']), isNull);
      expect(find(const {'key': 'k'}, const []), isNull);
      expect(find(const {'key': 'k'}, const ['driver.3']), isNull);
      expect(find(const {'key': 'bad key!'}, const ['private-customer.3']), isNull);
      expect(find(const {'key': 'k'}, const ['private-customer.3'], release: true), isNull);
    });

    test('the same place twice is equal, so asking again changes nothing', () {
      LiveSocketTarget? find() => LiveSocketTarget.fromFeed(
        socket: const {'key': 'k'},
        channels: const ['private-customer.3'],
        apiBaseUrl: 'https://api.example.com/api/v1',
        release: true,
      );
      expect(find(), find());
    });
  });

  group('the protocol', () {
    late List<FakeConnection> connections;
    late List<Uri> dialled;
    late List<(String, Map<String, dynamic>)> events;
    late List<LiveSocketState> states;
    late List<String> authorised;
    String? Function(String channel) answer = (_) => 'live-key:signature';
    late LiveSocket socket;

    LiveSocket build({Duration longestQuiet = const Duration(seconds: 120), Duration pongTimeout = const Duration(seconds: 30)}) {
      return LiveSocket(
        authorise: (socketId, channel) async {
          authorised.add('$socketId $channel');
          return answer(channel);
        },
        onEvent: (type, data) => events.add((type, data)),
        onStateChanged: states.add,
        connect: (uri) async {
          dialled.add(uri);
          final connection = FakeConnection();
          connections.add(connection);
          return connection;
        },
        backoff: (_) => const Duration(milliseconds: 10),
        longestQuiet: longestQuiet,
        pongTimeout: pongTimeout,
      );
    }

    Future<FakeConnection> connectAndJoin() async {
      socket.start(target);
      await settle();
      final connection = connections.last;
      connection.says('pusher:connection_established', {'socket_id': '123.456', 'activity_timeout': 30});
      await settle();
      connection.says('pusher_internal:subscription_succeeded', const {}, 'private-customer.3');
      await settle();
      return connection;
    }

    setUp(() {
      connections = [];
      dialled = [];
      events = [];
      states = [];
      authorised = [];
      answer = (_) => 'live-key:signature';
      socket = build();
    });

    tearDown(() => socket.stop());

    test('joins each channel with the signature the API gives', () async {
      final connection = await connectAndJoin();

      expect(dialled.single, target.uri);
      expect(authorised, ['123.456 private-customer.3']);
      final subscribe = connection.sent.firstWhere((m) => m['event'] == 'pusher:subscribe');
      expect(subscribe['data'], {'auth': 'live-key:signature', 'channel': 'private-customer.3'});
      expect(socket.state, LiveSocketState.connected);
      expect(states, [LiveSocketState.connecting, LiveSocketState.connected]);
    });

    test('is not "connected" until a channel is joined', () async {
      socket.start(target);
      await settle();
      connections.last.says('pusher:connection_established', {'socket_id': '1.2'});
      await settle();

      expect(socket.isConnected, isFalse);
    });

    test("answers the server's ping", () async {
      final connection = await connectAndJoin();
      connection.says('pusher:ping');
      await settle();

      expect(connection.sentEvents.last, 'pusher:pong');
    });

    test('reports events on its channels once, and nothing else', () async {
      final connection = await connectAndJoin();

      connection.says('order.changed', {'order_id': 'o-1', 'event_id': 'e-1'}, 'private-customer.3');
      connection.says('order.changed', {'order_id': 'o-1', 'event_id': 'e-1'}, 'private-customer.3');
      connection.says('offer.created', {'delivery_id': 'd-1', 'event_id': 'e-2'}, 'private-branch.4');
      connection.says('pusher:error', {'code': 4301, 'message': 'x'});
      await settle();

      expect(events.map((e) => e.$1), ['order.changed']);
      expect(events.single.$2['order_id'], 'o-1');
    });

    test('a channel the API refuses is not joined; with none joined it tries again later', () async {
      answer = (_) => null;
      socket.start(target);
      await settle();
      connections.last.says('pusher:connection_established', {'socket_id': '1.2'});
      await settle();

      expect(connections.first.sentEvents, isNot(contains('pusher:subscribe')));
      expect(connections.first.closed, isTrue);
      expect(socket.state, anyOf(LiveSocketState.waiting, LiveSocketState.connecting));

      await Future<void>.delayed(const Duration(milliseconds: 40));
      expect(connections.length, greaterThanOrEqualTo(2));
    });

    test('reconnects after a drop, and joins again', () async {
      final first = await connectAndJoin();
      await first.hangsUp(1006);
      await settle();
      expect(socket.state, LiveSocketState.waiting);

      await Future<void>.delayed(const Duration(milliseconds: 40));
      expect(connections.length, 2);

      connections.last.says('pusher:connection_established', {'socket_id': '9.9'});
      await settle();
      expect(authorised.last, '9.9 private-customer.3');
    });

    test('stops for good when the server refuses the app (4000-4099)', () async {
      final first = await connectAndJoin();
      await first.hangsUp(4001);
      await Future<void>.delayed(const Duration(milliseconds: 20));

      expect(socket.state, LiveSocketState.off);
      expect(connections.length, 1);
    });

    test('a connection that goes quiet is pinged, then replaced', () async {
      socket.stop();
      socket = build(longestQuiet: const Duration(milliseconds: 20), pongTimeout: const Duration(milliseconds: 20));
      final first = await connectAndJoin();

      await Future<void>.delayed(const Duration(milliseconds: 30));
      expect(first.sentEvents, contains('pusher:ping'));

      await Future<void>.delayed(const Duration(milliseconds: 60));
      expect(first.closed, isTrue);
      expect(connections.length, greaterThanOrEqualTo(2));
    });

    test('stopping closes the connection and nothing reconnects', () async {
      final first = await connectAndJoin();
      socket.stop();
      await Future<void>.delayed(const Duration(milliseconds: 20));

      expect(first.closed, isTrue);
      expect(socket.state, LiveSocketState.off);
      expect(connections.length, 1);
    });

    test('asking for the same target again keeps the connection; a new one replaces it', () async {
      await connectAndJoin();
      socket.start(target);
      await settle();
      expect(connections.length, 1);

      socket.start(LiveSocketTarget(uri: target.uri, channels: const ['private-customer.4']));
      await settle();
      expect(connections.length, 2);
      expect(connections.first.closed, isTrue);

      socket.start(null);
      expect(socket.state, LiveSocketState.off);
    });
  });
}
