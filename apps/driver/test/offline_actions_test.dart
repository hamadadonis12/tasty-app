import 'dart:convert';

import 'package:driver/app/app_config.dart';
import 'package:driver/app/locale_controller.dart';
import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/data/pending_action_store.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/domain/models/pending_action.dart';
import 'package:driver/features/delivery/delivery_screen.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/services/location_service.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Audit DA-17: actions a driver takes with no signal are kept on the phone
/// and sent, in order and once each, when the signal returns.
void main() {
  setUpAll(
    () => LocaleController(store: MemoryLanguageStore('en'), initial: const Locale('en')),
  );

  const config = AppConfig(apiBaseUrl: 'http://test', developmentTools: false, simulateLocation: false);
  const noSignal = Failure<ActiveDelivery>(
    ApiFailure(code: ApiErrorCode.network, message: 'No connection. We will keep trying.'),
  );

  late FakeDriverRepository repository;
  late InMemoryPendingActionStore store;
  late int keys;

  DriverSession build() {
    final session = DriverSession(
      repository: repository,
      locationService: FakeLocationService(
        const LocationReading(
          availability: LocationAvailability.ready,
          position: DriverPosition(lat: -4.3167, lng: 15.3),
        ),
      ),
      config: config,
      pendingActionStore: store,
      idempotencyKeys: () => 'tap-${keys++}',
      pollingEnabled: false,
    );
    addTearDown(session.dispose);
    return session;
  }

  Future<DriverSession> signedInAt(String stage) async {
    repository.profileResult = Success(profileFixture(activeDelivery: true));
    repository.activityResult = Success(activityFixture(stage: stage, delivery: deliveryFixture(stage: stage)));
    final session = build();
    await session.restore();
    return session;
  }

  setUp(() {
    repository = FakeDriverRepository();
    store = InMemoryPendingActionStore();
    keys = 0;
  });

  test('a stage change with no signal is kept, not lost, and the stage is not guessed', () async {
    final session = await signedInAt('atRestaurant');
    repository.advanceResults.add(noSignal);

    final ok = await session.advance(DeliveryStage.pickedUp);

    expect(ok, isTrue);
    expect(session.lastActionQueued, isTrue);
    expect(session.pendingActions, hasLength(1));
    expect(session.pendingActions.single.toStage, DeliveryStage.pickedUp);
    // The server has not said so yet: the screen keeps its stage.
    expect(session.stage, DeliveryStage.atRestaurant);
    // Being out of signal is not an error message.
    expect(session.banner, isNull);
    // Kept on the phone, not only in memory.
    expect(store.saved, contains('pickedUp'));
  });

  test('kept actions are sent in the order tapped, each with the key it was given', () async {
    final session = await signedInAt('arrived');

    // At the door with no signal: arrived is already known here, so the
    // driver asks for help, then types the code.
    repository.helpResult = const Failure(ApiFailure(code: ApiErrorCode.network, message: 'offline'));
    await session.requestHelp(reason: 'No answer at the gate');
    await session.submitHandoverCode('4930');

    expect(session.pendingActions.map((a) => a.kind), [PendingActionKind.help, PendingActionKind.handover]);
    final helpKey = session.pendingActions[0].key;
    final codeKey = session.pendingActions[1].key;

    // Signal again.
    repository.helpResult = null;
    repository.handoverResult = Success(deliveryFixture(stage: 'delivered'));
    repository.calls.clear();
    await session.sendPendingActions();

    final sent = repository.calls.where((c) => c.startsWith('help:') || c == 'handover').toList();
    expect(sent, ['help:delivery-1', 'handover']);
    // The same keys as when they were first tried: the server answers a
    // repeat instead of acting twice.
    expect(repository.helpKeys, [helpKey, helpKey]);
    expect(repository.handoverKeys, [codeKey]);
    expect(repository.submittedCodes, ['4930']);
    expect(session.pendingActions, isEmpty);
    expect(store.saved, isNull);
  });

  test('an action tapped while others wait goes behind them, not ahead', () async {
    final session = await signedInAt('toCustomer');
    repository.advanceResults.add(noSignal);

    await session.advance(DeliveryStage.arrived);
    final callsBefore = repository.calls.where((c) => c.startsWith('advance:')).length;

    // The code typed next must not overtake the arrival.
    await session.submitHandoverCode('1234');

    expect(repository.calls.where((c) => c.startsWith('advance:')).length, callsBefore);
    expect(repository.submittedCodes, isEmpty);
    expect(session.pendingActions.map((a) => a.kind), [PendingActionKind.advance, PendingActionKind.handover]);
  });

  test('still no signal: everything stays, in its place, for the next try', () async {
    final session = await signedInAt('atRestaurant');
    repository.advanceResults.add(noSignal);
    await session.advance(DeliveryStage.pickedUp);
    final key = session.pendingActions.single.key;

    repository.advanceResults.add(noSignal);
    await session.sendPendingActions();

    expect(session.pendingActions.single.key, key);
    expect(repository.idempotencyKeys, [key, key]);
  });

  test('a refused action is dropped with what depended on it, and the driver is told why', () async {
    final session = await signedInAt('toCustomer');
    repository.advanceResults.add(noSignal);
    await session.advance(DeliveryStage.arrived);
    await session.submitHandoverCode('1234');

    // Meanwhile an administrator reassigned the delivery.
    repository.advanceResults.add(
      const Failure(
        ApiFailure(code: ApiErrorCode.invalidStageTransition, message: 'This delivery has moved on.'),
      ),
    );
    await session.sendPendingActions();

    expect(session.pendingActions, isEmpty);
    expect(repository.submittedCodes, isEmpty, reason: 'The code depended on the arrival.');
    expect(session.banner, contains('This delivery has moved on.'));
  });

  test('a kept action whose answer was lost is sent again with its key, so it happens once', () async {
    final session = await signedInAt('atRestaurant');
    repository.advanceResults.add(noSignal);
    await session.advance(DeliveryStage.pickedUp);

    // First send reaches the server but the answer is lost; the second is
    // the server's replay of that answer.
    repository.advanceResults
      ..add(noSignal)
      ..add(Success(deliveryFixture(stage: 'pickedUp')));
    repository.activityResult = Success(activityFixture(stage: 'pickedUp', delivery: deliveryFixture(stage: 'pickedUp')));
    await session.sendPendingActions();
    await session.sendPendingActions();

    expect(repository.idempotencyKeys.toSet(), hasLength(1));
    expect(session.pendingActions, isEmpty);
    expect(session.stage, DeliveryStage.pickedUp);
  });

  test('the queue survives the app closing, for the same driver only', () async {
    final first = await signedInAt('atRestaurant');
    repository.advanceResults.add(noSignal);
    await first.advance(DeliveryStage.pickedUp);

    // The app is reopened with signal.
    repository.advanceResult = Success(deliveryFixture(stage: 'pickedUp'));
    repository.calls.clear();
    final reopened = build();
    await reopened.restore();

    expect(repository.calls, contains('advance:pickedUp'));
    expect(reopened.pendingActions, isEmpty);

    // Someone else's queue on a shared phone is never read.
    final other = InMemoryPendingActionStore();
    await other.write('another-driver', [
      PendingAction(
        key: 'k',
        kind: PendingActionKind.advance,
        deliveryId: 'delivery-1',
        toStage: DeliveryStage.pickedUp,
        queuedAt: DateTime.now(),
      ),
    ]);
    expect(await other.read('11111111-1111-1111-1111-111111111111'), isEmpty);
  });

  test("an action kept for hours is no longer the driver's intention and is dropped", () async {
    await store.write('11111111-1111-1111-1111-111111111111', [
      PendingAction(
        key: 'old',
        kind: PendingActionKind.advance,
        deliveryId: 'delivery-1',
        toStage: DeliveryStage.pickedUp,
        queuedAt: DateTime.now().subtract(const Duration(hours: 5)),
      ),
    ]);

    final session = await signedInAt('atRestaurant');

    expect(session.pendingActions, isEmpty);
    expect(repository.calls.where((c) => c.startsWith('advance:')), isEmpty);
  });

  test('signing out keeps nothing in memory that another account could send', () async {
    final session = await signedInAt('atRestaurant');
    repository.advanceResults.add(noSignal);
    await session.advance(DeliveryStage.pickedUp);

    await session.signOut();

    expect(session.pendingActions, isEmpty);
  });

  test('a kept action reads back exactly as it was saved', () {
    final action = PendingAction(
      key: 'k-1',
      kind: PendingActionKind.handover,
      deliveryId: 'delivery-1',
      code: '0042',
      label: 'Enter the customer code',
      queuedAt: DateTime.utc(2026, 12, 2, 10),
    );

    final back = decodePendingActions(encodePendingActions('d', [action]), 'd').single;

    expect(back.key, 'k-1');
    expect(back.kind, PendingActionKind.handover);
    expect(back.code, '0042');
    expect(back.label, 'Enter the customer code');
    expect(back.queuedAt, DateTime.utc(2026, 12, 2, 10));
    // Something this build cannot read is dropped, not sent half-understood.
    expect(decodePendingActions(jsonEncode({'driver': 'd', 'actions': [{'kind': 'teleport'}]}), 'd'), isEmpty);
    expect(decodePendingActions('not json', 'd'), isEmpty);
  });

  testWidgets('the delivery screen lists what is waiting and offers to try now', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture(activeDelivery: true))
      ..activityResult = Success(activityFixture(stage: 'toCustomer', delivery: deliveryFixture(stage: 'toCustomer')))
      ..advanceResults.add(noSignal);
    final session = buildSession(repository);
    await session.restore();
    await session.advance(DeliveryStage.arrived);

    await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('delivery-pending')), findsOneWidget);
    expect(find.text("1. I've arrived at the customer"), findsOneWidget);
    expect(find.text('Waiting for signal'), findsOneWidget);
    // The arrival is waiting, so the next thing at the door is the code.
    expect(find.byKey(const Key('delivery-handover')), findsOneWidget);
    expect(find.byKey(const Key('delivery-advance')), findsNothing);

    repository.advanceResult = Success(deliveryFixture(stage: 'arrived'));
    await tester.ensureVisible(find.byKey(const Key('delivery-pending-retry')));
    await tester.tap(find.byKey(const Key('delivery-pending-retry')));
    await tester.pumpAndSettle();

    expect(session.pendingActions, isEmpty);
  });
}
