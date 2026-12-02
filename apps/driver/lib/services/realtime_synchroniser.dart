import 'dart:async';

import '../core/api_error.dart';
import '../domain/models/delivery_models.dart';
import '../domain/repositories/driver_repository.dart';

/// Connection health, as the UI needs to show it.
enum SyncStatus { idle, connected, retrying, offline }

/// Polls the durable event feed and reports what changed.
///
/// There is no socket transport yet, and this is polling - honestly labelled
/// rather than dressed up. The backend's feed is durable and cursor-based, so
/// polling and a socket would deliver the same sequence; the only difference
/// is latency, and the server states the interval it wants.
///
/// The events themselves are treated as notifications, never as state. This
/// class reports *that* something changed and the app refetches the resource -
/// which is what makes a missed event, a replayed event and a reconnection all
/// harmless.
class RealtimeSynchroniser {
  RealtimeSynchroniser({
    required DriverRepository repository,
    this.onEvents,
    this.onStatusChanged,
    this.isIdle,
    Duration Function(int attempt)? backoff,
  }) : _repository = repository,
       _backoff = backoff ?? _defaultBackoff;

  final DriverRepository _repository;

  /// Called with the types that arrived, deduplicated.
  final void Function(Set<String> eventTypes)? onEvents;

  final void Function(SyncStatus status)? onStatusChanged;

  final Duration Function(int attempt) _backoff;

  /// True while the driver is off shift with nothing in hand. Nothing can be
  /// offered to them then, so the feed is read far less often (audit DA-12):
  /// polling every 3 seconds all day was about 1,200 requests an hour.
  final bool Function()? isIdle;

  /// How long the server asked us to wait, from the last batch.
  Duration _serverWait = const Duration(seconds: 3);
  bool _moreWaiting = false;

  static const idleWait = Duration(seconds: 30);

  Timer? _timer;
  bool _running = false;
  int _cursor = 0;
  int _consecutiveFailures = 0;
  SyncStatus _status = SyncStatus.idle;

  /// Event ids already delivered.
  ///
  /// The cursor normally prevents repeats, but a failed write of the cursor or
  /// an overlapping poll can re-deliver one, and acting twice on
  /// "delivery.assigned" is not free. Bounded so a long shift cannot grow it
  /// without limit.
  final _seenEventIds = <String>{};
  static const _seenLimit = 500;

  int get cursor => _cursor;

  SyncStatus get status => _status;

  bool get isRunning => _running;

  /// Resume from a saved cursor.
  ///
  /// Starting from 0 after a restart would replay the whole shift's events;
  /// starting from "now" would skip whatever arrived while the app was closed.
  /// The saved cursor is the only answer that is right in both directions.
  void restoreCursor(int cursor) => _cursor = cursor;

  void start() {
    if (_running) return;
    _running = true;
    _scheduleNext(Duration.zero);
  }

  /// Read the feed now instead of waiting out a slow interval.
  void wake() {
    if (_running) _scheduleNext(Duration.zero);
  }

  void stop() {
    _running = false;
    _timer?.cancel();
    _timer = null;
    _setStatus(SyncStatus.idle);
  }

  /// One poll. Exposed so tests can drive it without waiting on a timer.
  Future<void> pollOnce() async {
    final result = await _repository.events(since: _cursor);

    final failure = result.failureOrNull;

    if (failure != null) {
      _handleFailure(failure);
      return;
    }

    _consecutiveFailures = 0;
    _setStatus(SyncStatus.connected);

    final batch = result.valueOrNull;
    if (batch == null) return;

    // The server's interval, within sane bounds, rather than a fixed 3 s.
    _serverWait = Duration(seconds: batch.pollAfterSeconds.clamp(1, 60));
    _moreWaiting = batch.hasMore;

    final fresh = <RealtimeEvent>[];

    for (final event in batch.events) {
      if (_seenEventIds.add(event.eventId)) fresh.add(event);
    }

    _trimSeen();

    // Advance even when everything was a duplicate, or a repeated batch would
    // be re-fetched forever.
    if (batch.cursor > _cursor) _cursor = batch.cursor;

    if (fresh.isNotEmpty) {
      onEvents?.call(fresh.map((e) => e.type).toSet());
    }
  }

  void _handleFailure(ApiFailure failure) {
    /*
     * A failed poll must never break the delivery flow.
     *
     * The driver's actions go through their own calls; this only decides how
     * quickly the screen learns about changes. So a failure here backs off and
     * shows an offline state, and does not touch anything the driver is doing.
     */
    _consecutiveFailures++;

    _setStatus(failure.code.endsSession ? SyncStatus.offline : SyncStatus.retrying);

    if (failure.code.endsSession) stop();
  }

  void _scheduleNext(Duration delay) {
    _timer?.cancel();

    if (!_running) return;

    _timer = Timer(delay, () async {
      if (!_running) return;

      await pollOnce();

      // Bounded backoff: a driver in a dead zone should not hammer the radio,
      // and should still recover on their own once signal returns.
      _scheduleNext(nextDelay);
    });
  }

  /// When to read the feed next. Exposed for tests.
  Duration get nextDelay {
    if (_consecutiveFailures > 0) return _backoff(_consecutiveFailures);
    // A full page means more is already waiting: fetch it now.
    if (_moreWaiting) return Duration.zero;
    if (isIdle?.call() ?? false) return _serverWait > idleWait ? _serverWait : idleWait;
    return _serverWait;
  }

  void _setStatus(SyncStatus status) {
    if (_status == status) return;
    _status = status;
    onStatusChanged?.call(status);
  }

  void _trimSeen() {
    if (_seenEventIds.length <= _seenLimit) return;

    final excess = _seenEventIds.length - _seenLimit;
    final toRemove = _seenEventIds.take(excess).toList();
    _seenEventIds.removeAll(toRemove);
  }

  static Duration _defaultBackoff(int attempt) {
    const steps = [3, 5, 10, 20, 30];
    final index = (attempt - 1).clamp(0, steps.length - 1);
    return Duration(seconds: steps[index]);
  }
}
