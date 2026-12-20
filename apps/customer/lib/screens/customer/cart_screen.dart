import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/change_notes.dart';
import '../../widgets/tasty_brand_logos.dart';
import '../../widgets/tasty_food_image.dart';
import '../../widgets/undo_snack.dart';
import 'package:flutter/services.dart';

import '../../features/checkout/bag_check.dart';
import '../../features/session/customer_services.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import 'checkout_payment_screen.dart';
import 'customize_order_screen.dart';
import 'restaurant_detail_screen.dart';
import '../../l10n/tr.dart';

/// Cart bag — listing every line in [CartController], stepper to adjust,
/// swipe / icon to remove. Sticky "Checkout · subtotal" CTA at the bottom.
///
/// Empty-state when the cart is empty.
///
/// Clear asks first and can be undone; tapping a dish opens its options to
/// change them (TL-051).
Future<void> confirmClearBag(BuildContext context) async {
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Empty your bag?')),
      content: Text(tr('Everything in your bag is taken out. You can undo this straight after.')),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Keep'))),
        FilledButton(key: const Key('bag-clear-confirm'), onPressed: () => Navigator.pop(ctx, true), child: Text(tr('Empty bag'))),
      ],
    ),
  );
  if (ok != true || !context.mounted) return;
  emptyBagWithUndo(context);
}

/// Empty the bag now, with Undo for a moment (plan §3 UndoSnack).
void emptyBagWithUndo(BuildContext context) {
  final cart = CartController.instance;
  final before = cart.snapshot();
  HapticFeedback.lightImpact();
  cart.clear();
  UndoSnack.show(
    context,
    key: const Key('bag-cleared'),
    message: tr('Your bag is empty'),
    onUndo: () => cart.restore(before),
  );
}

/// Take one line out of the bag, with "Fries removed · Undo" for 4 seconds
/// (plan B3). Undo puts it back where it was, with its options and count.
void removeBagLine(BuildContext context, int index) {
  final cart = CartController.instance;
  if (index < 0 || index >= cart.items.length) return;
  final line = cart.items[index];
  final owner = cart.snapshot();
  HapticFeedback.selectionClick();
  cart.remove(index);
  UndoSnack.show(
    context,
    key: const Key('bag-line-removed'),
    message: tr('{item} removed', {'item': line.name}),
    onUndo: () => cart.putBack(line, index, owner),
  );
}

/// Open a line's dish with its options chosen, to change them (TL-051).
Future<void> editBagLine(BuildContext context, CartItem line) async {
  final cart = CartController.instance;
  final branchId = cart.branchId;
  final messenger = ScaffoldMessenger.of(context);
  if (line.isCombo || branchId == null || line.menuItemId == null) {
    messenger.showSnackBar(SnackBar(content: Text(tr('This item has no options to change.'))));
    return;
  }

  final restaurant = await CustomerServices.instance.catalogue.loadMenu(branchId);
  final item = restaurant?.menu.where((m) => m.id == line.menuItemId).firstOrNull;
  if (!context.mounted) return;
  if (restaurant == null || item == null) {
    messenger.showSnackBar(SnackBar(content: Text(tr('This dish is not on the menu right now.'))));
    return;
  }
  // The same sheet as on the menu, with the line's choices filled in (plan O6).
  await showOptionsSheet(context, item: item, restaurant: restaurant, editLine: line);
}

/// "Add more items" (plan B1): back to the bag's restaurant. When its menu
/// is already open under the bag, the bag closes onto it, where the customer
/// left it; otherwise the menu opens.
Future<void> openBagRestaurant(BuildContext context) async {
  final cart = CartController.instance;
  final navigator = Navigator.of(context);
  final messenger = ScaffoldMessenger.maybeOf(context);
  HapticFeedback.selectionClick();

  final below = _menuRouteBelow(context, cart);
  if (below != null) {
    navigator.popUntil((route) => route == below);
    return;
  }

  final branchId = cart.branchId;
  final catalogue = CustomerServices.instance.catalogue;
  final restaurant = branchId == null ? null : catalogue.byBranchId(branchId) ?? await catalogue.loadMenu(branchId);
  if (!context.mounted) return;
  if (restaurant == null) {
    messenger?.showSnackBar(SnackBar(
      content: Text(tr('{restaurant} is not delivering to you right now.', {
        'restaurant': cart.restaurantName ?? tr('This restaurant'),
      })),
    ));
    return;
  }
  await navigator.push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
}

