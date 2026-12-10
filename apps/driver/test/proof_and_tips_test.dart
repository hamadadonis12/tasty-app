import 'dart:typed_data';

import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/features/delivery/delivery_screen.dart';
import 'package:driver/features/handover/handover_sheet.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:image_picker/image_picker.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Proof of delivery (feature #41) and the customer's tip (tracker #54), as
/// the server decides them: whether a photo is needed, whether the order may
/// be left at the door, and the tip that is the driver's.
void main() {
  Future<(FakeDriverRepository, DriverSession)> atTheDoor({Map<String, dynamic>? proof, int tip = 0, int cash = 0}) async {
    final delivery = deliveryFixture(stage: 'arrived', proof: proof, tipCentimes: tip, cashToCollectCentimes: cash);
    final repository = FakeDriverRepository()
      ..profileResult = Success(profileFixture())
      ..activityResult = Success(activityFixture(stage: 'arrived', delivery: delivery));
    final session = buildSession(repository);
    await session.restore();
    return (repository, session);
  }

  Future<XFile?> photo() async => XFile.fromData(Uint8List.fromList([255, 216, 255]), name: 'door.jpg');

  group('reading what the server sends', () {
    test('no proof block means nothing is asked', () {
      final delivery = deliveryFixture(stage: 'arrived');

      expect(delivery.proof.photoRequired, isFalse);
      expect(delivery.proof.canLeaveAtDoor, isFalse);
      expect(delivery.tipCentimes, 0);
    });

    test('the photo rule, the door and the tip are read', () {
      final delivery = deliveryFixture(
        stage: 'arrived',
        proof: {'photo_required': true, 'photo_taken': false, 'leave_at_door': true, 'can_leave_at_door': true},
        tipCentimes: 100000,
      );

      expect(delivery.proof.photoRequired, isTrue);
      expect(delivery.proof.photoTaken, isFalse);
      expect(delivery.proof.canLeaveAtDoor, isTrue);
      expect(delivery.tipCentimes, 100000);
    });

    test('the tip and the cash are in the order\'s own currency', () {
      final delivery = ActiveDelivery.fromJson({
        'id': 'd-usd',
        'stage': 'arrived',
        'order': {'currency': 'USD', 'tip_centimes': 200, 'cash_to_collect_centimes': 1700},
      });

      expect(delivery.currency, 'USD');
      expect(delivery.tipCentimes, 200);
      expect(deliveryFixture(stage: 'arrived').currency, 'CDF');
    });

    test('earnings carry tips per delivery and per currency', () {
      final summary = EarningsSummary.fromJson({
        'period': 'today',
        'currency': 'CDF',
        'total_centimes': 350000,
        'delivery_count': 1,
        'totals': [
          {'currency': 'CDF', 'earned_centimes': 250000, 'tips_centimes': 100000, 'adjustments_centimes': 0, 'total_centimes': 350000, 'delivery_count': 1},
        ],
        'entries': [
          {'id': 'e1', 'amount_centimes': 250000, 'currency': 'CDF', 'tip_centimes': 100000, 'tip_currency': 'CDF', 'tip_in_cash': true},
        ],
      });

      expect(summary.headline.tipsCentimes, 100000);
      expect(summary.headline.fromDeliveries, 250000);
      expect(summary.entries.single.tipCentimes, 100000);
      expect(summary.entries.single.tipInCash, isTrue);
    });
  });

  group('the photo and the door', () {
    test('a photo goes to the server and its answer is kept', () async {
      final (repository, session) = await atTheDoor();
      repository.proofPhotoResult = Success(deliveryFixture(stage: 'arrived', proof: {'photo_taken': true}));

      expect(await session.uploadProofPhoto([1, 2, 3], 'door.jpg'), isTrue);
      expect(repository.proofPhotoNames, ['door.jpg']);
      expect(session.delivery?.proof.photoTaken, isTrue);
    });

    test('leaving it at the door is the server\'s decision', () async {
      final (repository, session) = await atTheDoor(proof: {'leave_at_door': true, 'can_leave_at_door': true, 'photo_taken': true});
      repository.leaveAtDoorResult = const Failure(
        ApiFailure(code: ApiErrorCode.proofPhotoRequired, message: 'Take a photo of the order at the door first.'),
      );

      expect(await session.leaveAtDoor(), isFalse);
      expect(session.lastFailure?.code, ApiErrorCode.proofPhotoRequired);
      expect(repository.leaveAtDoorKeys, hasLength(1));
    });

    testWidgets('where a photo is required, the code cannot be sent until one is taken', (tester) async {
      final (repository, session) = await atTheDoor(proof: {'photo_required': true, 'photo_taken': false});
      repository.proofPhotoResult = Success(deliveryFixture(stage: 'arrived', proof: {'photo_required': true, 'photo_taken': true}));

      await mount(tester, Material(child: HandoverSheet(session: session, picker: photo)), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('handover-photo-needed')), findsOneWidget);
      final submit = find.byKey(const Key('handover-submit'));
      await tester.ensureVisible(submit);
      await tester.enterText(find.byKey(const Key('handover-code-field')), '1234');
      await tester.tap(submit);
      await tester.pumpAndSettle();
      expect(repository.calls, isNot(contains('handover')));

      await tester.ensureVisible(find.byKey(const Key('handover-proof-photo')));
      await tester.tap(find.byKey(const Key('handover-proof-photo')));
      await tester.pumpAndSettle();

      expect(repository.calls, contains('proof-photo:delivery-1'));
      expect(find.byKey(const Key('handover-photo-needed')), findsNothing);
    });

    testWidgets('leaving it at the door is offered only when the server allows it', (tester) async {
      final (_, hidden) = await atTheDoor();
      await mount(tester, Material(child: HandoverSheet(session: hidden, picker: photo)), session: hidden);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('handover-leave-at-door')), findsNothing);

      final (repository, shown) = await atTheDoor(proof: {'leave_at_door': true, 'can_leave_at_door': true});
      repository.proofPhotoResult = Success(
        deliveryFixture(stage: 'arrived', proof: {'leave_at_door': true, 'can_leave_at_door': true, 'photo_taken': true}),
      );
      repository.leaveAtDoorResult = Success(deliveryFixture(stage: 'delivered'));
      // Opened as the delivery screen opens it, so it can close itself.
      await mount(
        tester,
        Scaffold(
          body: Builder(
            builder: (context) => TextButton(
              key: const Key('open-handover'),
              onPressed: () => showModalBottomSheet<void>(
                context: context,
                isScrollControlled: true,
                builder: (_) => HandoverSheet(session: shown, picker: photo),
              ),
              child: const Text('Open'),
            ),
          ),
        ),
        session: shown,
      );
      await tester.tap(find.byKey(const Key('open-handover')));
      await tester.pumpAndSettle();

      await tester.ensureVisible(find.byKey(const Key('handover-leave-at-door')));
      // A swipe, not a tap: it completes the delivery with no code.
      await tester.drag(find.byKey(const Key('handover-leave-at-door')), const Offset(500, 0));
      await tester.pumpAndSettle();

      // The photo first, then the door: no code was asked for.
      expect(repository.calls, containsAllInOrder(['proof-photo:delivery-1', 'left-at-door:delivery-1']));
      expect(repository.calls, isNot(contains('handover')));
      expect(find.byKey(const Key('left-at-door-done')), findsOneWidget);
    });
  });

  group('the tip (#54)', () {
    testWidgets('the driver sees the tip, and that the cash includes it', (tester) async {
      final (_, session) = await atTheDoor(tip: 100000, cash: 1100000);

      await mount(tester, DeliveryScreen(delivery: session.delivery!), session: session);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('tip-from-customer')), findsOneWidget);
      expect(find.byKey(const Key('cash-to-collect')), findsOneWidget);
    });
  });
}
