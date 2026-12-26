import 'dart:async';

import 'package:flutter/foundation.dart';

import 'call_api.dart';
import 'call_media.dart';
import 'call_models.dart';
import 'call_ringer.dart';

/// One phone's side of in-app calls (docs/ops/in-app-calls.md): what the call
/// screen shows, and every step between pressing "Call" and hanging up.
///
/// The server decides who may call whom and keeps the record; this class
/// connects the sound. How the two phones connect:
///
/// 1. The caller asks the server for a call; the other phone rings (push,
///    or the live-update socket when the app is open).
/// 2. The callee answers. The caller, learning it, opens the microphone and
///    sends an offer; the callee answers it; both send their network
///    candidates. All of it through the server ([CallApi.send], read back
///    with [CallApi.read] about once a second until connected).
/// 3. The sound goes phone to phone, or through our relay.
///
/// One call at a time. After a call ends, [phase] stays [CallPhase.ended]
/// with [ended] saying why, until [dismiss].
class CallController extends ChangeNotifier {
  CallController({
    required CallApi api,
    required CallMedia Function() media,
    CallRinger? ringer,
    this.autoPoll = true,
    this.setupPollEvery = const Duration(milliseconds: 1500),
    this.talkingPollEvery = const Duration(seconds: 4),
    this.connectTimeout = const Duration(seconds: 30),
    DateTime Function()? now,
  })  : _api = api,
        _mediaFactory = media,
        _ringer = ringer,
        _now = now ?? DateTime.now {
    _ringerActions = _ringer?.actions.listen(_onRinger);
  }

  final CallApi _api;
  final CallMedia Function() _mediaFactory;
  final CallRinger? _ringer;
  final DateTime Function() _now;

  /// Off in tests, which call [poll] and [checkTimeouts] themselves.
  final bool autoPoll;
  final Duration setupPollEvery;
  final Duration talkingPollEvery;

  /// How long answered phones may take to connect before giving up.
  final Duration connectTimeout;

  StreamSubscription<RingerAction>? _ringerActions;
  StreamSubscription<CallMediaEvent>? _mediaEvents;
  CallMedia? _media;
  Timer? _timer;
  /// The read under way, if any; a second [poll] waits for it.
  Future<void>? _pollRun;
  bool _pollAgain = false;
  int _lastSignal = 0;
  bool _offerSent = false;
  bool _answerSent = false;
  final List<String> _pendingCandidates = [];
  bool _flushing = false;
  DateTime? _connectingSince;

  CallPhase _phase = CallPhase.idle;
  CallInfo? _call;
  CallEnd? _ended;
  CallResponse? _refusal;
  DateTime? _talkingSince;
  bool _muted = false;
  bool _speaker = false;
  bool _poorNetwork = false;

  CallPhase get phase => _phase;

  /// The call on screen, if any.
  CallInfo? get call => _call;

  /// Why the call is over, once [phase] is [CallPhase.ended].
  CallEnd? get ended => _ended;

  /// The server's refusal, for [CallEnd.notAllowed] and [CallEnd.unavailable]:
  /// its sentence ([CallResponse.message]) and reason.
  CallResponse? get refusal => _refusal;

  /// When the two started talking, for the timer.
  DateTime? get talkingSince => _talkingSince;

  bool get muted => _muted;
  bool get speakerOn => _speaker;

  /// The sound is getting through badly, or the connection dropped for a
  /// moment: the screen says so.
  bool get poorNetwork => _poorNetwork || _phase == CallPhase.reconnecting;

  /// Whether our relay is available for this call; without it, phones on
  /// mobile data often cannot reach each other.
  bool get relayAvailable => _call?.connection?.relay ?? true;

  bool get busy => _phase != CallPhase.idle && _phase != CallPhase.ended;

  /// How long the call has lasted so far.
  Duration get elapsed => _talkingSince == null ? Duration.zero : _now().difference(_talkingSince!);

  // ------------------------------------------------------------ calling --

  /// The customer calls the driver of [orderId].
  Future<void> callDriverOfOrder(String orderId) => _start(() => _api.callDriverOfOrder(orderId));

  /// The driver calls the customer of [deliveryId].
  Future<void> callCustomerOfDelivery(String deliveryId) => _start(() => _api.callCustomerOfDelivery(deliveryId));

  /// The driver calls the restaurant of their delivery.
  Future<void> callRestaurantOfDelivery(String deliveryId) => _start(() => _api.callRestaurantOfDelivery(deliveryId));

