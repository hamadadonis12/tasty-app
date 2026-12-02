import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/tasty_food_image.dart';
import 'package:flutter/services.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart'
    show GlassIconButton;

import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../../l10n/tr.dart';

/// `customize_your_order` — bottom-sheet-style product detail.
///
/// Now driven by a passed-in [MenuItem] so tapping "Plateau mix shawarma" actually
/// shows Plateau mix shawarma (not the Swiss Mushroom Burger). Falls back to
/// the demo burger when constructed without arguments (gallery mode).
class CustomizeOrderScreen extends StatefulWidget {
  const CustomizeOrderScreen({super.key, this.item, this.restaurantName, this.restaurant});
  final MenuItem? item;
  final String? restaurantName;

  /// Where the item comes from: one basket holds one restaurant, and a
  /// closed restaurant cannot be ordered from (audit CA-08).
  final Restaurant? restaurant;
  @override
  State<CustomizeOrderScreen> createState() => _CustomizeOrderScreenState();
}

class _CustomizeOrderScreenState extends State<CustomizeOrderScreen> {
  late final MenuItem _item;
  // One set of selected option indices per modifier group. Single-select groups
  // hold exactly one index; multi-select groups hold zero or more.
  late final List<Set<int>> _selections;
  int _quantity = 1;

  /// Why this cannot go in the basket right now, or null (audit CA-08):
  /// sold-out items and closed restaurants used to look orderable until
  /// Confirm refused them.
  String? get _blockedReason {
    if (!_item.available) return tr('Sold out');
    final r = widget.restaurant;
    if (r != null && (!r.isOpen || !r.orderable)) return tr('Closed now');
    // A group's minimum is checked before Add (audit CA-15), not refused
    // later at checkout.
    for (var g = 0; g < _item.modifiers.length; g++) {
      if (_selections[g].length < _minimumOf(_item.modifiers[g])) {
        return tr('Choose {group}', {'group': _item.modifiers[g].name});
      }
    }
    return null;
  }

  /// The least this group needs: its minimum, and at least one when required.
  static int _minimumOf(ModifierGroup g) =>
      g.required && g.minSelect < 1 ? 1 : g.minSelect;

