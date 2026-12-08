import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Pickup orders (audit G-131), the locked price (audit G-119), and fees and
/// tax on the bill (audit G-115).
void main() {
  late FakeBackend backend;
  late CustomerSession session;
  late CheckoutController checkout;

  setUp(() async {
    backend = FakeBackend();
    session = await signedInSession(backend);

    CartController.instance.clear();
    CartController.instance.setRestaurant(
      id: 'r-burger',
      name: 'Burger Lab',
      branchId: 'branch-burger',
      assetKey: 'burger-lab',
    );
    CartController.instance.add(
      CartItem(
        id: FakeBackend.burger.id,
        menuItemId: FakeBackend.burger.id,
        assetKey: FakeBackend.burger.assetKey,
        name: FakeBackend.burger.name,
        price: FakeBackend.burger.priceCentimes / 100,
        image: '',
        quantity: 1,
      ),
    );

    checkout = CheckoutController(session: session);
  });

  tearDown(() {
    teardownFakeBackend();
    CartController.instance.clear();
  });

  test('the order is placed with the price the customer was shown', () async {
    await checkout.prepare();

    final quoteId = checkout.quote!.quoteId;
    expect(quoteId, isNotNull);

    expect(await checkout.place(), isTrue);
    expect(backend.lastQuoteId, quoteId);
    expect(backend.lastFulfilment, 'delivery');
  });

  test('collecting it is priced without a delivery fee and placed as a pickup',
      () async {
    await checkout.prepare();
    expect(checkout.quote!.deliveryFeeCentimes, 150000);

    await checkout.setFulfilment('pickup');

    expect(checkout.isPickup, isTrue);
    expect(backend.lastFulfilment, 'pickup');
    expect(checkout.quote!.deliveryFeeCentimes, 0);
    expect(checkout.quote!.totalCentimes, checkout.quote!.subtotalCentimes);

    expect(await checkout.place(), isTrue);
    expect(backend.lastFulfilment, 'pickup');
  });

  test('switching to pickup and back is a different order, with a new key',
      () async {
    await checkout.prepare();
    final deliveryKey = checkout.idempotencyKey;

    await checkout.setFulfilment('pickup');

    expect(checkout.idempotencyKey, isNot(deliveryKey));
  });

  test('a price that no longer holds asks the customer to look again', () {
    expect(ApiErrorCode.fromWire('QUOTE_EXPIRED'), ApiErrorCode.quoteExpired);
    expect(ApiErrorCode.fromWire('MENU_CHANGED'), ApiErrorCode.menuChanged);
    expect(ApiErrorCode.quoteExpired.needsCartReview, isTrue);
    expect(ApiErrorCode.menuChanged.needsCartReview, isTrue);
  });

  test('fees, tax and the locked price are read from the cart answer', () {
    final quote = CartValidation.fromJson({
      'branch_id': 'b-1',
      'lines': const [],
      'subtotal_centimes': 850000,
      'delivery_fee_centimes': 150000,
      'small_order_fee_centimes': 50000,
      'tax': {'tax_centimes': 136000, 'rate_basis_points': 1600, 'inclusive': false, 'label': 'TVA'},
      'total_centimes': 1186000,
      'changes': const [],
      'orderable': true,
      'delivery_fee_basis': 'h3_grid_rings_demo_placeholder',
      'fulfilment': 'delivery',
      'quote': {'id': 'q-1', 'expires_at': '2026-12-03T09:10:00+00:00', 'locked_minutes': 10},
    });

    expect(quote.smallOrderFeeCentimes, 50000);
    expect(quote.taxCentimes, 136000);
    expect(quote.taxLabel, 'TVA');
    expect(quote.taxInclusive, isFalse);
    expect(quote.quoteId, 'q-1');
    expect(quote.quoteExpiresAt, DateTime.parse('2026-12-03T09:10:00+00:00'));
  });

  test('the busy-time delivery fee is read from the cart and the order (G-124)', () {
    final quote = CartValidation.fromJson({
      'branch_id': 'b-1',
      'lines': const [],
      'subtotal_centimes': 850000,
      'delivery_fee_centimes': 150000,
      'busy_fee_centimes': 37500,
      'total_centimes': 1037500,
      'changes': const [],
      'orderable': true,
      'delivery_fee_basis': 'h3_grid_rings_demo_placeholder',
    });
    expect(quote.busyFeeCentimes, 37500);

    final quiet = CartValidation.fromJson({'branch_id': 'b-1', 'orderable': true});
    expect(quiet.busyFeeCentimes, 0);

    final totals = OrderTotals.fromJson({
      'subtotal_centimes': 850000,
      'delivery_fee_centimes': 150000,
      'busy_fee_centimes': 37500,
      'total_centimes': 1037500,
    });
    expect(totals.busyFeeCentimes, 37500);
  });

  test('an order shows tax, items taken off and a failed delivery', () {
    final order = CustomerOrder.fromJson({
      'id': 'o-1',
      'reference': 'TL-1',
      'status': 'picked_up',
      'is_active': true,
      'item_count': 2,
      'total_centimes': 1000000,
      'fulfilment': 'delivery',
      'totals': {
        'subtotal_centimes': 850000,
        'delivery_fee_centimes': 150000,
        'tax': {'tax_centimes': 0, 'inclusive': false, 'label': null},
        'adjusted_centimes': 850000,
        'total_centimes': 1000000,
      },
      'adjustments': [
        {'item': 'Fries', 'quantity': 1, 'amount_centimes': 850000, 'refund_status': 'due'},
      ],
      'delivery_failure': {'reason': 'wrong_address', 'message': 'Your driver could not find your address.', 'status': 'open'},
    });

    expect(order.adjustments.single.item, 'Fries');
    expect(order.adjustments.single.refundDue, isTrue);
    expect(order.totals!.adjustedCentimes, 850000);
    expect(order.deliveryFailureMessage, 'Your driver could not find your address.');
    expect(order.isPickup, isFalse);
  });
}