  Future<void> _start(Future<CallInfo> Function() start) async {
    if (busy) return;
    _reset();
    _setPhase(CallPhase.starting);

    final CallInfo call;
    try {
      call = await start();
    } on CallApiException catch (e) {
      _refusal = e.response;
      _finish(e.response.reason != null ? CallEnd.notAllowed : CallEnd.unavailable);
      return;
    } catch (_) {
      _finish(CallEnd.unavailable);
      return;
    }

    _call = call;
    _setPhase(CallPhase.ringingOut);
    unawaited(_ringer?.startOutgoing(call).catchError((Object _) {}));
    _schedule();
  }

  // ------------------------------------------------------------- called --

  /// Someone is calling: from a push, the live-update socket, or
  /// [checkForIncoming]. Ignored while already in a call, or for a call
  /// already shown.
  Future<void> incoming(CallInfo call, {bool showSystemScreen = true}) async {
    if (call.outgoing || !call.isLive) return;
    if (_call?.id == call.id && busy) return;
    if (busy) return;

    _reset();
    _call = call;
    _setPhase(CallPhase.ringingIn);
    if (showSystemScreen) unawaited(_ringer?.showIncoming(call).catchError((Object _) {}));
    _schedule();
  }

  /// Asks the server whether a call is ringing for this phone (the app came
  /// to the front, or a push said so), and shows it.
  Future<void> checkForIncoming() async {
    if (busy) return;
    try {
      final call = await _api.current();
      if (call == null) return;
      if (call.outgoing) return;
      // Answered on the system screen before the app was running.
      final answered = await _ringer?.answeredCalls() ?? const <String>[];
      if (call.status == 'ringing') {
        await incoming(call, showSystemScreen: !answered.contains(call.id));
        if (answered.contains(call.id)) await accept();
      }
    } catch (_) {
      // Nothing to show; the next push or socket event tries again.
    }
  }

  /// A push or socket event about [callId]: read it now.
  void wake([String? callId]) {
    if (!busy || (callId != null && callId != _call?.id)) return;
    unawaited(poll());
  }

  Future<void> accept() async {
    final call = _call;
    if (call == null || _phase != CallPhase.ringingIn) return;
    _setPhase(CallPhase.connecting);
    _connectingSince = _now();

    try {
      _call = call.merge(await _api.accept(call.id));
    } on CallApiException catch (e) {
      _refusal = e.response;
      await _closeMedia();
      final status = e.response.details['status'];
      _finish(status == 'cancelled' ? CallEnd.cancelled : (status == 'missed' ? CallEnd.missed : CallEnd.unavailable));
      return;
    } catch (_) {
      _finish(CallEnd.unavailable);
      return;
    }

    if (!await _openMedia()) return;
    _schedule();
    unawaited(poll());
  }

  Future<void> decline() async {
    final call = _call;
    if (call == null || _phase != CallPhase.ringingIn) return;
    _finish(CallEnd.declined);
    try {
      await _api.decline(call.id);
    } catch (_) {
      // It stops ringing for the caller when it rings out.
    }
  }

  // --------------------------------------------------------- in a call --

  Future<void> hangUp() async {
    final call = _call;
    if (call == null || !busy) return;
    if (_phase == CallPhase.ringingIn) return decline();

    _finish(CallEnd.hungUp);
    try {
      await _api.end(call.id);
    } catch (_) {
      // The server closes it on its own after the longest allowed.
    }
  }

  Future<void> setMuted(bool muted) async {
    _muted = muted;
    notifyListeners();
    await _media?.setMuted(muted);
  }

  Future<void> setSpeaker(bool on) async {
    _speaker = on;
    notifyListeners();
    await _media?.setSpeaker(on);
  }

  /// Back to no call, after the end screen.
  void dismiss() {
    if (_phase != CallPhase.ended) return;
    _reset();
    _setPhase(CallPhase.idle);
  }

  // ----------------------------------------------------------- reading --

  /// Reads the call and the other phone's messages. Called on a timer, and
  /// at once when a push or the socket says something changed.
  /// A call while a read is under way makes that read go round once more
  /// and waits for it, so whoever asked sees what the server had by then.
  @visibleForTesting
  Future<void> poll() {
    final running = _pollRun;
    if (running != null) {
      _pollAgain = true;
      return running;
    }
    return _pollRun = _pollLoop().whenComplete(() => _pollRun = null);
  }