  /// One restaurant per basket (audit CA-08). Asks before replacing a basket
  /// from somewhere else; true when the item may be added.
  Future<bool> _bindCartToRestaurant() async {
    final r = widget.restaurant;
    if (r == null) return true;

    final cart = CartController.instance;
    if (cart.setRestaurant(id: r.id, name: r.name, branchId: r.branchId, assetKey: r.assetKey)) {
      return true;
    }

    final replace = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr('Start a new basket?')),
        content: Text(tr('Your basket has items from {restaurant}. One order comes from one restaurant.', {
          'restaurant': cart.restaurantName ?? tr('another restaurant'),
        })),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Keep my basket'))),
          FilledButton(
            key: const Key('replace-basket'),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(tr('Start new basket')),
          ),
        ],
      ),
    );
    if (replace != true) return false;

    cart.clear();
    return cart.setRestaurant(id: r.id, name: r.name, branchId: r.branchId, assetKey: r.assetKey);
  }

  @override
  void initState() {
    super.initState();
    // Gallery default: a representative customizable item.
    // Gallery default: the signature item of the first catalogue restaurant,
    // so this cannot break when the catalogue changes.
    _item = widget.item ?? RestaurantCatalog.all.first.menu.first;
    // A required single choice starts on its first option; an optional one
    // starts empty (audit CA-15) - it used to tick, and charge, the first
    // option without the customer choosing it.
    _selections = [
      for (final g in _item.modifiers)
        !g.multiSelect && _minimumOf(g) > 0 && g.options.isNotEmpty ? <int>{0} : <int>{},
    ];
  }

  double get _unitPrice {
    var p = _item.price;
    for (var g = 0; g < _item.modifiers.length; g++) {
      for (final i in _selections[g]) {
        p += _item.modifiers[g].options[i].priceDelta;
      }
    }
    return p;
  }

  /// The backend ids of every chosen option, in group order.
  ///
  /// These are what travel with the order. The sentence built by
  /// [_selectedSummary] beside them is for the cart line and nothing more - a
  /// kitchen renaming an option must not change what the customer receives.
  List<String> _selectedModifierIds() {
    final ids = <String>[];

    for (var g = 0; g < _item.modifiers.length; g++) {
      for (final index in _selections[g]) {
        final id = _item.modifiers[g].options[index].id;
        if (id != null) ids.add(id);
      }
    }

    return ids;
  }

  String _selectedSummary() {
    if (_item.modifiers.isEmpty) return '';
    final parts = <String>[];
    for (var g = 0; g < _item.modifiers.length; g++) {
      final sel = _selections[g];
      if (sel.isEmpty) continue;
      final names = sel
          .map((i) => _item.modifiers[g].options[i].name)
          .join(', ');
      parts.add('${_item.modifiers[g].name}: $names');
    }
    return parts.join(' · ');
  }

  String _deltaLabel(double d) =>
      '+ ${formatFc(d.round())}';

  String _groupHint(ModifierGroup g) {
    if (!g.multiSelect) return _minimumOf(g) > 0 ? tr('Select 1 option') : tr('Up to 1 option');
    if (_minimumOf(g) > 1) return tr('Choose at least {min}', {'min': _minimumOf(g)});
    if (g.maxSelect != null) return tr('Choose up to {maxSelect}', {'maxSelect': g.maxSelect});
    return tr('Add as many as you like');
  }

  /// Builds one modifier group: a header + hint + either radio rows
  /// (single-select) or checkbox rows (multi-select, with optional cap).
  List<Widget> _buildModifierGroup(int g, TextTheme text, ColorScheme scheme) {
    final grp = _item.modifiers[g];
    final sel = _selections[g];
    // Required whenever a choice must be made, single or multiple (CA-15).
    final isRequired = _minimumOf(grp) > 0;
    final atCap = grp.maxSelect != null && sel.length >= grp.maxSelect!;
    return [
      const SizedBox(height: TastySpacing.sectionGap),
      Row(
        children: [
          Expanded(child: Text(grp.name, style: text.titleSmall)),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
            decoration: BoxDecoration(
              color: isRequired
                  ? scheme.primary
                  : scheme.surfaceContainerHighest,
              borderRadius: TastyRadii.fullRadius,
            ),
            child: Text(
              isRequired ? tr('Required') : tr('Optional'),
              style: text.labelSmall?.copyWith(
                color: isRequired ? scheme.onPrimary : scheme.onSurfaceVariant,
              ),
            ),
          ),
        ],
      ),
      Text(
        _groupHint(grp),
        style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
      ),
      const SizedBox(height: 6),
      if (grp.multiSelect)
        for (var i = 0; i < grp.options.length; i++)
          CheckboxListTile(
            value: sel.contains(i),
            // Disable unchecked options once the cap is reached.
            onChanged: (!sel.contains(i) && atCap)
                ? null
                : (v) {
                    HapticFeedback.selectionClick();
                    setState(() {
                      if (v ?? false) {
                        sel.add(i);
                      } else {
                        sel.remove(i);
                      }
                    });
                  },
            title: Text(grp.options[i].name),
            secondary: Text(_deltaLabel(grp.options[i].priceDelta)),
            contentPadding: EdgeInsets.zero,
            // Keep the control on the left to match the radio rows above.
            controlAffinity: ListTileControlAffinity.leading,
            activeColor: scheme.primary,
          )
      else
        RadioGroup<int>(
          groupValue: sel.isEmpty ? -1 : sel.first,
          onChanged: (v) {
            HapticFeedback.selectionClick();
            setState(() {
              sel.clear();
              // An optional choice can be taken back by tapping it again.
              if (v != null) sel.add(v);
            });
          },
          child: Column(
            children: [
              for (var i = 0; i < grp.options.length; i++)
                RadioListTile<int>(
                  value: i,
                  toggleable: !isRequired,
                  title: Text(grp.options[i].name),
                  secondary: Text(_deltaLabel(grp.options[i].priceDelta)),
                  contentPadding: EdgeInsets.zero,
                  controlAffinity: ListTileControlAffinity.leading,
                  activeColor: scheme.primary,
                ),
            ],
          ),
        ),
    ];
  }

  /// A fixed 40px circular glass button for the hero app bar. Stays the same
  /// size whether the SliverAppBar is expanded or collapsed (the old
  /// CircleAvatar ballooned to fill the toolbar slot on scroll).
  Widget _circleButton(IconData icon, VoidCallback onPressed, {required String label}) {
    return Padding(
      padding: const EdgeInsets.all(8),
      // Real iOS 26 Liquid Glass floating control over the hero image.
      // Named for screen readers (audit CA-40).
      child: Semantics(
        button: true,
        label: label,
        excludeSemantics: true,
        child: GlassIconButton(
          icon: Icon(icon, size: 20),
          onPressed: onPressed,
          size: 40,
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final total = _unitPrice * _quantity;

    return Scaffold(
      backgroundColor: scheme.surface,
      body: Stack(
        children: [
          CustomScrollView(
            slivers: [
              SliverAppBar(
                pinned: true,
                expandedHeight: 320,
                backgroundColor: scheme.surface,
                surfaceTintColor: Colors.transparent,
                leadingWidth: 56,
                leading: _circleButton(Icons.arrow_back, () {
                  HapticFeedback.lightImpact();
                  Navigator.of(context).maybePop();
                }, label: tr('Back')),
                // No heart here: dishes cannot be saved, and a button that
                // only vibrated said otherwise (audit CA-40).
                actions: const [SizedBox(width: TastySpacing.stackMd)],
                flexibleSpace: FlexibleSpaceBar(
                  background: TastyFoodImage(path: 
                    _item.image,
                    fit: BoxFit.cover,
                    errorBuilder: (_, _, _) =>
                        Container(color: scheme.surfaceContainer),
                  ),
                ),
              ),
              SliverPadding(
                // Bottom padding must clear the sticky Add bar + the device's
                // bottom nav inset, or the last modifier option hides behind it.
                padding: EdgeInsets.fromLTRB(
                  TastySpacing.marginPage,
                  TastySpacing.stackLg,
                  TastySpacing.marginPage,
                  150 + MediaQuery.viewPaddingOf(context).bottom,
                ),
                sliver: SliverList(
                  delegate: SliverChildListDelegate([
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Expanded(
                          child: Text(_item.name, style: text.headlineSmall),
                        ),
                        const SizedBox(width: 8),
                        // At large text scales the price alone can exceed the
                        // row, so it flexes too rather than pushing off-screen.
                        Flexible(
                          child: Text(
                            formatFc(_item.price.round()),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: text.headlineSmall?.copyWith(
                              color: scheme.primary,
                            ),
                          ),
                        ),
                      ],
                    ),
                    if (widget.restaurantName != null) ...[
                      const SizedBox(height: 4),
                      Text(
                        tr('from {restaurantName}', {'restaurantName': widget.restaurantName}),
                        style: text.labelMedium?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                    const SizedBox(height: 8),
                    Text(
                      _item.description,
                      style: text.bodyMedium?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                    if (_item.modifiers.isEmpty) ...[
                      const SizedBox(height: TastySpacing.sectionGap),
                      Container(
                        padding: const EdgeInsets.all(TastySpacing.stackMd),
                        decoration: BoxDecoration(
                          color: scheme.surfaceContainerLow,
                          borderRadius: TastyRadii.lgRadius,
                        ),
                        child: Row(
                          children: [
                            Icon(
                              Icons.info_outline,
                              color: scheme.onSurfaceVariant,
                            ),
                            const SizedBox(width: 10),
                            Expanded(
                              child: Text(
                                tr('No options to customize for this dish.'),
                                style: text.bodySmall,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ],
                    for (var g = 0; g < _item.modifiers.length; g++)
                      ..._buildModifierGroup(g, text, scheme),
                  ]),
                ),
              ),
            ],
          ),
          // Sticky add-to-cart bar
          Positioned(
            left: 0,
            right: 0,
            bottom: 0,
            child: Container(
              padding: const EdgeInsets.fromLTRB(
                TastySpacing.marginPage,
                TastySpacing.stackMd,
                TastySpacing.marginPage,
                TastySpacing.stackLg,
              ),
              decoration: BoxDecoration(
                color: scheme.surfaceContainerLowest,
                boxShadow: TastyShadows.sheet,
              ),
              child: SafeArea(
                top: false,
                child: Row(
                  children: [
                    Container(
                      decoration: BoxDecoration(
                        color: scheme.surfaceContainerLow,
                        borderRadius: TastyRadii.fullRadius,
                      ),
                      child: Row(
                        children: [
                          IconButton(
                            icon: const Icon(Icons.remove),
                            onPressed: _quantity > 1
                                ? () {
                                    HapticFeedback.selectionClick();
                                    setState(() => _quantity--);
                                  }
                                : null,
                          ),
                          AnimatedSwitcher(
                            duration: TastyMotion.durationSm,
                            transitionBuilder: (c, a) =>
                                ScaleTransition(scale: a, child: c),
                            child: Text(
                              '$_quantity',
                              key: ValueKey(_quantity),
                              style: text.titleMedium,
                            ),
                          ),
                          IconButton(
                            icon: const Icon(Icons.add),
                            // The server's limit per line (NF-094).
                            onPressed: _quantity < CartController.maxQuantity
                                ? () {
                                    HapticFeedback.selectionClick();
                                    setState(() => _quantity++);
                                  }
                                : null,
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: FilledButton(
                        key: const Key('customize-add'),
                        onPressed: _blockedReason != null
                            ? null
                            : () async {
                          HapticFeedback.mediumImpact();
                          if (!await _bindCartToRestaurant()) return;
                          if (!context.mounted) return;
                          CartController.instance.add(
                            CartItem(
                              id: _item.id,
                              // The backend's ids, carried from the menu this
                              // item was opened from. What the order is placed
                              // against.
                              menuItemId: _item.id,
                              modifierIds: _selectedModifierIds(),
                              assetKey: _item.assetKey,
                              name: _item.name,
                              price: _unitPrice,
                              image: _item.image,
                              modifier: _selectedSummary().isEmpty
                                  ? null
                                  : _selectedSummary(),
                              quantity: _quantity,
                            ),
                          );
                          Navigator.of(context).maybePop();
                        },
                        style: FilledButton.styleFrom(
                          backgroundColor: scheme.primaryContainer,
                          foregroundColor: scheme.onPrimaryContainer,
                          padding: const EdgeInsets.symmetric(vertical: 14),
                        ),
                        child: Row(
                          mainAxisAlignment: MainAxisAlignment.center,
                          children: [
                            Flexible(
                              child: Text(
                                _blockedReason ??
                                    tr('Add to Cart  ·  {amount}', {'amount': formatFc(total.round())}),
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: text.titleSmall?.copyWith(
                                  color: scheme.onPrimaryContainer,
                                  fontWeight: FontWeight.bold,
                                ),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}
