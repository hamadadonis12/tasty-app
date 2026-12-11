import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/features/catalogue/catalogue_assembler.dart';
import 'package:customer/features/checkout/checkout_controller.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Orders are made of identifiers, not of words.
///
/// A display name is presentation: it gets corrected, re-cased and translated.
/// An order resolved by name starts serving different food the day a kitchen
/// tidies its menu, and nobody finds out until the bag is opened. These tests
/// hold the line that every database-facing value - product, option, branch -
/// travels as an id.
void main() {
  late FakeBackend backend;
  late CustomerSession session;
  late CheckoutController checkout;

  setUp(() async {
    backend = FakeBackend();
    session = await signedInSession(backend);
    CartController.instance.clear();
    checkout = CheckoutController(session: session);
  });

  tearDown(() {
    teardownFakeBackend();
    CartController.instance.clear();
  });

  /// Add an item the way the menu screen does: through the assembler, so the
  /// ids the backend sent are the ids the cart carries.
  void addFromMenu(MenuItemDto item, {List<String> modifierIds = const [], int quantity = 1}) {
    final assembled = CatalogueAssembler.menuItem(item, 'Burgers', 'burger-lab');

    CartController.instance.setRestaurant(
      id: 'r-burger',
      name: 'Burger Lab',
      branchId: 'branch-burger',
      assetKey: 'burger-lab',
    );

    CartController.instance.add(
      CartItem(
        id: assembled.id,
        menuItemId: assembled.id,
        modifierIds: modifierIds,
        assetKey: assembled.assetKey,
        name: assembled.name,
        price: assembled.price,
        image: assembled.image,
        quantity: quantity,
      ),
    );
  }

  group('what the assembler carries through', () {
    test('a menu item keeps the backend id and its key, and no bundled photo', () {
      final item = CatalogueAssembler.menuItem(FakeBackend.burger, 'Burgers', 'burger-lab');

      // The id is the backend's, not the local catalogue's.
      expect(item.id, 'item-burger');
      expect(item.assetKey, 'bl-cheese-burger-ek');
      // No photo of its own, so none: the key no longer finds a bundled
      // photo of somebody else's food (RM-39).
      expect(item.image, isEmpty);
      expect(item.priceCentimes, 850000);
    });

    test("the restaurant's own photo is shown when it uploaded one (CA-22)", () {
      const uploaded = MenuItemDto(
        id: 'item-new',
        name: 'Fresh dish',
        priceCentimes: 500000,
        available: true,
        modifierGroups: [],
        assetKey: 'bl-cheese-burger-ek',
        imageUrl: 'https://cdn.tastylife.test/menu-items/x.jpg',
      );

      final item = CatalogueAssembler.menuItem(uploaded, 'Burgers', 'burger-lab');

      expect(item.image, 'https://cdn.tastylife.test/menu-items/x.jpg');
    });

    test('modifier options keep their backend ids', () {
      final item = CatalogueAssembler.menuItem(FakeBackend.burger, 'Burgers', 'burger-lab');

      final cooked = item.modifiers.first;
      expect(cooked.id, 'group-cooked');
      expect(cooked.required, isTrue);
      expect(cooked.minSelect, 1);
      expect(cooked.options.map((o) => o.id), ['mod-medium', 'mod-well']);
    });

    test('a restaurant keeps its branch id and resolves its logo by key', () {
      final restaurant = CatalogueAssembler.restaurant(
        backend.restaurantsFor(-4.3167, 15.3).first,
      );

      expect(restaurant.id, 'r-burger');
      expect(restaurant.branchId, 'branch-burger');
      expect(restaurant.assetKey, 'burger-lab');
      expect(restaurant.logoAsset, isNotNull);
    });

    test("the one restaurant the two sides spell differently still finds its "
        'artwork', () {
      final shawarma = backend
          .restaurantsFor(-4.3167, 15.3)
          .firstWhere((r) => r.slug == 'shawarmama');
      expect(shawarma.slug, 'shawarmama');

      final restaurant = CatalogueAssembler.restaurant(shawarma);

      // The backend calls it shawarmama and the app's assets are under
      // shawarmaman. Bridged by table, so the logo is still found.
      expect(restaurant.assetKey, 'shawarmaman');
      expect(restaurant.logoAsset, isNotNull);
    });

    test('an item with no asset key renders without a picture, not with '
        "someone else's", () {
      const unknown = MenuItemDto(
        id: 'item-new',
        name: 'A dish the app has never seen',
        priceCentimes: 500000,
        available: true,
        modifierGroups: [],
      );

      final item = CatalogueAssembler.menuItem(unknown, 'Specials', 'burger-lab');

      expect(item.image, isEmpty);
      expect(item.id, 'item-new');
    });

    test('availability comes from the backend, with its reason', () {
      const soldOut = MenuItemDto(
        id: 'item-burger',
        assetKey: 'bl-cheese-burger-ek',
        name: 'Cheese Burger EK',
        priceCentimes: 850000,
        available: false,
        availability: 'out_of_stock_until_open',
        modifierGroups: [],
      );

      final item = CatalogueAssembler.menuItem(soldOut, 'Burgers', 'burger-lab');

      expect(item.available, isFalse);
      expect(item.availabilityNote, contains('Sold out'));
    });
  });

  group('renaming cannot change an order', () {
    test('a product renamed after it was added still resolves to itself',
        () async {
      addFromMenu(FakeBackend.burger);

      // The kitchen tidies the menu between browsing and confirming.
      backend.menuItems = [
        const MenuItemDto(
          id: 'item-burger',
          assetKey: 'bl-cheese-burger-ek',
          name: 'Le Cheese Burger EK',
          priceCentimes: 850000,
          available: true,
          modifierGroups: [],
        ),
        FakeBackend.fries,
      ];

      await checkout.prepare();
      expect(checkout.stage, CheckoutStage.ready);
      expect(await checkout.place(), isTrue);

      // The same product, by id. A name match would have found nothing, or
      // worse, something else.
      expect(backend.lastOrderLines.single.itemId, 'item-burger');
    });

    test('two items sharing a display name cannot swap places', () async {
      backend.menuItems = [
        FakeBackend.burger,
        const MenuItemDto(
          id: 'item-impostor',
          name: 'Cheese Burger EK',
          priceCentimes: 9900000,
          available: true,
          modifierGroups: [],
        ),
      ];

      addFromMenu(FakeBackend.burger);

      await checkout.prepare();
      expect(await checkout.place(), isTrue);

      // Resolving by name would have been a coin toss between a burger and
      // something ten times the price.
      expect(backend.lastOrderLines.single.itemId, 'item-burger');
      expect(checkout.order!.totalCentimes, lessThan(9900000));
    });

    test('renamed options still submit the ids the customer chose', () async {
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-medium', 'mod-cheese']);

      backend.menuItems = [
        const MenuItemDto(
          id: 'item-burger',
          assetKey: 'bl-cheese-burger-ek',
          name: 'Cheese Burger EK',
          priceCentimes: 850000,
          available: true,
          modifierGroups: [
            ModifierGroupDto(
              id: 'group-cooked',
              name: 'Cuisson',
              required: true,
              minSelect: 1,
              maxSelect: 1,
              modifiers: [
                ModifierDto(id: 'mod-medium', name: 'À point', priceDeltaCentimes: 0),
                ModifierDto(id: 'mod-well', name: 'Bien cuit', priceDeltaCentimes: 0),
              ],
            ),
            ModifierGroupDto(
              id: 'group-extras',
              name: 'Suppléments',
              required: false,
              minSelect: 0,
              maxSelect: 3,
              modifiers: [
                ModifierDto(
                  id: 'mod-cheese',
                  name: 'Supplément fromage',
                  priceDeltaCentimes: 100000,
                ),
              ],
            ),
          ],
        ),
      ];

      await checkout.prepare();
      expect(await checkout.place(), isTrue);

      // The whole menu was translated. The order is unchanged.
      expect(backend.lastOrderLines.single.modifierIds, ['mod-medium', 'mod-cheese']);
    });
  });

  group('ids that no longer exist', () {
    test('a delisted product stops the order rather than dropping the line',
        () async {
      addFromMenu(FakeBackend.burger);

      // Taken off the menu while the cart sat open.
      backend.menuItems = [FakeBackend.fries];

      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.failed);
      expect(checkout.unresolvedItem, 'Cheese Burger EK');
      expect(await checkout.place(), isFalse);
      expect(backend.orders, isEmpty);
    });

    test('a removed option stops the order rather than serving a different '
        'dish', () async {
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-medium', 'mod-bacon']);

      // Bacon comes off the menu.
      backend.menuItems = [
        const MenuItemDto(
          id: 'item-burger',
          assetKey: 'bl-cheese-burger-ek',
          name: 'Cheese Burger EK',
          priceCentimes: 850000,
          available: true,
          modifierGroups: [
            ModifierGroupDto(
              id: 'group-cooked',
              name: 'How would you like it cooked?',
              required: true,
              minSelect: 1,
              maxSelect: 1,
              modifiers: [
                ModifierDto(id: 'mod-medium', name: 'Medium', priceDeltaCentimes: 0),
              ],
            ),
          ],
        ),
      ];

      await checkout.prepare();

      // Sending it anyway would be refused; dropping it would serve a burger
      // the customer did not order.
      expect(checkout.stage, CheckoutStage.failed);
      expect(backend.orders, isEmpty);
    });

    test('a line with no backend identity at all is refused', () async {
      CartController.instance.setRestaurant(
        id: 'r-burger',
        name: 'Burger Lab',
        branchId: 'branch-burger',
      );

      // The shape a gallery-built line takes: a name and a price, no id.
      CartController.instance.add(
        const CartItem(id: 'local-only', name: 'Cheese Burger EK', price: 12.5, image: ''),
      );

      await checkout.prepare();

      expect(checkout.stage, CheckoutStage.failed);
      expect(CartController.instance.isOrderable, isFalse);
      expect(backend.orders, isEmpty);
    });
  });

  group('cart lines merge on identity', () {
    test('the same item and options merge into one line', () {
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-medium']);
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-medium']);

      expect(CartController.instance.items, hasLength(1));
      expect(CartController.instance.items.single.quantity, 2);
    });

    test('the same item with different options stays two lines', () {
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-medium']);
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-well']);

      // Two different dishes, however similarly they read.
      expect(CartController.instance.items, hasLength(2));
    });

    test('options chosen in a different order are the same line', () {
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-medium', 'mod-cheese']);
      addFromMenu(FakeBackend.burger, modifierIds: ['mod-cheese', 'mod-medium']);

      expect(CartController.instance.items, hasLength(1));
      expect(CartController.instance.items.single.quantity, 2);
    });
  });
}