  Future<void> _pollLoop() async {
    try {
      do {
        _pollAgain = false;
        final call = _call;
        if (call == null || !busy || _phase == CallPhase.starting) return;

        final ({CallInfo call, List<CallSignal> signals, int lastId}) read;
        try {
          read = await _api.read(call.id, _lastSignal);
        } on CallApiException catch (e) {
          // The call is gone for this account (404): it is over.
          if (e.response.status == 404) _finish(CallEnd.other);
          return;
        } catch (_) {
          return; // No signal for a moment: the next poll tries again.
        }
        if (_call?.id != call.id || !busy) return;

        _call = call.merge(read.call);
        _lastSignal = read.lastId;
        await _follow(read.call);
        if (!busy) return;
        for (final signal in read.signals) {
          await _receive(signal);
        }
      } while (_pollAgain && busy);
    } finally {
      checkTimeouts();
    }
  }

  /// Gives up on phones that answered but never connected.
  @visibleForTesting
  void checkTimeouts() {
    final since = _connectingSince;
    if (_phase == CallPhase.connecting && since != null && _now().difference(since) > connectTimeout) {
      unawaited(_failAndTell('failed'));
    }
    if (_phase == CallPhase.reconnecting && since != null && _now().difference(since) > connectTimeout) {
      unawaited(_failAndTell('network'));
    }
  }

  Future<void> _follow(CallInfo server) async {
    switch (server.status) {
      case 'active':
        // The other person answered my call: connect.
        if (_phase == CallPhase.ringingOut) {
          _setPhase(CallPhase.connecting);
          _connectingSince = _now();
          if (!await _openMedia()) return;
          await _sendOffer();
        }
      case 'ringing':
        break;
      case 'declined':
        _finish(_call?.outgoing == true ? CallEnd.remoteDeclined : CallEnd.declined);
      case 'missed':
        _finish(_call?.outgoing == true ? CallEnd.noAnswer : CallEnd.missed);
      case 'cancelled':
        _finish(_call?.outgoing == true ? CallEnd.hungUp : CallEnd.cancelled);
      case 'failed':
        _finish(CallEnd.failed);
      case 'ended':
        _finish(server.endReason == 'timeout' ? CallEnd.other : CallEnd.remoteHungUp);
      default:
        _finish(CallEnd.other);
    }
  }

  Future<void> _receive(CallSignal signal) async {
    final media = _media;
    if (media == null) return;

    try {
      switch (signal.kind) {
        case 'offer':
          if (_call?.outgoing == false && !_answerSent) {
            final answer = await media.acceptOffer(signal.payload);
            _answerSent = true;
            await _api.send(_call!.id, [(kind: 'answer', payload: answer)]);
            await _flushCandidates();
          }
        case 'answer':
          if (_call?.outgoing == true) await media.acceptAnswer(signal.payload);
        case 'candidate':
          await media.addRemoteCandidate(signal.payload);
      }
    } catch (_) {
      await _failAndTell('failed');
    }
  }

  // ------------------------------------------------------------- media --

  Future<bool> _openMedia() async {
    final media = _mediaFactory();
    _media = media;
    _mediaEvents = media.events.listen(_onMedia);

    try {
      await media.open(_call?.connection?.iceServers ?? const []);
      await media.setSpeaker(_speaker);
      return true;
    } on CallMediaException catch (e) {
      await _failAndTell('failed', reason: e.reason == 'microphone' ? CallEnd.microphoneDenied : CallEnd.failed);
      return false;
    } catch (_) {
      await _failAndTell('failed');
      return false;
    }
  }

  Future<void> _sendOffer() async {
    final media = _media;
    final call = _call;
    if (media == null || call == null || _offerSent) return;

    try {
      final offer = await media.createOffer();
      _offerSent = true;
      await _api.send(call.id, [(kind: 'offer', payload: offer)]);
      await _flushCandidates();
    } catch (_) {
      await _failAndTell('failed');
    }
  }

  void _onMedia(CallMediaEvent event) {
    switch (event) {
      case LocalCandidate(:final payload):
        _pendingCandidates.add(payload);
        // Never before the offer or answer they belong to.
        if ((_call?.outgoing == true && _offerSent) || (_call?.outgoing == false && _answerSent)) {
          unawaited(_flushCandidates());
        }
      case LinkChanged(:final state):
        _onLink(state);
      case QualityChanged(:final poor):
        if (poor != _poorNetwork) {
          _poorNetwork = poor;
          notifyListeners();
        }
    }
  }

