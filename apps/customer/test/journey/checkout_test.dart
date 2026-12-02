import 'package:customer/api/api_error.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/checkout/idempotency_key.dart';
import 'package:customer/features/checkout/menu_bridge.dart';
import 'package:customer/domain/repositories/customer_repositories.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Placing an order against the backend.
///
/// The three things worth proving: what the customer is charged comes from the
/// server, a retry costs a request rather than a second dinner, and the cart
/// is only cleared once there is an order to show for it.
void main() {
  late FakeBackend backend;
  late CustomerSession session;
  late CheckoutController checkout;

  /// Add an item the way the menu screen does - carrying the backend ids,
  /// because that is what an order is placed against.
  void addBurger({int quantity = 1}) {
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
        quantity: quantity,
      ),
    );
  }

  setUp(() async {
    backend = FakeBackend();
    session = await signedInSession(backend);

    CartController.instance.clear();
    addBurger();

    checkout = CheckoutController(session: session);
  });

  tearDown(() {
    teardownFakeBackend();
    CartController.instance.clear();
  });

  group('preparing', () {
    test('prices the cart from the server, not from the app', () async {
      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.ready);
      // The fake prices one burger at 850 000 centimes plus a 150 000 fee -
      // nothing like the $12.50 the cart carries for display.
      expect(checkout.quote!.subtotalCentimes, 850000);
      expect(checkout.quote!.totalCentimes, 1000000);
      expect(checkout.canPlace, isTrue);
    });

    test('carries the fee basis so nothing can call it a fare', () async {
      await checkout.prepare();

      expect(checkout.quote!.deliveryFeeIsPlaceholder, isTrue);
    });

    test('changes stop the order until the customer has looked', () async {
      backend.cartAnswer = (lines) => const CartValidation(
            branchId: 'branch-burger',
            lines: [],
            subtotalCentimes: 950000,
            deliveryFeeCentimes: 150000,
            totalCentimes: 1100000,
            deliveryFeeBasis: 'h3_grid_rings_demo_placeholder',
            orderable: false,
            changes: [
              CartChange(
                type: 'price_changed',
                item: 'Order total',
                detail: 'Prices have changed since you added these items.',
              ),
            ],
          );

      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.needsReview);
      expect(checkout.canPlace, isFalse);
      expect(checkout.changes.single.type, 'price_changed');

      // And placing anyway does nothing.
      expect(await checkout.place(), isFalse);
      expect(backend.orders, isEmpty);
    });

    test('a restaurant that cannot reach the address is refused by name',
        () async {
      // The customer moved to an address outside every zone.
      await session.useTemporaryPoint(lat: -4.40, lng: 15.4, label: 'Far away');

      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.failed);
      expect(checkout.failure!.code, ApiErrorCode.outsideDeliveryArea);
      expect(checkout.failure!.message, contains('Burger Lab'));
    });

    test('an item the branch no longer has stops the order rather than '
        'dropping it', () async {
      CartController.instance.add(
        const CartItem(
          id: 'item-gone',
          menuItemId: 'item-gone',
          name: 'Something delisted',
          price: 5,
          image: '',
        ),
      );

      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.failed);
      // Named, because a basket that quietly lost a line is a basket somebody
      // gets charged for without noticing.
      expect(checkout.unresolvedItem, 'Something delisted');
      expect(checkout.failure!.message, contains('Something delisted'));
    });
  });

  group('placing', () {
    test('places one order and clears the cart once', () async {
      await checkout.prepare();
      final shown = checkout.quote!.totalCentimes;

      expect(await checkout.place(), isTrue);

      // The order carries the bill the customer was shown (audit G-155).
      expect(backend.lastClientTotalCentimes, shown);

      expect(checkout.stage, CheckoutStage.placed);
      expect(checkout.order!.reference, isNotEmpty);
      expect(backend.orders, hasLength(1));
      expect(CartController.instance.items, isEmpty);
      // And the session knows about it without another round trip.
      expect(session.activeOrder!.id, checkout.order!.id);
    });

    test('a double tap places exactly one order', () async {
      await checkout.prepare();

      final results = await Future.wait([checkout.place(), checkout.place()]);

      // The second call is the same intention, not a second dinner.
      expect(results.where((r) => r).length, 1);
      expect(backend.orders, hasLength(1));
      expect(backend.placeOrderCalls, 1);
    });

    test('a retry after a lost response returns the original order', () async {
      await checkout.prepare();

      final key = checkout.idempotencyKey;
      expect(key, isNotNull);

      // The backend wrote the order and the app never heard back.
      backend.loseNextResponse = true;
      expect(await checkout.place(), isFalse);
      expect(checkout.failure!.code, ApiErrorCode.network);
      expect(backend.orders, hasLength(1));
      // The cart is untouched, because as far as the app knows nothing
      // happened.
      expect(CartController.instance.items, isNotEmpty);

      // Retrying sends the same key, and the backend hands back the order it
      // already has.
      expect(await checkout.place(), isTrue);
      expect(checkout.idempotencyKey, isNull, reason: 'the key is spent once used');
      expect(backend.orders, hasLength(1), reason: 'the retry created a second order');
      expect(CartController.instance.items, isEmpty);
    });

    test('querying the active order recovers a lost response without '
        'submitting again', () async {
      await checkout.prepare();

      backend.loseNextResponse = true;
      await checkout.place();

      final recovered = await checkout.recoverAfterLostResponse();

      expect(recovered, isNotNull);
      expect(backend.orders, hasLength(1));
      expect(checkout.stage, CheckoutStage.placed);
      expect(CartController.instance.items, isEmpty);
    });

    test('changing the order mints a new key', () async {
      await checkout.prepare();
      final first = checkout.idempotencyKey;

      addBurger();
      await checkout.prepare();

      // Two burgers is a different order from one, and must not be absorbed
      // into the first as a retry.
      expect(checkout.idempotencyKey, isNot(first));
    });

    test('spending different points mints a new key', () async {
      await checkout.prepare();
      final first = checkout.idempotencyKey;

      checkout.useLoyaltyPoints(200);
      await checkout.prepare();

      expect(checkout.idempotencyKey, isNot(first));
    });

    test('re-preparing the same cart keeps the key', () async {
      await checkout.prepare();
      final first = checkout.idempotencyKey;

      await checkout.prepare();

      // Nothing about the intended order changed; a new key here would turn a
      // retry into a second order.
      expect(checkout.idempotencyKey, first);
    });

    test('abandoning the attempt drops the key', () async {
      await checkout.prepare();
      expect(checkout.idempotencyKey, isNotNull);

      checkout.abandon();

      // Coming back later is a new intention. Reusing the key would hand the
      // customer an order they had decided against.
      expect(checkout.idempotencyKey, isNull);
      expect(checkout.stage, CheckoutStage.idle);
    });

    test('an order cannot be placed to a location that is not a saved address',
        () async {
      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Current location');

      await checkout.prepare();
      expect(checkout.stage, CheckoutStage.ready);

      expect(await checkout.place(), isFalse);
      // A driver is given an address, not a pin the app is holding in memory.
      expect(checkout.failure!.message, contains('Save this address'));
      expect(backend.orders, isEmpty);
    });

    test('a server refusal about the cart is a review, not a failure', () async {
      await checkout.prepare();

      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.itemUnavailable,
        message: 'Someone else took the last one.',
        details: {
          'changes': [
            {'type': 'unavailable', 'item': 'Cheese Burger EK', 'detail': 'Sold out.'},
          ],
        },
      );

      expect(await checkout.place(), isFalse);

      expect(checkout.stage, CheckoutStage.needsReview);
      expect(checkout.failure!.changes.single['item'], 'Cheese Burger EK');
      // Nothing was cleared: the customer still has the cart they need to fix.
      expect(CartController.instance.items, isNotEmpty);
    });
  });

  group('the key stands for one intention', () {
    test('changing the delivery address mints a new key', () async {
      await checkout.prepare();
      final first = checkout.idempotencyKey;

      final second = await session.addAddress(
        const AddressDraft(
          address: '8 Boulevard du 30 Juin',
          lat: -4.317,
          lng: 15.301,
          label: 'Work',
        ),
      );
      await session.selectAddress(second.valueOrNull!.id);

      await checkout.prepare();

      // The same food to a different street is not the order the first key
      // stood for.
      expect(checkout.idempotencyKey, isNot(first));
    });

    test('changing the delivery note mints a new key', () async {
      await checkout.prepare();
      final first = checkout.idempotencyKey;

      checkout.setDeliveryInstructions('Blue gate, ask for the concierge');
      await checkout.prepare();

      expect(checkout.idempotencyKey, isNot(first));
    });

    test('retyping the same note with stray whitespace keeps the key',
        () async {
      checkout.setDeliveryInstructions('Blue gate');
      await checkout.prepare();
      final first = checkout.idempotencyKey;

      checkout.setDeliveryInstructions('  Blue   gate  ');
      await checkout.prepare();

      // Otherwise a trailing space turns a retry into a second order.
      expect(checkout.idempotencyKey, first);
    });

    test("the address's saved note is what the driver is sent", () async {
      await session.addAddress(
        const AddressDraft(
          address: '8 Boulevard du 30 Juin',
          lat: -4.317,
          lng: 15.301,
          label: 'Work',
          instructions: 'Second floor, blue door',
        ),
      );

      await checkout.prepare();
      expect(await checkout.place(), isTrue);

      expect(backend.lastDeliveryInstructions, 'Second floor, blue door');
    });

    test('a note typed at checkout replaces the saved one', () async {
      await session.addAddress(
        const AddressDraft(
          address: '8 Boulevard du 30 Juin',
          lat: -4.317,
          lng: 15.301,
          label: 'Work',
          instructions: 'Second floor, blue door',
        ),
      );

      checkout.setDeliveryInstructions('Leave with the guard tonight');
      await checkout.prepare();
      expect(await checkout.place(), isTrue);

      expect(backend.lastDeliveryInstructions, 'Leave with the guard tonight');
    });

    test('a lost response retried after no change reuses the same key',
        () async {
      await checkout.prepare();
      final key = checkout.idempotencyKey;

      backend.loseNextResponse = true;
      await checkout.place();

      expect(await checkout.place(), isTrue);

      expect(backend.lastIdempotencyKey, key);
      expect(backend.orders, hasLength(1));
    });
  });

  group('identifiers', () {
    test('the app and the backend agree on which restaurant is which', () {
      // The one they spell differently.
      expect(MenuBridge.localIdFor('shawarmama'), 'shawarmaman');
      expect(MenuBridge.backendSlugFor('shawarmaman'), 'shawarmama');

      // And the three they agree on.
      for (final slug in ['burger-lab', 'nice-cream', 'chocolate-sarayi']) {
        expect(MenuBridge.localIdFor(slug), slug);
        expect(MenuBridge.backendSlugFor(slug), slug);
      }
    });

    test('idempotency keys are unique and well-formed', () {
      final keys = List.generate(200, (_) => newIdempotencyKey());

      expect(keys.toSet(), hasLength(200));
      expect(
        keys.first,
        matches(RegExp(r'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')),
      );
    });
  });
}
