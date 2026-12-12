import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../features/browse/quick_add.dart';
import '../features/catalogue/branch_state_label.dart';
import '../features/catalogue/catalogue_assembler.dart';
import '../l10n/tr.dart';
import '../models/menu_item.dart';
import '../models/restaurant.dart';
import '../state/app_state.dart';
import '../state/cart_controller.dart';
import 'basket_guard.dart';
import 'dish_details.dart';
import 'tasty_food_image.dart';

/// A dish's options as a sheet over the menu (plan O1-O4): the menu stays
/// in view behind it, and a drag down closes it.
///
/// Unlike the full options page, Add is always tappable. When a choice is
/// missing it scrolls to the first group that needs one, lights it up and
/// says what to choose, instead of a greyed button the customer has to work
/// out. True when the bag changed.
Future<bool> showOptionsSheet(
  BuildContext context, {
  required MenuItem item,
  required Restaurant restaurant,
  CartItem? editLine,
  List<String> preselected = const [],
}) async {
  HapticFeedback.selectionClick();
  final added = await showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    backgroundColor: Colors.transparent,
    builder: (sheetContext) => DraggableScrollableSheet(
      initialChildSize: 0.92,
      minChildSize: 0.4,
      maxChildSize: 0.92,
      expand: false,
      builder: (_, scroll) => OptionsSheet(
        item: item,
        restaurant: restaurant,
        editLine: editLine,
        preselected: preselected,
        scrollController: scroll,
      ),
    ),
  );
  return added ?? false;
}

class OptionsSheet extends StatefulWidget {
  const OptionsSheet({
    super.key,
    required this.item,
    required this.restaurant,
    this.editLine,
    this.preselected = const [],
    this.scrollController,
  });

  final MenuItem item;
  final Restaurant restaurant;

  /// A line already in the bag, to change its options (plan O6).
  final CartItem? editLine;

  /// Options chosen before ("Your usual" whose options changed since).
  final List<String> preselected;

  final ScrollController? scrollController;

  @override
  State<OptionsSheet> createState() => _OptionsSheetState();
}

class _OptionsSheetState extends State<OptionsSheet> {
  MenuItem get _item => widget.item;

  /// One set of chosen option positions per group.
  late final List<Set<int>> _selections;
  late final List<GlobalKey> _groupKeys = [for (final _ in _item.modifiers) GlobalKey()];
  int _quantity = 1;

  /// The group lit up after Add found it missing, and the one whose limit
  /// was just reached.
  int? _flashing;
  int? _capFlash;

  /// Add was tapped with something missing: the missing groups say so until
  /// they are chosen.
  bool _triedToAdd = false;
  Timer? _flashTimer;

  bool get _editing => widget.editLine != null;

  @override
  void initState() {
    super.initState();
    final chosen = (widget.editLine?.modifierIds ?? widget.preselected).toSet();
    _selections = [
      for (final g in _item.modifiers)
        {
          for (var i = 0; i < g.options.length; i++)
            if (g.options[i].id != null && chosen.contains(g.options[i].id)) i,
        },
    ];
    // A required choice with only one answer is already made (plan O3).
    for (var g = 0; g < _item.modifiers.length; g++) {
      final group = _item.modifiers[g];
      if (minimumChoices(group) > 0 && group.options.length == 1 && _selections[g].isEmpty) {
        _selections[g].add(0);
      }
    }
    _quantity = widget.editLine?.quantity ?? 1;
  }

  @override
  void dispose() {
    _flashTimer?.cancel();
    super.dispose();
  }

  /// Why it cannot go in the bag at all now: sold out, not served at this
  /// hour, or the restaurant not taking orders. Missing choices are not a
  /// reason: Add shows them.
  String? get _blocked {
    if (!_item.available) {
      final from = _item.availableFrom;
      return from != null ? CatalogueAssembler.availableFromNote(from) : tr('Sold out');
    }
    if (!widget.restaurant.canOrder) return BranchStateText.short(widget.restaurant.status) ?? tr('Closed now');
    return null;
  }

  int? get _firstMissing {
    for (var g = 0; g < _item.modifiers.length; g++) {
      if (_selections[g].length < minimumChoices(_item.modifiers[g])) return g;
    }
    return null;
  }

  double get _unitPrice {
    var price = _item.price;
    for (var g = 0; g < _item.modifiers.length; g++) {
      for (final i in _selections[g]) {
        price += _item.modifiers[g].options[i].priceDelta;
      }
    }
    return price;
  }

  List<String> get _chosenIds => [
        for (var g = 0; g < _item.modifiers.length; g++)
          for (final i in _selections[g])
            if (_item.modifiers[g].options[i].id != null) _item.modifiers[g].options[i].id!,
      ];

