import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/services/live_socket.dart';
import 'package:driver/services/realtime_synchroniser.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_live_connection.dart';
import 'support/fake_repository.dart';

RealtimeEvent event(int id, String eventId, String type) =>
    RealtimeEvent(id: id, eventId: eventId, type: type, payload: const {});

void main() {
  late FakeDriverRepository repository;
  late List<Set<String>> delivered;
  late List<SyncStatus> statuses;
  late RealtimeSynchroniser sync;

  setUp(() {
    repository = FakeDriverRepository();
    delivered = [];
    statuses = [];
    sync = RealtimeSynchroniser(
      repository: repository,
      onEvents: delivered.add,
      onStatusChanged: statuses.add,
    );
  });

  test('events are reported and the cursor advances', () async {
    repository.eventsResult = Success(
      RealtimeBatch(
        events: [event(1, 'a', 'delivery.assigned'), event(2, 'b', 'order.changed')],
        cursor: 2,
        hasMore: false,
        pollAfterSeconds: 3,
      ),
    );

    await sync.pollOnce();

    expect(delivered.single, {'delivery.assigned', 'order.changed'});
    expect(sync.cursor, 2);
    expect(repository.requestedCursors, [0]);
  });

  test('the next poll asks from the new cursor', () async {
    repository.eventsResult = Success(
      RealtimeBatch(
        events: [event(7, 'a', 'delivery.stage_changed')],
        cursor: 7,
        hasMore: false,
        pollAfterSeconds: 3,
      ),
    );

    await sync.pollOnce();
    await sync.pollOnce();

    // Otherwise every poll would replay the shift from the beginning.
    expect(repository.requestedCursors, [0, 7]);
  });

  test('a repeated event is not delivered twice', () async {
    repository.eventsResult = Success(
      RealtimeBatch(
        events: [event(1, 'same-event', 'delivery.assigned')],
        cursor: 1,
        hasMore: false,
        pollAfterSeconds: 3,
      ),
    );

    await sync.pollOnce();

    // The same event id arriving again - an overlapping poll, or a cursor
    // write that did not stick. Acting on "delivery.assigned" twice is not
    // free, so it is filtered.
    repository.eventsResult = Success(
      RealtimeBatch(
        events: [event(1, 'same-event', 'delivery.assigned')],
        cursor: 1,
        hasMore: false,
        pollAfterSeconds: 3,
      ),
    );

    await sync.pollOnce();

    expect(delivered, hasLength(1));
  });

  test('an empty batch reports nothing rather than an empty notification', () async {
    repository.eventsResult = const Success(
      RealtimeBatch(events: [], cursor: 0, hasMore: false, pollAfterSeconds: 3),
    );

    await sync.pollOnce();

    expect(delivered, isEmpty);
  });

  test('a failed poll shows offline and does not lose the cursor', () async {
    repository.eventsResult = Success(
      RealtimeBatch(
        events: [event(4, 'a', 'order.changed')],
        cursor: 4,
        hasMore: false,
        pollAfterSeconds: 3,
      ),
    );
    await sync.pollOnce();

    repository.eventsResult = const Failure(
      ApiFailure(code: ApiErrorCode.network, message: 'No connection. We will keep trying.'),
    );

    await sync.pollOnce();

    expect(statuses, contains(SyncStatus.retrying));
    // The cursor survives, so reconnecting resumes rather than replaying.
    expect(sync.cursor, 4);
  });

  test('recovering after a failure reports connected again', () async {
    repository.eventsResult = const Failure(
      ApiFailure(code: ApiErrorCode.network, message: 'No connection.'),
    );
    await sync.pollOnce();

    repository.eventsResult = const Success(
      RealtimeBatch(events: [], cursor: 0, hasMore: false, pollAfterSeconds: 3),
    );
    await sync.pollOnce();

    expect(statuses.last, SyncStatus.connected);
  });

  test('an ended session stops the loop rather than hammering the server', () async {
    sync.start();

    repository.eventsResult = const Failure(
      ApiFailure(code: ApiErrorCode.sessionExpired, message: 'Your session has ended.'),
    );

    await sync.pollOnce();

    expect(sync.isRunning, isFalse);
    expect(statuses, contains(SyncStatus.offline));
  });

  test('a restored cursor resumes where the app left off', () async {
    sync.restoreCursor(42);

    repository.eventsResult = const Success(
      RealtimeBatch(events: [], cursor: 42, hasMore: false, pollAfterSeconds: 3),
    );

    await sync.pollOnce();

    // Starting from 0 would replay the whole shift; starting from "now" would
    // skip what arrived while the app was closed.
    expect(repository.requestedCursors, [42]);
  });

  test('the cursor advances even when every event was a duplicate', () async {
    repository.eventsResult = Success(
      RealtimeBatch(
        events: [event(1, 'x', 'order.changed')],
        cursor: 1,
        hasMore: false,
        pollAfterSeconds: 3,
      ),
    );
    await sync.pollOnce();

    repository.eventsResult = Success(
      RealtimeBatch(
        events: [event(1, 'x', 'order.changed')],
        cursor: 5,
        hasMore: false,
        pollAfterSeconds: 3,
      ),
    );
    await sync.pollOnce();

    // Otherwise a batch of duplicates would be re-fetched forever.
    expect(sync.cursor, 5);
  });

  test('stopping ends the loop', () {
    sync.start();
    expect(sync.isRunning, isTrue);

    sync.stop();

    expect(sync.isRunning, isFalse);
    expect(sync.status, SyncStatus.idle);
  });

  group('how often the feed is read (DA-12)', () {
    RealtimeBatch batch({int wait = 3, bool more = false}) =>
        RealtimeBatch(events: const [], cursor: 0, hasMore: more, pollAfterSeconds: wait);

    test('follows the interval the server asks for', () async {
      repository.eventsResult = Success(batch(wait: 7));
      await sync.pollOnce();
      expect(sync.nextDelay, const Duration(seconds: 7));
    });

    test('fetches again at once when the server says more is waiting', () async {
      repository.eventsResult = Success(batch(more: true));
      await sync.pollOnce();
      expect(sync.nextDelay, Duration.zero);
    });

    test('slows right down while the driver is off shift with nothing in hand', () async {
      var idle = true;
      final quiet = RealtimeSynchroniser(repository: repository, isIdle: () => idle);
      repository.eventsResult = Success(batch());
      await quiet.pollOnce();
      expect(quiet.nextDelay, RealtimeSynchroniser.idleWait);

      idle = false;
      expect(quiet.nextDelay, const Duration(seconds: 3));
    });
  });

  group('the live-update socket (G-20)', () {
    late List<FakeConnection> connections;
    late RealtimeSynchroniser live;

    RealtimeBatch offering({bool socket = true}) => RealtimeBatch(
      events: const [],
      cursor: 0,
      hasMore: false,
      pollAfterSeconds: 3,
      channels: const ['private-user.1', 'private-driver.3'],
      socket: socket ? const {'key': 'live-key', 'path': '/app/live-key', 'url': null} : null,
    );

    setUp(() {
      connections = [];
      live = RealtimeSynchroniser(
        repository: repository,
        onEvents: delivered.add,
        liveApiBaseUrl: 'http://127.0.0.1:8000/api/v1',
        liveConnector: (uri) async {
          final connection = FakeConnection();
          connections.add(connection);
          return connection;
        },
      );
    });

    tearDown(() => live.stop());

    Future<FakeConnection> joined() async {
      repository.eventsResult = Success(offering());
      live.start();
      await settle();
      final connection = connections.single;
      connection.says('pusher:connection_established', {'socket_id': '1.2'});
      await settle();
      connection.says('pusher_internal:subscription_succeeded', const {}, 'private-driver.3');
      await settle();
      return connection;
    }

    test("opens the socket the feed offers and joins the driver's own channel", () async {
      await joined();

      expect(live.liveSocket!.target!.uri.toString(), startsWith('ws://127.0.0.1:8000/app/live-key'));
      expect(repository.liveChannelsAsked, ['private-driver.3']);
      expect(live.liveConnected, isTrue);
    });

    test('reads the feed less often while connected, and at once when the socket says so', () async {
      final connection = await joined();

      expect(live.nextDelay, RealtimeSynchroniser.liveWait);

      final before = repository.eventCursors;
      connection.says('delivery.assigned', {'delivery_id': 'd-1', 'event_id': 'e-1'}, 'private-driver.3');
      await settle();

      expect(repository.eventCursors, greaterThan(before));
    });

    test('back to the usual interval when the socket drops, and off when the feed stops offering it', () async {
      final connection = await joined();

      await connection.hangsUp(1006);
      await settle();
      expect(live.liveConnected, isFalse);
      expect(live.nextDelay, const Duration(seconds: 3));

      repository.eventsResult = Success(offering(socket: false));
      await live.pollOnce();
      expect(live.liveSocket!.state, LiveSocketState.off);
    });

    test('stopping the synchroniser closes the socket', () async {
      final connection = await joined();
      live.stop();

      expect(connection.closed, isTrue);
      expect(live.liveConnected, isFalse);
    });
  });
}