/// The bag's restaurant's menu, if it is open somewhere under [context]'s
/// page. Pages below stay built, so the menu is looked for among them.
Route<dynamic>? _menuRouteBelow(BuildContext context, CartController cart) {
  final self = ModalRoute.of(context);
  Route<dynamic>? found;

  bool same(Restaurant r) =>
      (cart.branchId != null && r.branchId == cart.branchId) || (cart.restaurantId != null && r.id == cart.restaurantId);

  void visit(Element element) {
    final widget = element.widget;
    if (widget is RestaurantDetailScreen && same(widget.restaurant)) {
      final route = ModalRoute.of(element);
      // The page nearest the top wins when there are several.
      if (route != null && route != self && route.isActive) found = route;
      return;
    }
    element.visitChildElements(visit);
  }

  final navigator = Navigator.maybeOf(context);
  if (navigator == null) return null;
  (navigator.context as Element).visitChildElements(visit);
  return found;
}

/// "You may also like" (plan B5): up to three drinks or desserts from the
/// bag's own restaurant, found by the menu's category names, that are not
/// in the bag yet. Nothing from another restaurant, nothing paid for.
List<MenuItem> alsoLikeFrom(Restaurant restaurant, List<CartItem> bag) {
  final inBag = {for (final line in bag) ?line.menuItemId};
  final byId = {for (final item in restaurant.menu) item.id: item};
  final picked = <MenuItem>[];
  void take(MenuItem? item) {
    if (item == null || !item.available || inBag.contains(item.id) || picked.contains(item)) return;
    if (picked.length < 3) picked.add(item);
  }

  // First what customers really ordered with what is in the bag (the
  // server's "often ordered with"), then drinks and desserts.
  for (final line in bag) {
    for (final id in byId[line.menuItemId]?.oftenWith ?? const <String>[]) {
      take(byId[id]);
    }
  }
  for (final item in restaurant.menu) {
    if (_drinkOrDessert(item.category)) take(item);
  }
  return picked;
}

/// A category of drinks or desserts, in English or French ("Boissons",
/// "Desserts & glaces"), whole words only: a steak is not tea.
bool _drinkOrDessert(String category) {
  final lower = category.toLowerCase();
  if (lower.contains('ice cream')) return true;
  return lower.split(RegExp(r'[^a-zà-ÿ]+')).any(_sideWords.contains);
}

const _sideWords = {
  'drink', 'drinks', 'beverage', 'beverages', 'juice', 'juices', 'soda', 'sodas', 'smoothie', 'smoothies', //
  'milkshake', 'milkshakes', 'shake', 'shakes', 'coffee', 'tea', 'dessert', 'desserts', 'sweet', 'sweets', //
  'boisson', 'boissons', 'jus', 'café', 'cafés', 'thé', 'thés', 'glace', 'glaces',
};

/// A suggestion into the bag (plan B5): straight in when there is nothing
/// to choose, through its options when there is.
Future<void> addAlsoLike(BuildContext context, Restaurant restaurant, MenuItem item) async {
  HapticFeedback.selectionClick();
  if (item.modifiers.any((g) => g.required || g.minSelect > 0)) {
    await showOptionsSheet(context, item: item, restaurant: restaurant);
    return;
  }
  CartController.instance.add(CartItem(
    id: item.id,
    menuItemId: item.id,
    assetKey: item.assetKey,
    name: item.name,
    price: item.price,
    image: item.image,
  ));
  ScaffoldMessenger.maybeOf(context)?.showSnackBar(
    SnackBar(content: Text(tr('{item} added to your bag', {'item': item.name}))),
  );
}

class CartScreen extends StatefulWidget {
  const CartScreen({super.key, this.notes = const [], this.notesTitle});

  /// Notes to show as the bag opens, such as what a reorder could not put
  /// back (plan RO1). The bag's own check adds to them.
  final List<ChangeNote> notes;

  /// The heading over [notes]; "Your bag was updated" when null.
  final String? notesTitle;

  @override
  State<CartScreen> createState() => _CartScreenState();
}