  void _onLink(MediaLink state) {
    switch (state) {
      case MediaLink.connected:
        if (_phase == CallPhase.connecting || _phase == CallPhase.reconnecting) {
          _talkingSince ??= _now();
          _connectingSince = null;
          _setPhase(CallPhase.connected);
          final id = _call?.id;
          if (id != null) unawaited(_ringer?.connected(id).catchError((Object _) {}));
          _schedule();
        }
      case MediaLink.disconnected:
        if (_phase == CallPhase.connected) {
          _connectingSince = _now();
          _setPhase(CallPhase.reconnecting);
          _schedule();
        }
      case MediaLink.failed:
        if (busy) unawaited(_failAndTell(_phase == CallPhase.connecting ? 'failed' : 'network'));
      case MediaLink.connecting:
      case MediaLink.closed:
        break;
    }
    // A connection that dropped and does not come back is given up like one
    // that never connected.
    if (_phase == CallPhase.reconnecting) {
      final since = _connectingSince;
      if (since != null && _now().difference(since) > connectTimeout) unawaited(_failAndTell('network'));
    }
  }

  Future<void> _flushCandidates() async {
    final call = _call;
    if (call == null || _flushing || _pendingCandidates.isEmpty) return;
    _flushing = true;
    try {
      while (_pendingCandidates.isNotEmpty && busy) {
        final batch = List<String>.of(_pendingCandidates);
        _pendingCandidates.clear();
        await _api.send(call.id, [for (final c in batch) (kind: 'candidate', payload: c)]);
      }
    } catch (_) {
      // One lost batch is not fatal: other candidates usually suffice.
    } finally {
      _flushing = false;
    }
  }

  Future<void> _failAndTell(String serverReason, {CallEnd reason = CallEnd.failed}) async {
    final call = _call;
    if (call == null || !busy) return;
    _finish(reason);
    try {
      await _api.end(call.id, reason: serverReason);
    } catch (_) {}
  }

  // ------------------------------------------------------------ system --

  void _onRinger(RingerAction action) {
    if (action.callId != _call?.id) {
      // Answered on the system screen before this controller knew the call.
      if (action.type == RingerActionType.accepted && !busy) {
        unawaited(() async {
          try {
            final call = await _api.show(action.callId);
            await incoming(call, showSystemScreen: false);
            await accept();
          } catch (_) {}
        }());
      }
      return;
    }

    switch (action.type) {
      case RingerActionType.accepted:
        unawaited(accept());
      case RingerActionType.declined:
        unawaited(_phase == CallPhase.ringingIn ? decline() : hangUp());
      case RingerActionType.ended:
        unawaited(hangUp());
      case RingerActionType.timedOut:
        if (_phase == CallPhase.ringingIn) unawaited(poll());
      case RingerActionType.muted:
        unawaited(setMuted(true));
      case RingerActionType.unmuted:
        unawaited(setMuted(false));
    }
  }

  // ------------------------------------------------------------- state --

  void _schedule() {
    _timer?.cancel();
    if (!autoPoll || !busy) return;
    final every = _phase == CallPhase.connected ? talkingPollEvery : setupPollEvery;
    _timer = Timer.periodic(every, (_) => unawaited(poll()));
  }

  void _finish(CallEnd reason) {
    if (_phase == CallPhase.ended) return;
    _ended = reason;
    _timer?.cancel();
    _timer = null;
    final id = _call?.id;
    if (id != null) unawaited(_ringer?.end(id).catchError((Object _) {}));
    unawaited(_closeMedia());
    _setPhase(CallPhase.ended);
  }

  Future<void> _closeMedia() async {
    final media = _media;
    _media = null;
    await _mediaEvents?.cancel();
    _mediaEvents = null;
    try {
      await media?.close();
    } catch (_) {}
  }

  void _reset() {
    _timer?.cancel();
    _timer = null;
    _call = null;
    _ended = null;
    _refusal = null;
    _talkingSince = null;
    _connectingSince = null;
    _muted = false;
    _speaker = false;
    _poorNetwork = false;
    _lastSignal = 0;
    _offerSent = false;
    _answerSent = false;
    _pendingCandidates.clear();
  }

  void _setPhase(CallPhase phase) {
    _phase = phase;
    notifyListeners();
  }

  @override
  void dispose() {
    _timer?.cancel();
    unawaited(_ringerActions?.cancel());
    unawaited(_closeMedia());
    super.dispose();
  }
}
