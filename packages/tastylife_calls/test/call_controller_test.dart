import 'package:flutter_test/flutter_test.dart';
import 'package:tastylife_calls/tastylife_calls.dart';

import 'fakes.dart';

void main() {
  late FakeServer server;
  late FakeMedia media;
  late FakeRinger ringer;
  late DateTime now;
  late CallController calls;

  CallController make() => CallController(
        api: CallApi(server.send),
        media: () => media = FakeMedia(),
        ringer: ringer,
        autoPoll: false,
        now: () => now,
      );

  setUp(() {
    server = FakeServer();
    media = FakeMedia();
    ringer = FakeRinger();
    now = DateTime.utc(2026, 12, 11, 12);
    calls = make();
  });

  tearDown(() => calls.dispose());

  Future<void> settle() => Future<void>.delayed(Duration.zero);

  group('calling', () {
    test('rings, connects when answered, and keeps time from the moment both talk', () async {
      await calls.callDriverOfOrder('order-1');

      expect(calls.phase, CallPhase.ringingOut);
      expect(calls.call!.otherFirstName, 'Patrick');
      expect(ringer.log, ['outgoing']);
      expect(server.requests.first, 'POST /customer/orders/order-1/calls');

      // Nobody answered yet: still ringing, no microphone open.
      await calls.poll();
      expect(calls.phase, CallPhase.ringingOut);
      expect(media.log, isEmpty);

      // Answered: the microphone opens with our relay, the offer goes out.
      server.otherSide('active');
      await calls.poll();
      expect(calls.phase, CallPhase.connecting);
      expect(media.iceServers, hasLength(2));
      expect(media.log, ['open', 'offer']);
      expect(server.signals.single['kind'], 'offer');

      // Candidates gathered after the offer follow it.
      media.emit(const LocalCandidate('{"candidate":"a"}'));
      await settle();
      expect(server.signals.map((s) => s['kind']), ['offer', 'candidate']);

      // The answer and the other side's candidates come back.
      server.otherSends('answer', '{"type":"answer"}');
      server.otherSends('candidate', '{"candidate":"b"}');
      await calls.poll();
      expect(media.log.skip(2), ['accept-answer {"type":"answer"}', 'candidate {"candidate":"b"}']);

      now = now.add(const Duration(seconds: 3));
      media.emit(const LinkChanged(MediaLink.connected));
      await settle();
      expect(calls.phase, CallPhase.connected);
      expect(ringer.log.last, 'connected');

      now = now.add(const Duration(seconds: 42));
      expect(calls.elapsed, const Duration(seconds: 42));

      await calls.hangUp();
      expect(calls.phase, CallPhase.ended);
      expect(calls.ended, CallEnd.hungUp);
      expect(server.call!['status'], 'ended');
      expect(media.closed, isTrue);
      expect(ringer.log.last, 'end');
    });

    test('says when the other person declines, or nobody answers', () async {
      await calls.callDriverOfOrder('order-1');
      server.otherSide('declined');
      await calls.poll();
      expect(calls.ended, CallEnd.remoteDeclined);

      calls.dismiss();
      expect(calls.phase, CallPhase.idle);

      await calls.callDriverOfOrder('order-1');
      server.otherSide('missed');
      await calls.poll();
      expect(calls.ended, CallEnd.noAnswer);
    });

    test('hanging up while it rings cancels the call', () async {
      await calls.callCustomerOfDelivery('delivery-1');
      expect(server.requests.first, 'POST /driver/delivery/delivery-1/calls');

      await calls.hangUp();
      expect(calls.ended, CallEnd.hungUp);
      expect(server.call!['status'], 'cancelled');
    });

    test("a refusal keeps the server's reason and sentence", () async {
      server.refuseStart = const CallResponse.failed(
        message: 'Calls are possible during the delivery and up to 30 minutes after it.',
        status: 409,
        details: {'reason': 'window_closed'},
      );
      await calls.callDriverOfOrder('order-1');

      expect(calls.phase, CallPhase.ended);
      expect(calls.ended, CallEnd.notAllowed);
      expect(calls.refusal!.reason, 'window_closed');
      expect(calls.refusal!.message, contains('30 minutes'));
    });

    test('no connection to TastyLife: unavailable', () async {
      server.offline = true;
      await calls.callDriverOfOrder('order-1');
      expect(calls.ended, CallEnd.unavailable);
    });

    test('a refused microphone ends the call and tells the server it failed', () async {
      // The controller made in setUp is left unused (and is disposed in tearDown).
      final refusing = CallController(
        api: CallApi(server.send),
        media: () => FakeMedia()..refuseMicrophone = true,
        autoPoll: false,
        now: () => now,
      );
      addTearDown(refusing.dispose);

      await refusing.callDriverOfOrder('order-1');
      server.otherSide('active');
      await refusing.poll();

      expect(refusing.ended, CallEnd.microphoneDenied);
      expect(server.requests.last, 'POST /calls/${server.id}/end failed');
    });

    test('phones that answered but cannot connect give up after the time limit', () async {
      await calls.callDriverOfOrder('order-1');
      server.otherSide('active');
      await calls.poll();
      expect(calls.phase, CallPhase.connecting);

      now = now.add(const Duration(seconds: 31));
      calls.checkTimeouts();
      await settle();
      expect(calls.ended, CallEnd.failed);
      expect(server.requests.last, 'POST /calls/${server.id}/end failed');
    });
  });

  group('being called', () {
    test('rings, answers the offer, and ends when the other person hangs up', () async {
      server.me = 'driver';
      final call = server.ringingForMe();
      await calls.incoming(call);

      expect(calls.phase, CallPhase.ringingIn);
      expect(ringer.log, ['incoming Jérôme']);

      await calls.accept();
      expect(calls.phase, CallPhase.connecting);
      expect(server.call!['status'], 'active');
      expect(media.log, ['open']);

      server.otherSends('offer', '{"type":"offer"}');
      server.otherSends('candidate', '{"candidate":"c"}');
      await calls.poll();
      expect(media.log, ['open', 'accept-offer {"type":"offer"}', 'candidate {"candidate":"c"}']);
      expect(server.signals.last['kind'], 'answer');

      media.emit(const LinkChanged(MediaLink.connected));
      await settle();
      expect(calls.phase, CallPhase.connected);

      server.otherSide('ended');
      await calls.poll();
      expect(calls.ended, CallEnd.remoteHungUp);
    });

    test('answering on the system screen works like the in-app button', () async {
      final call = server.ringingForMe();
      await calls.incoming(call);

      ringer.press(RingerActionType.accepted, call.id);
      await settle();
      await settle();
      expect(calls.phase, CallPhase.connecting);
      expect(server.call!['status'], 'active');
    });

    test('declining, and the caller giving up first', () async {
      var call = server.ringingForMe();
      await calls.incoming(call);
      await calls.decline();
      expect(calls.ended, CallEnd.declined);
      expect(server.call!['status'], 'declined');
      expect(ringer.log.last, 'end');

      calls.dismiss();
      call = server.ringingForMe();
      await calls.incoming(call);
      server.otherSide('cancelled');
      await calls.poll();
      expect(calls.ended, CallEnd.cancelled);

      calls.dismiss();
      call = server.ringingForMe();
      await calls.incoming(call);
      server.otherSide('missed');
      await calls.poll();
      expect(calls.ended, CallEnd.missed);
    });

    test('answering a call that already stopped ringing says why', () async {
      final call = server.ringingForMe();
      await calls.incoming(call);
      server.otherSide('cancelled');

      await calls.accept();
      expect(calls.ended, CallEnd.cancelled);
    });

    test('a second call while busy is ignored; an app opened later finds a ringing call', () async {
      await calls.callDriverOfOrder('order-1');
      final other = CallInfo.fromJson({
        'id': 'another',
        'status': 'ringing',
        'direction': 'incoming',
        'me': 'customer',
        'other': {'role': 'driver', 'first_name': 'X'},
      })!;
      await calls.incoming(other);
      expect(calls.call!.id, isNot('another'));

      await calls.hangUp();
      calls.dismiss();

      server.ringingForMe();
      await calls.checkForIncoming();
      expect(calls.phase, CallPhase.ringingIn);
    });
  });

  group('in a call', () {
    Future<void> talking() async {
      await calls.callDriverOfOrder('order-1');
      server.otherSide('active');
      await calls.poll();
      media.emit(const LinkChanged(MediaLink.connected));
      await settle();
    }

    test('mute and speaker reach the microphone and the speaker', () async {
      await talking();
      await calls.setMuted(true);
      await calls.setSpeaker(true);
      expect(media.muted, isTrue);
      expect(media.speaker, isTrue);
      expect(calls.muted, isTrue);
      expect(calls.speakerOn, isTrue);
    });

    test('a poor network is shown, and a dropped connection that comes back carries on', () async {
      await talking();
      media.emit(const QualityChanged(poor: true));
      await settle();
      expect(calls.poorNetwork, isTrue);

      media.emit(const LinkChanged(MediaLink.disconnected));
      await settle();
      expect(calls.phase, CallPhase.reconnecting);

      media.emit(const QualityChanged(poor: false));
      media.emit(const LinkChanged(MediaLink.connected));
      await settle();
      expect(calls.phase, CallPhase.connected);
      expect(calls.poorNetwork, isFalse);
    });

    test('a connection that is lost for good ends the call as lost', () async {
      await talking();
      media.emit(const LinkChanged(MediaLink.failed));
      await settle();
      expect(calls.ended, CallEnd.failed);
      expect(server.requests.last, 'POST /calls/${server.id}/end network');
    });

    test('a connection that drops and never comes back is given up', () async {
      await talking();
      media.emit(const LinkChanged(MediaLink.disconnected));
      await settle();
      now = now.add(const Duration(seconds: 31));
      calls.checkTimeouts();
      await settle();
      expect(calls.ended, CallEnd.failed);
    });
  });

  test('the API reads call answers and refusals', () async {
    final info = CallInfo.fromJson({
      'id': 'c',
      'status': 'ended',
      'direction': 'incoming',
      'me': 'driver',
      'other': {'role': 'customer', 'first_name': 'Jérôme'},
      'order_reference': 'TL-1',
      'delivery_id': 'd',
      'order_id': null,
      'duration_seconds': 95,
      'end_reason': 'hangup',
    })!;
    expect(info.outgoing, isFalse);
    expect(info.isLive, isFalse);
    expect(info.durationSeconds, 95);
    expect(info.connection, isNull);
    expect(CallInfo.fromJson({'status': 'ringing'}), isNull);

    const refused = CallResponse.failed(message: 'Busy', status: 409, details: {'reason': 'busy'});
    final api = CallApi((method, path, {body, query}) async => refused);
    await expectLater(api.callDriverOfOrder('o'), throwsA(isA<CallApiException>().having((e) => e.response.reason, 'reason', 'busy')));
  });

  test('the system call screen speaks French unless the phone is in English', () {
    expect(SystemCallWords.forLanguage('fr').answer, 'Répondre');
    expect(SystemCallWords.forLanguage('ln').decline, 'Refuser');
    expect(SystemCallWords.forLanguage('en').answer, 'Answer');
  });
}