class _CartScreenState extends State<CartScreen> {
  late List<ChangeNote> _notes = List.of(widget.notes);
  bool _checking = false;
  bool _closed = false;
  bool _canSchedule = false;

  /// The bag's restaurant's menu, for "You may also like" (plan B5).
  Restaurant? _menu;

  @override
  void initState() {
    super.initState();
    // The bag is checked against the restaurant as it is now, every time it
    // opens (plan B2, B4).
    WidgetsBinding.instance.addPostFrameCallback((_) => _check());
  }

  Future<void> _check() async {
    final cart = CartController.instance;
    if (!mounted || cart.items.isEmpty) return;
    final session = CustomerServices.instance.session;
    if (session.deliveryPoint == null || cart.branchId == null) return;

    unawaited(_loadMenu(cart.branchId!));
    setState(() => _checking = true);
    BagCheckResult result;
    try {
      result = await BagCheck(session: session, cart: cart).run();
    } catch (_) {
      // Never a reason to keep the bag from opening: checkout checks again.
      result = BagCheckResult.notChecked;
    }
    if (!mounted) return;
    setState(() {
      _checking = false;
      _closed = result.closed;
      _canSchedule = result.canSchedule;
      for (final note in result.notes) {
        if (!_notes.contains(note)) _notes.add(note);
      }
    });
  }

  Future<void> _loadMenu(String branchId) async {
    Restaurant? menu;
    try {
      menu = await CustomerServices.instance.catalogue.loadMenu(branchId);
    } catch (_) {
      return; // Nothing suggested; the bag works without.
    }
    if (!mounted || menu == null || CartController.instance.branchId != branchId) return;
    setState(() => _menu = menu);
  }

  void _schedule() {
    HapticFeedback.selectionClick();
    Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => const CheckoutPaymentScreen(scheduleFirst: true)),
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final cart = CartController.instance;
    final reduceMotion = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    final top = MediaQuery.of(context).padding.top + kToolbarHeight + TastySpacing.stackMd;

    final notes = _notes.isEmpty
        ? null
        : ChangeNotes(
            notes: _notes,
            title: widget.notesTitle,
            onDismiss: () => setState(() => _notes = []),
          );