  void _flash(int group, {bool cap = false}) {
    _flashTimer?.cancel();
    setState(() {
      if (cap) {
        _capFlash = group;
      } else {
        _flashing = group;
      }
    });
    _flashTimer = Timer(Duration(milliseconds: cap ? 1000 : 1200), () {
      if (mounted) {
        setState(() {
          _flashing = null;
          _capFlash = null;
        });
      }
    });
  }

  Future<void> _add() async {
    final missing = _firstMissing;
    if (missing != null) {
      // Plan O2: show the customer where, rather than refusing.
      HapticFeedback.heavyImpact();
      setState(() => _triedToAdd = true);
      final target = _groupKeys[missing].currentContext;
      if (target != null) {
        await Scrollable.ensureVisible(target, duration: TastyMotion.durationMd, curve: TastyMotion.standard, alignment: 0.1);
      }
      if (mounted) _flash(missing);
      return;
    }

    if (!_editing && !await bindBasketTo(context, widget.restaurant)) return;
    if (!mounted) return;
    HapticFeedback.mediumImpact();
    final line = cartLineFor(_item, modifierIds: _chosenIds, quantity: _quantity);
    if (_editing) {
      CartController.instance.replace(widget.editLine!, line);
    } else {
      CartController.instance.add(line);
    }
    Navigator.of(context).pop(true);
  }

  String _hint(ModifierGroup g) {
    final min = minimumChoices(g);
    if (!g.multiSelect) return min > 0 ? tr('Select 1 option') : tr('Up to 1 option');
    if (min > 1) return tr('Choose at least {min}', {'min': min});
    if (g.maxSelect != null) return tr('Choose up to {maxSelect}', {'maxSelect': g.maxSelect});
    return tr('Add as many as you like');
  }

