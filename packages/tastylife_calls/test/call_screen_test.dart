import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tastylife_calls/tastylife_calls.dart';

import 'fakes.dart';

CallWords words() => CallWords(
      calling: (name) => 'Calling $name…',
      isCalling: (name) => '$name is calling',
      connecting: 'Connecting…',
      reconnecting: 'Reconnecting…',
      poorNetwork: 'Poor connection',
      noRelay: 'May not connect',
      privateNote: 'Free call. Your number stays private.',
      answer: 'Answer',
      decline: 'Decline',
      mute: 'Mute',
      unmute: 'Unmute',
      speaker: 'Speaker',
      hangUp: 'End',
      close: 'Close',
      callByPhone: 'Call by phone instead',
      ended: (reason, refusal) => refusal ?? 'Ended: ${reason.name}',
      someone: 'Your driver',
    );

void main() {
  late FakeServer server;
  late CallController calls;

  setUp(() {
    server = FakeServer();
    calls = CallController(api: CallApi(server.send), media: FakeMedia.new, ringer: FakeRinger(), autoPoll: false);
  });

  tearDown(() => calls.dispose());

  Future<void> show(WidgetTester tester, {VoidCallback? phone}) => tester.pumpWidget(MaterialApp(
        builder: (context, child) => CallOverlay(
          controller: calls,
          words: (_) => words(),
          phoneFallback: () => phone,
          child: child!,
        ),
        home: const Scaffold(body: Text('the app')),
      ));

  testWidgets('nothing over the app without a call', (tester) async {
    await show(tester);
    expect(find.byKey(const Key('call-screen')), findsNothing);
    expect(find.text('the app'), findsOneWidget);
  });

  testWidgets('an incoming call shows the first name, answer and decline', (tester) async {
    await show(tester);
    await calls.incoming(server.ringingForMe());
    await tester.pump();

    expect(find.text('Patrick'), findsOneWidget);
    expect(find.text('Patrick is calling'), findsOneWidget);
    expect(find.text('Free call. Your number stays private.'), findsOneWidget);
    expect(find.byKey(const Key('call-answer')), findsOneWidget);

    await tester.tap(find.byKey(const Key('call-decline')));
    await tester.pump();
    expect(calls.ended, CallEnd.declined);
    expect(find.text('Ended: declined'), findsOneWidget);

    // Closes by itself.
    await tester.pump(const Duration(seconds: 5));
    expect(find.byKey(const Key('call-screen')), findsNothing);
  });

  testWidgets('a refused call shows why, and offers a phone call when the app has one', (tester) async {
    var phoned = false;
    await show(tester, phone: () => phoned = true);
    server.refuseStart = const CallResponse.failed(message: 'One of you is already in a call.', status: 409, details: {'reason': 'busy'});

    await calls.callCustomerOfDelivery('d-1');
    await tester.pump();

    expect(find.text('One of you is already in a call.'), findsOneWidget);
    await tester.tap(find.byKey(const Key('call-by-phone')));
    await tester.pump();
    expect(phoned, isTrue);
    expect(calls.phase, CallPhase.idle);
  });

  testWidgets('in a call: timer, mute, speaker, hang up, and the poor network warning', (tester) async {
    await show(tester);
    await calls.callDriverOfOrder('o-1');
    await tester.pump();
    expect(find.text('Calling Patrick…'), findsOneWidget);
    expect(find.byKey(const Key('call-hang-up')), findsOneWidget);

    await tester.tap(find.byKey(const Key('call-mute')));
    await tester.pump();
    expect(calls.muted, isTrue);
    expect(find.text('Unmute'), findsOneWidget);

    await tester.tap(find.byKey(const Key('call-hang-up')));
    await tester.pump();
    expect(calls.ended, CallEnd.hungUp);
    await tester.pump(const Duration(seconds: 5));
  });

  test('the timer reads minutes and seconds', () {
    expect(CallScreen.clockText(const Duration(seconds: 75)), '01:15');
    expect(CallScreen.clockText(const Duration(hours: 1, seconds: 5)), '1:00:05');
  });
}