    return Scaffold(
      backgroundColor: scheme.surface,
      // Frosted app bar + checkout bar; content scrolls under both.
      extendBody: true,
      extendBodyBehindAppBar: true,
      appBar: GlassAppBar(
        leading: const BackButton(),
        title: Text(tr('Your bag')),
        actions: [
          ListenableBuilder(
            listenable: cart,
            builder: (_, _) => cart.items.isEmpty
                ? const SizedBox.shrink()
                : TextButton(
                    key: const Key('bag-clear'),
                    onPressed: () => confirmClearBag(context),
                    child: Text(tr('Clear')),
                  ),
          ),
        ],
      ),
      body: ListenableBuilder(
        listenable: cart,
        builder: (_, _) {
          if (cart.items.isEmpty) {
            // What the check took out stays said above the empty bag.
            if (notes == null) return _EmptyState();
            return ListView(
              padding: EdgeInsets.fromLTRB(TastySpacing.marginPage, top, TastySpacing.marginPage, TastySpacing.marginPage),
              children: [notes, const SizedBox(height: TastySpacing.stackMd), _EmptyState()],
            );
          }
          final header = <Widget>[
            // A thin line while the bag is checked; the lines stay put.
            if (_checking)
              reduceMotion
                  ? Text(
                      tr('Checking your bag…'),
                      key: const Key('bag-checking'),
                      style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                    )
                  : const LinearProgressIndicator(key: Key('bag-checking'), minHeight: 2),
            // The restaurant first: one bag is one restaurant (TL-051, B1).
            _BagHeader(cart: cart),
            if (_closed)
              _ClosedCard(
                restaurant: cart.restaurantName ?? tr('This restaurant'),
                canSchedule: _canSchedule,
                onSchedule: _schedule,
                onEmpty: () => emptyBagWithUndo(context),
              ),
            ?notes,
          ];
          // Under the bag's own lines, never before them; not while the
          // kitchen is closed (plan B5).
          final menu = _menu;
          final also = menu == null || _closed || !menu.canOrder ? const <MenuItem>[] : alsoLikeFrom(menu, cart.items);
          final footer = <Widget>[if (also.isNotEmpty) _AlsoLike(items: also, restaurant: menu!)];
          return ListView.separated(
            // Clear the frosted app bar (status bar + toolbar) at the top.
            padding: EdgeInsets.fromLTRB(TastySpacing.marginPage, top, TastySpacing.marginPage, 140),
            itemCount: header.length + cart.items.length + footer.length,
            separatorBuilder: (_, _) => const SizedBox(height: 10),
            itemBuilder: (_, i) {
              if (i < header.length) return header[i];
              final line = i - header.length;
              if (line < cart.items.length) return _LineRow(index: line, item: cart.items[line]);
              return footer[line - cart.items.length];
            },
          );
        },
      ),
      bottomNavigationBar: ListenableBuilder(
        listenable: cart,
        builder: (_, _) {
          if (cart.items.isEmpty) return const SizedBox.shrink();
          return GlassBar(
            child: SafeArea(
              top: false,
              child: Padding(
                padding: const EdgeInsets.all(TastySpacing.marginPage),
                child: FilledButton(
                  key: const Key('bag-checkout'),
                  onPressed: () {
                    HapticFeedback.mediumImpact();
                    Navigator.of(context).push(
                      MaterialPageRoute(
                        builder: (_) => const CheckoutPaymentScreen(),
                      ),
                    );
                  },
                  // The same orange main button as the dish sheet and
                  // checkout (design benchmark, Dec 2026: one main style).
                  style: FilledButton.styleFrom(
                    backgroundColor: TastyColors.primary,
                    foregroundColor: TastyColors.onPrimary,
                    padding: const EdgeInsets.symmetric(vertical: 16),
                  ),
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Flexible(
                        child: Text(
                          tr('Checkout'),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: text.titleSmall?.copyWith(color: TastyColors.onPrimary),
                        ),
                      ),
                      const SizedBox(width: 8),
                      // Smaller rather than cut off with large text on a
                      // narrow phone.
                      Flexible(
                        child: Container(
                          padding: const EdgeInsets.symmetric(
                            horizontal: 10,
                            vertical: 3,
                          ),
                          decoration: BoxDecoration(
                            color: TastyColors.onPrimary.withValues(alpha: 0.10),
                            borderRadius: TastyRadii.fullRadius,
                          ),
                          child: FittedBox(
                            fit: BoxFit.scaleDown,
                            child: Text(
                              formatFc(cart.subtotal.round()),
                              key: const Key('bag-subtotal'),
                              maxLines: 1,
                              style: text.titleSmall?.copyWith(
                                color: TastyColors.brandInk,
                              ),
                            ),
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          );
        },
      ),
    );
  }
}

/// The restaurant the bag is from, and "Add more items" back to its menu
/// (plan B1).
class _BagHeader extends StatelessWidget {
  const _BagHeader({required this.cart});

  final CartController cart;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final logoKey = cart.restaurantAssetKey ?? cart.restaurantId;
    final name = cart.restaurantName ?? tr('This restaurant');
    // With the branch (staging QA P11): two branches of one restaurant.
    final label = cart.restaurantLabel ?? name;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            if (logoKey != null && TastyLogoAssets.logoForRestaurant(logoKey) != null) ...[
              RestaurantLogoBadge(restaurantId: logoKey, restaurantName: name, size: 36),
              const SizedBox(width: 10),
            ],
            Expanded(
              child: Text(
                label,
                key: const Key('bag-restaurant'),
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: text.titleMedium,
              ),
            ),
          ],
        ),
        TextButton.icon(
          key: const Key('bag-add-more'),
          onPressed: () => openBagRestaurant(context),
          style: TextButton.styleFrom(padding: const EdgeInsets.symmetric(horizontal: 4), minimumSize: const Size(48, 44)),
          icon: const Icon(Icons.add, size: 18),
          label: Text(tr('Add more items')),
        ),
      ],
    );
  }
}

/// "You may also like" (plan B5): a drink or a dessert from the same
/// kitchen, one tap away, under the bag's lines. Never shown between
/// Confirm Order and paying (plan C5).
class _AlsoLike extends StatelessWidget {
  const _AlsoLike({required this.items, required this.restaurant});

