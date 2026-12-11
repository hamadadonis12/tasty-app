// Stand-ins for the calls API, the sound and the system call screens.
import 'dart:async';

import 'package:tastylife_calls/tastylife_calls.dart';

/// A small stand-in for the calls API: one call, the two sides' messages,
/// and whatever refusal a test wants.
class FakeServer {
  Map<String, dynamic>? call;
  final List<Map<String, dynamic>> signals = [];
  final List<String> requests = [];
  CallResponse? refuseStart;
  bool offline = false;
  String me;

  FakeServer({this.me = 'customer'});

  Map<String, dynamic> _call({required bool outgoing, String status = 'ringing'}) => {
        'id': '0b7e4c4e-6a8f-4f6e-9a54-1c2d3e4f5a6b',
        'status': status,
        'direction': outgoing ? 'outgoing' : 'incoming',
        'me': me,
        'other': {'role': me == 'customer' ? 'driver' : 'customer', 'first_name': me == 'customer' ? 'Patrick' : 'Jérôme'},
        'order_reference': 'TL-1042',
        'ringing_until': '2026-12-11T12:00:45Z',
        'connection': {
          'relay': true,
          'expires_at': '2026-12-11T13:30:00Z',
          'ice_servers': [
            {'urls': ['stun:turn.example:3478']},
            {'urls': ['turn:turn.example:3478?transport=udp'], 'username': '1:x', 'credential': 'y'},
          ],
        },
      };

  String get id => call!['id'] as String;

  /// The other phone does something.
  void otherSide(String status, {String? endReason}) {
    call!['status'] = status;
    if (endReason != null) call!['end_reason'] = endReason;
  }

  void otherSends(String kind, String payload) =>
      signals.add({'id': signals.length + 1, 'from': call!['me'] == 'customer' ? 'driver' : 'customer', 'kind': kind, 'payload': payload});

  Future<CallResponse> send(String method, String path, {Map<String, dynamic>? body, Map<String, String>? query}) async {
    requests.add('$method $path${body == null ? '' : ' ${body['signals'] is List ? (body['signals'] as List).map((s) => s['kind']).join(',') : body['reason'] ?? ''}'}');
    if (offline) return const CallResponse.failed(message: 'No connection.', network: true);

    if (method == 'POST' && (path.startsWith('/customer/orders/') || path.startsWith('/driver/delivery/'))) {
      if (refuseStart != null) return refuseStart!;
      call = _call(outgoing: true);
      return CallResponse.ok(Map<String, dynamic>.of(call!));
    }
    if (path == '/calls/current') return CallResponse.ok(call == null ? null : Map<String, dynamic>.of(call!));
    if (path.endsWith('/accept')) {
      if (call!['status'] != 'ringing') {
        return CallResponse.failed(message: 'Over', status: 409, details: {'reason': 'not_ringing', 'status': call!['status']});
      }
      call!['status'] = 'active';
      return CallResponse.ok(Map<String, dynamic>.of(call!));
    }
    if (path.endsWith('/decline')) {
      call!['status'] = 'declined';
      return CallResponse.ok(Map<String, dynamic>.of(call!));
    }
    if (path.endsWith('/end')) {
      if (call!['status'] == 'ringing') {
        call!['status'] = call!['direction'] == 'outgoing' ? 'cancelled' : 'declined';
      } else if (call!['status'] == 'active') {
        call!['status'] = body?['reason'] == 'hangup' ? 'ended' : 'failed';
      }
      return CallResponse.ok(Map<String, dynamic>.of(call!));
    }
    if (method == 'POST' && path.endsWith('/signals')) {
      for (final s in body!['signals'] as List) {
        signals.add({'id': signals.length + 1, 'from': call!['me'], 'kind': s['kind'], 'payload': s['payload']});
      }
      return const CallResponse.ok({'accepted': 1});
    }
    if (method == 'GET' && path.endsWith('/signals')) {
      final after = int.parse(query!['after']!);
      final mine = call!['me'];
      final theirs = [for (final s in signals) if (s['from'] != mine && (s['id'] as int) > after) s];
      return CallResponse.ok({
        'call': Map<String, dynamic>.of(call!)..remove('connection'),
        'signals': theirs,
        'last_id': theirs.isEmpty ? after : theirs.last['id'],
      });
    }
    if (method == 'GET' && path.startsWith('/calls/')) return CallResponse.ok(Map<String, dynamic>.of(call!));
    return const CallResponse.failed(message: 'Unknown', status: 404);
  }

  /// A call ringing for this phone.
  CallInfo ringingForMe() {
    call = _call(outgoing: false);
    return CallInfo.fromJson(call)!;
  }
}

class FakeMedia implements CallMedia {
  final _events = StreamController<CallMediaEvent>.broadcast();
  final List<String> log = [];
  bool refuseMicrophone = false;
  List<Map<String, dynamic>>? iceServers;
  bool closed = false;
  bool? muted;
  bool? speaker;

  @override
  Stream<CallMediaEvent> get events => _events.stream;

  void emit(CallMediaEvent event) => _events.add(event);

  @override
  Future<void> open(List<Map<String, dynamic>> iceServers) async {
    if (refuseMicrophone) throw const CallMediaException('microphone');
    this.iceServers = iceServers;
    log.add('open');
  }

  @override
  Future<String> createOffer() async {
    log.add('offer');
    return '{"type":"offer"}';
  }

  @override
  Future<String> acceptOffer(String offer) async {
    log.add('accept-offer $offer');
    return '{"type":"answer"}';
  }

  @override
  Future<void> acceptAnswer(String answer) async => log.add('accept-answer $answer');

  @override
  Future<void> addRemoteCandidate(String candidate) async => log.add('candidate $candidate');

  @override
  Future<void> setMuted(bool muted) async => this.muted = muted;

  @override
  Future<void> setSpeaker(bool on) async => speaker = on;

  @override
  Future<void> close() async => closed = true;
}

class FakeRinger implements CallRinger {
  final _actions = StreamController<RingerAction>.broadcast();
  final List<String> log = [];

  void press(RingerActionType type, String id) => _actions.add(RingerAction(type, id));

  @override
  Stream<RingerAction> get actions => _actions.stream;

  @override
  Future<void> showIncoming(CallInfo call) async => log.add('incoming ${call.otherFirstName}');

  @override
  Future<void> startOutgoing(CallInfo call) async => log.add('outgoing');

  @override
  Future<void> connected(String callId) async => log.add('connected');

  @override
  Future<void> end(String callId) async => log.add('end');

  @override
  Future<List<String>> answeredCalls() async => const [];

  @override
  Future<String?> voipToken() async => null;
}

