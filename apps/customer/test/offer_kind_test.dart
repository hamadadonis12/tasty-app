import 'package:customer/domain/models/browse_models.dart';
import 'package:flutter_test/flutter_test.dart';

/// The merged API words every offer's kind as 'percent_off' or 'amount_off'
/// (plan F4); close-out's API said 'percent' and 'fixed'. Both read the same.
void main() {
  group('offerKind', () {
    test('reads both spellings', () {
      expect(offerKind('percent_off'), 'percent');
      expect(offerKind('percent'), 'percent');
      expect(offerKind('amount_off'), 'fixed');
      expect(offerKind('fixed'), 'fixed');
    });

    test('passes other kinds through, and nothing as empty', () {
      expect(offerKind('free_delivery'), 'free_delivery');
      expect(offerKind('buy_x_get_y'), 'buy_x_get_y');
      expect(offerKind(null), '');
      expect(offerKind(3), '');
    });
  });

  group('StorefrontOffer.fromJson', () {
    Map<String, dynamic> row(String kind) => {
          'id': 'offer-1',
          'code': 'NOEL15',
          'kind': kind,
          'label': '15% off',
          'conditions': ['Type NOEL15 at checkout', '  '],
          'percent_bps': 1500,
          'amount_minor': 500000,
          'currency': 'CDF',
          'min_subtotal_minor': 2000000,
          'max_discount_minor': 1000000,
          'first_order_only': true,
          'ends_at': '2026-12-31T21:59:59Z',
          'saving_bps': 1500,
        };

    test('percent_off is a percent, with every field of the merged contract', () {
      final offer = StorefrontOffer.fromJson(row('percent_off'))!;
      expect(offer.kind, 'percent');
      expect(offer.isPercent, isTrue);
      expect(offer.id, 'offer-1');
      expect(offer.code, 'NOEL15');
      expect(offer.label, '15% off');
      expect(offer.conditions, ['Type NOEL15 at checkout']);
      expect(offer.percentBps, 1500);
      expect(offer.minSubtotalMinor, 2000000);
      expect(offer.maxDiscountMinor, 1000000);
      expect(offer.firstOrderOnly, isTrue);
      expect(offer.endsAt, isNotNull);
      expect(offer.savingBps, 1500);
    });

    test('amount_off and fixed are an amount off', () {
      for (final kind in ['amount_off', 'fixed']) {
        final offer = StorefrontOffer.fromJson(row(kind))!;
        expect(offer.kind, 'fixed', reason: kind);
        expect(offer.isPercent, isFalse, reason: kind);
        expect(offer.amountMinor, 500000);
      }
    });

    test('close-out\'s percent still reads as a percent', () {
      expect(StorefrontOffer.fromJson(row('percent'))!.isPercent, isTrue);
    });

    test('isPercent holds for either spelling when built by hand', () {
      expect(const StorefrontOffer(id: 'a', code: 'A', kind: 'percent_off').isPercent, isTrue);
      expect(const StorefrontOffer(id: 'a', code: 'A', kind: 'percent').isPercent, isTrue);
      expect(const StorefrontOffer(id: 'a', code: 'A', kind: 'amount_off').isPercent, isFalse);
    });

    test('a label without a code is kept; neither is dropped', () {
      expect(StorefrontOffer.fromJson({'kind': 'percent_off', 'label': '20% off'})!.code, '');
      expect(StorefrontOffer.fromJson({'kind': 'percent_off', 'percent_bps': 2000}), isNull);
    });
  });

  group('RestaurantDeal.fromJson', () {
    Map<String, dynamic> deal(String kind, {String? headline, String? label}) => {
          'id': 'deal-1',
          'kind': kind,
          'branch': {'id': 'branch-1'},
          'restaurant': {'id': 'restaurant-1'},
          'headline': ?headline,
          'label': ?label,
          'percent_bps': 2000,
          'amount_minor': 500000,
        };

    test('percent_off and amount_off read as percent and fixed', () {
      final percent = RestaurantDeal.fromJson(deal('percent_off'))!;
      expect(percent.kind, 'percent');
      expect(percent.savingBps, 2000);
      final amount = RestaurantDeal.fromJson(deal('amount_off'))!;
      expect(amount.kind, 'fixed');
      expect(amount.savingBps, 0);
    });

    test('free delivery stays free delivery', () {
      expect(RestaurantDeal.fromJson(deal('free_delivery'))!.isFreeDelivery, isTrue);
    });

    test('the merged label stands in for the headline', () {
      expect(RestaurantDeal.fromJson(deal('percent_off', label: '20% off'))!.headline, '20% off');
      expect(
        RestaurantDeal.fromJson(deal('percent_off', headline: 'Close-out words', label: '20% off'))!.headline,
        'Close-out words',
      );
    });
  });
}