  final List<MenuItem> items;
  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Column(
      key: const Key('bag-also-like'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const SizedBox(height: TastySpacing.stackSm),
        Semantics(header: true, child: Text(tr('Often ordered with'), style: text.titleMedium)),
        const SizedBox(height: TastySpacing.stackSm),
        for (final item in items)
          Padding(
            padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
            child: Material(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.cardRadius,
              child: InkWell(
                key: Key('bag-also-like-${item.id}'),
                borderRadius: TastyRadii.cardRadius,
                onTap: () => addAlsoLike(context, restaurant, item),
                child: Padding(
                  padding: const EdgeInsets.all(8),
                  child: Row(
                    children: [
                      ClipRRect(
                        borderRadius: TastyRadii.mdRadius,
                        child: SizedBox(
                          width: 44,
                          height: 44,
                          child: TastyFoodImage(
                            path: item.image,
                            fit: BoxFit.cover,
                            errorBuilder: (_, _, _) => Container(color: scheme.surfaceContainer),
                          ),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(item.name, maxLines: 2, overflow: TextOverflow.ellipsis, style: text.titleSmall),
                            Text(formatFc(item.price.round()), style: text.labelMedium?.copyWith(color: scheme.onSurface)),
                          ],
                        ),
                      ),
                      const SizedBox(width: 8),
                      Icon(
                        Icons.add_circle_outline,
                        color: scheme.onSurface,
                        semanticLabel: tr('Add {item} to your bag', {'item': item.name}),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
      ],
    );
  }
}

/// "Burger Lab is closed now." with what can still be done (plan B4).
class _ClosedCard extends StatelessWidget {
  const _ClosedCard({
    required this.restaurant,
    required this.canSchedule,
    required this.onSchedule,
    required this.onEmpty,
  });

  final String restaurant;
  final bool canSchedule;
  final VoidCallback onSchedule;
  final VoidCallback onEmpty;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final ink = scheme.onErrorContainer;
    return Semantics(
      liveRegion: true,
      container: true,
      child: Container(
        key: const Key('bag-closed'),
        padding: const EdgeInsets.all(TastySpacing.stackMd),
        decoration: BoxDecoration(color: scheme.errorContainer, borderRadius: TastyRadii.cardRadius),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              canSchedule
                  ? tr('{restaurant} is closed now. Schedule your order for later, or empty your bag.', {'restaurant': restaurant})
                  : tr('{restaurant} is closed now. Empty your bag, or come back when it opens.', {'restaurant': restaurant}),
              style: text.bodyMedium?.copyWith(color: ink),
            ),
            const SizedBox(height: TastySpacing.stackSm),
            Wrap(
              spacing: TastySpacing.stackSm,
              runSpacing: TastySpacing.stackSm,
              children: [
                if (canSchedule)
                  FilledButton(
                    key: const Key('bag-closed-schedule'),
                    onPressed: onSchedule,
                    child: Text(tr('Schedule')),
                  ),
                OutlinedButton(
                  key: const Key('bag-closed-empty'),
                  onPressed: onEmpty,
                  style: OutlinedButton.styleFrom(foregroundColor: ink),
                  child: Text(tr('Empty bag')),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

class _LineRow extends StatelessWidget {
  const _LineRow({required this.index, required this.item});
  final int index;
  final CartItem item;

  /// The same line keeps its key while its count changes.
  String get _identity => item.isCombo
      ? 'combo:${item.comboId}'
      : '${item.menuItemId ?? item.id}:${([...item.modifierIds]..sort()).join('+')}:${item.modifier ?? ''}:${item.noteText ?? ''}';

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final cart = CartController.instance;
    // Swipe it away, like the bin (plan §2.4); Undo brings it back.
    return Dismissible(
      key: ValueKey('bag-dismiss-$_identity'),
      direction: DismissDirection.endToStart,
      onDismissed: (_) => removeBagLine(context, index),
      background: Container(
        alignment: AlignmentDirectional.centerEnd,
        padding: const EdgeInsets.symmetric(horizontal: TastySpacing.gutterCard),
        decoration: BoxDecoration(color: scheme.errorContainer, borderRadius: TastyRadii.cardRadius),
        child: Icon(Icons.delete_outline, color: scheme.onErrorContainer),
      ),
      child: Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
      key: Key('bag-line-$index'),
      borderRadius: TastyRadii.cardRadius,
      onTap: () => editBagLine(context, item),
      child: Container(
      decoration: BoxDecoration(
        borderRadius: TastyRadii.cardRadius,
        boxShadow: TastyShadows.ambient,
      ),
      padding: const EdgeInsets.all(10),
      child: Row(
        children: [
          ClipRRect(
            borderRadius: TastyRadii.mdRadius,
            child: SizedBox(
              width: 56,
              height: 56,
              child: TastyFoodImage(path:
                item.image,
                fit: BoxFit.cover,
                errorBuilder: (_, _, _) =>
                    Container(color: scheme.surfaceContainer),
              ),
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(item.name, style: text.titleSmall),
                if (item.modifier != null)
                  Text(
                    item.modifier!,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: text.labelMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                if (item.noteText != null)
                  Text(
                    '“${item.noteText}”',
                    key: Key('cart-line-note-$index'),
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: text.labelMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                      fontStyle: FontStyle.italic,
                    ),
                  ),
                if (!item.isCombo)
                  Text(
                    tr('Tap to change'),
                    style: text.labelSmall?.copyWith(color: scheme.onSurface),
                  ),
                const SizedBox(height: 4),
                Text(
                  formatFc(item.lineTotal.round()),
                  style: text.titleSmall?.copyWith(color: scheme.onSurface),
                ),
              ],
            ),
          ),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 4),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLow,
              borderRadius: TastyRadii.fullRadius,
            ),
            child: Row(
              children: [
                IconButton(
                  key: Key('bag-line-$index-less'),
                  iconSize: 18,
                  // Keep a 44px target — compact density shrank these to 40.
                  constraints: const BoxConstraints(
                    minWidth: 44,
                    minHeight: 44,
                  ),
                  padding: EdgeInsets.zero,
                  tooltip: item.quantity == 1 ? tr('Remove') : null,
                  icon: Icon(
                    item.quantity == 1 ? Icons.delete_outline : Icons.remove,
                  ),
                  onPressed: () {
                    // The last one goes with Undo (plan B3).
                    if (item.quantity == 1) {
                      removeBagLine(context, index);
                      return;
                    }
                    HapticFeedback.selectionClick();
                    cart.dec(index);
                  },
                ),
                Text('${item.quantity}', style: text.titleSmall),
                IconButton(
                  iconSize: 18,
                  constraints: const BoxConstraints(
                    minWidth: 44,
                    minHeight: 44,
                  ),
                  padding: EdgeInsets.zero,
                  icon: const Icon(Icons.add),
                  // At the limit the button says why rather than going quiet.
                  tooltip: cart.canIncrease(index)
                      ? null
                      : tr('Up to {max} of one dish per order', {'max': CartController.maxQuantity}),
                  onPressed: cart.canIncrease(index)
                      ? () {
                          HapticFeedback.selectionClick();
                          cart.inc(index);
                        }
                      : null,
                ),
              ],
            ),
          ),
        ],
      ),
      ),
      ),
      ),
    );
  }
}

class _EmptyState extends StatelessWidget {
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 96,
              height: 96,
              decoration: BoxDecoration(
                color: TastyColors.brandOrangeTint,
                shape: BoxShape.circle,
              ),
              child: Icon(
                Icons.shopping_bag_outlined,
                size: 44,
                color: TastyColors.brandOrangeDeep,
              ),
            ),
            const SizedBox(height: TastySpacing.stackLg),
            Text(
              tr('Your bag is empty'),
              style: text.headlineSmall,
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 8),
            Text(
              tr('Browse restaurants and tap a dish to add it here.'),
              style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: TastySpacing.stackLg),
            FilledButton.icon(
              // To the restaurants, not back to the last menu (TL-053).
              onPressed: () => Navigator.of(context).popUntil((route) => route.isFirst),
              icon: const Icon(Icons.explore_outlined),
              label: Text(tr('Browse restaurants')),
              style: FilledButton.styleFrom(
                backgroundColor: TastyColors.brandOrange,
                foregroundColor: TastyColors.brandInk,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
