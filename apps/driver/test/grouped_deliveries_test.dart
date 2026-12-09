import 'package:driver/core/result.dart';
import 'package:driver/domain/models/delivery_models.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Grouped deliveries (tracker G-124): a second order offered during a
/// delivery, and the other orders on the trip listed.
void main() {
  DispatchOffer groupedOffer() => DispatchOffer.fromJson(<String, dynamic>{
    'id': 'offer-2',
    'status': 'offered',
    'seconds_remaining': 45,
    'payout_centimes': 230000,
    'pickup': <String, dynamic>{'restaurant': 'Burger Lab', 'branch': 'Gombe'},
    'dropoff': <String, dynamic>{'area': 'Kintambo'},
    'order': <String, dynamic>{'reference': 'TL-2', 'item_count': 1},
    'grouped_with': <String, dynamic>{'delivery_id': 'd-1', 'order_reference': 'TL-1', 'extra_minutes': 4},
  });

  group('reading what the server sends', () {
    test('a second order names the order it joins and the extra wait', () {
      final offer = groupedOffer();

      expect(offer.isGrouped, isTrue);
      expect(offer.groupedWithReference, 'TL-1');
      expect(offer.groupExtraMinutes, 4);
      expect(offerFixture().isGrouped, isFalse);
    });

    test('the other orders on the trip are listed with the one to act on', () {
      final activity = DriverActivity.fromJson(<String, dynamic>{
        'stage': 'assigned',
        'stage_label': 'Assigned',
        'delivery': null,
        'also_carrying': [
          {'id': 'd-2', 'stage': 'assigned', 'stage_label': 'Assigned', 'order_reference': 'TL-2', 'restaurant': 'Burger Lab', 'dropoff_area': 'Kintambo'},
        ],
        'grouped_offers_possible': false,
      });

      expect(activity.alsoCarrying.single.id, 'd-2');
      expect(activity.alsoCarrying.single.orderReference, 'TL-2');
      expect(activity.groupedOffersPossible, isFalse);

      final alone = DriverActivity.fromJson(<String, dynamic>{'stage': 'idle', 'stage_label': 'Idle'});
      expect(alone.alsoCarrying, isEmpty);
      expect(alone.groupedOffersPossible, isFalse);
    });
  });

  group('during a delivery', () {
    test('offers are asked for only when the server says a second order may come', () async {
      final delivery = deliveryFixture(stage: 'assigned');
      final repository = FakeDriverRepository()
        ..profileResult = Success(profileFixture())
        ..activityResult = Success(activityFixture(stage: 'assigned', delivery: delivery))
        ..offersResult = Success(<DispatchOffer>[groupedOffer()]);
      final session = buildSession(repository);
      await session.restore();

      repository.calls.clear();
      await session.handleRealtimeEvents({'delivery.updated'});

      expect(repository.calls, contains('activity'));
      expect(repository.calls, isNot(contains('offers')));
      expect(session.pendingOffer, isNull);

      repository.activityResult = Success(DriverActivity(
        stage: delivery.stage,
        stageLabel: delivery.stageLabel,
        delivery: delivery,
        groupedOffersPossible: true,
      ));
      await session.handleRealtimeEvents({'offer.created'});

      expect(repository.calls, contains('offers'));
      expect(session.pendingOffer?.isGrouped, isTrue);
      expect(session.delivery?.id, delivery.id);
    });
  });
}