  Widget _group(int g, ColorScheme scheme, TextTheme text) {
    final group = _item.modifiers[g];
    final chosen = _selections[g];
    final required = minimumChoices(group) > 0;
    final missing = _triedToAdd && chosen.length < minimumChoices(group);
    final atCap = group.multiSelect && group.maxSelect != null && chosen.length >= group.maxSelect!;
    final lit = _flashing == g;

    return AnimatedContainer(
      key: _groupKeys[g],
      duration: TastyMotion.durationSm,
      margin: const EdgeInsets.only(top: TastySpacing.stackLg),
      padding: const EdgeInsets.fromLTRB(12, 10, 12, 4),
      decoration: BoxDecoration(
        color: lit ? scheme.errorContainer.withValues(alpha: 0.55) : Colors.transparent,
        borderRadius: TastyRadii.lgRadius,
        border: Border.all(color: missing ? scheme.error : Colors.transparent, width: 1.5),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Expanded(child: Text(group.name, style: text.titleSmall)),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                decoration: BoxDecoration(
                  color: required ? scheme.primary : scheme.surfaceContainerHighest,
                  borderRadius: TastyRadii.fullRadius,
                ),
                child: Text(
                  required ? tr('Required') : tr('Optional'),
                  style: text.labelSmall?.copyWith(color: required ? scheme.onPrimary : scheme.onSurfaceVariant),
                ),
              ),
            ],
          ),
          AnimatedDefaultTextStyle(
            duration: TastyMotion.durationSm,
            style: (text.labelMedium ?? const TextStyle()).copyWith(
              color: _capFlash == g ? scheme.primary : (missing ? scheme.error : scheme.onSurfaceVariant),
              fontWeight: _capFlash == g || missing ? FontWeight.w700 : null,
            ),
            child: Text(missing ? tr('Please choose {group}', {'group': group.name}) : _hint(group)),
          ),
          const SizedBox(height: 4),
          if (group.multiSelect)
            for (var i = 0; i < group.options.length; i++)
              CheckboxListTile(
                key: Key('option-${group.id ?? g}-$i'),
                value: chosen.contains(i),
                onChanged: (v) {
                  if ((v ?? false) && atCap) {
                    // Plan O4: the limit says itself instead of a dead tap.
                    HapticFeedback.selectionClick();
                    _flash(g, cap: true);
                    return;
                  }
                  HapticFeedback.selectionClick();
                  setState(() => (v ?? false) ? chosen.add(i) : chosen.remove(i));
                },
                title: Text(
                  group.options[i].name,
                  style: atCap && !chosen.contains(i) ? TextStyle(color: scheme.onSurfaceVariant.withValues(alpha: 0.6)) : null,
                ),
                secondary: Text('+ ${formatFc(group.options[i].priceDelta.round())}'),
                contentPadding: EdgeInsets.zero,
                controlAffinity: ListTileControlAffinity.leading,
                activeColor: scheme.primary,
              )
          else
            RadioGroup<int>(
              groupValue: chosen.isEmpty ? -1 : chosen.first,
              onChanged: (v) {
                HapticFeedback.selectionClick();
                setState(() {
                  chosen.clear();
                  if (v != null) chosen.add(v);
                });
              },
              child: Column(
                children: [
                  for (var i = 0; i < group.options.length; i++)
                    RadioListTile<int>(
                      key: Key('option-${group.id ?? g}-$i'),
                      value: i,
                      toggleable: !required,
                      title: Text(group.options[i].name),
                      secondary: Text('+ ${formatFc(group.options[i].priceDelta.round())}'),
                      contentPadding: EdgeInsets.zero,
                      controlAffinity: ListTileControlAffinity.leading,
                      activeColor: scheme.primary,
                    ),
                ],
              ),
            ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final blocked = _blocked;
    final total = _unitPrice * _quantity;
    final hasPhoto = _item.image.trim().isNotEmpty;

    return Material(
      key: const Key('options-sheet'),
      color: scheme.surface,
      clipBehavior: Clip.antiAlias,
      borderRadius: const BorderRadius.vertical(top: Radius.circular(TastyRadii.xxl)),
      child: Column(
        children: [
          Expanded(
            child: ListView(
              controller: widget.scrollController,
              padding: EdgeInsets.zero,
              children: [
                Stack(
                  children: [
                    if (hasPhoto)
                      SizedBox(
                        height: 200,
                        width: double.infinity,
                        child: TastyFoodImage(path: _item.image, logoAsset: widget.restaurant.logoAsset, fit: BoxFit.cover),
                      )
                    else
                      const SizedBox(height: 28),
                    Positioned(
                      top: 8,
                      left: 0,
                      right: 0,
                      child: Center(
                        child: Container(
                          width: 40,
                          height: 4,
                          decoration: BoxDecoration(
                            color: hasPhoto ? Colors.white.withValues(alpha: 0.85) : scheme.outlineVariant,
                            borderRadius: TastyRadii.fullRadius,
                          ),
                        ),
                      ),
                    ),
                  ],
                ),
                Padding(
                  padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackMd, TastySpacing.marginPage, TastySpacing.stackLg),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Expanded(child: Text(_item.name, style: text.titleLarge)),
                          const SizedBox(width: 8),
                          Text(
                            formatFc(_item.price.round()),
                            style: text.titleMedium?.copyWith(color: scheme.primary, fontWeight: FontWeight.w700),
                          ),
                        ],
                      ),
                      if (_item.description.isNotEmpty) ...[
                        const SizedBox(height: 6),
                        Text(_item.description, style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant)),
                      ],
                      DishDetails(item: _item),
                      for (var g = 0; g < _item.modifiers.length; g++) _group(g, scheme, text),
                    ],
                  ),
                ),
              ],
            ),
          ),
          // The bar stays put while the options scroll.
          Container(
            padding: EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              TastySpacing.stackSm,
              TastySpacing.marginPage,
              TastySpacing.stackSm + MediaQuery.viewPaddingOf(context).bottom,
            ),
            decoration: BoxDecoration(color: scheme.surfaceContainerLowest, boxShadow: TastyShadows.sheet),
            child: Row(
              children: [
                Container(
                  decoration: BoxDecoration(color: scheme.surfaceContainerLow, borderRadius: TastyRadii.fullRadius),
                  child: Row(
                    children: [
                      IconButton(
                        key: const Key('options-less'),
                        tooltip: tr('One less'),
                        icon: const Icon(Icons.remove),
                        onPressed: _quantity > 1
                            ? () {
                                HapticFeedback.selectionClick();
                                setState(() => _quantity--);
                              }
                            : null,
                      ),
                      Text('$_quantity', key: const Key('options-quantity'), style: text.titleMedium),
                      IconButton(
                        key: const Key('options-more'),
                        tooltip: tr('One more'),
                        icon: const Icon(Icons.add),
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
                    key: const Key('options-add'),
                    onPressed: blocked != null ? null : _add,
                    style: FilledButton.styleFrom(
                      backgroundColor: scheme.primary,
                      foregroundColor: scheme.onPrimary,
                      minimumSize: const Size.fromHeight(52),
                    ),
                    child: Text(
                      blocked ??
                          (_editing
                              ? tr('Update bag  ·  {amount}', {'amount': formatFc(total.round())})
                              : tr('Add to bag  ·  {amount}', {'amount': formatFc(total.round())})),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: text.titleSmall?.copyWith(
                        color: blocked == null ? scheme.onPrimary : null,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
