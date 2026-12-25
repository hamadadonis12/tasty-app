import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../features/catalogue/branch_state_label.dart';
import '../../features/catalogue/catalogue_assembler.dart';
import '../../widgets/basket_guard.dart';
import '../../widgets/dish_details.dart';
import '../../widgets/dish_photo.dart';
import 'package:flutter/services.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart'
    show GlassIconButton;

import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../../l10n/tr.dart';
import '../../widgets/tasty_food_image.dart';
import 'cart_screen.dart' show addAlsoLike;

/// A dish's options, as a bottom sheet over the menu (HungerStation plan
/// O1): draggable, 92% of the screen, dragged down to close. The menu stays
/// visible behind it.
///
/// [editLine] opens a line already in the bag with its choices filled in
/// (plan O6: the bag's Edit opens this sheet). [allowScheduling] lets a closed restaurant's dishes go in the
/// bag for an order later (plan R7). [preselected] starts a new line on
/// choices made before ("Your usual" whose options changed since).
Future<void> showOptionsSheet(
  BuildContext context, {
  required MenuItem item,
  Restaurant? restaurant,
  String? restaurantName,
  CartItem? editLine,
  bool allowScheduling = false,
  List<String> preselected = const [],
}) {
  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: false, // its handle sits over the photo
    isScrollControlled: true,
    useSafeArea: true,
    backgroundColor: Colors.transparent,
    // The sheet's own height handles the drag (below).
    enableDrag: false,
    builder: (sheetContext) => _DragToClose(
      child: DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.92,
        minChildSize: 0.4,
        maxChildSize: 0.92,
        builder: (context, scroll) => CustomizeOrderScreen(
          item: item,
          restaurant: restaurant,
          restaurantName: restaurantName ?? restaurant?.name,
          editLine: editLine,
          allowScheduling: allowScheduling,
          preselected: preselected,
          sheetScrollController: scroll,
        ),
      ),
    ),
  );
}

/// The least a group needs: its minimum, and at least one when required.
int choicesNeeded(ModifierGroup g) => g.required && g.minSelect < 1 ? 1 : g.minSelect;

/// A required group with no real choice in it: as many options as it needs.
/// Chosen for the customer (plan O3).
bool isOnlyChoice(ModifierGroup g) => choicesNeeded(g) > 0 && g.options.length == choicesNeeded(g);

/// Whether a dish must open its options before it can go in the bag (plan
/// R1): a required group with a real choice in it. Optional extras do not
/// stop the "+".
bool needsOptions(MenuItem item) => item.modifiers.any((g) => choicesNeeded(g) > 0 && !isOnlyChoice(g));

/// Closes the sheet once it has been dragged well below where it opened.
class _DragToClose extends StatefulWidget {
  const _DragToClose({required this.child});

  final Widget child;

  @override
  State<_DragToClose> createState() => _DragToCloseState();
}

class _DragToCloseState extends State<_DragToClose> {
  bool _closing = false;

  @override
  Widget build(BuildContext context) {
    return NotificationListener<DraggableScrollableNotification>(
      onNotification: (n) {
        // Dragged back up after "Keep choosing": it may close again later.
        if (n.extent >= 0.6) _closing = false;
        if (!_closing && n.extent < 0.6) {
          _closing = true;
          Navigator.of(context).maybePop();
        }
        return false;
      },
      child: widget.child,
    );
  }
}

/// `customize_your_order`: a dish's photo, words, option groups, quantity
/// and the Add button (plan §2.3).
///
/// Shown as a sheet by [showOptionsSheet], or as a page of its own.
class CustomizeOrderScreen extends StatefulWidget {
  const CustomizeOrderScreen({
    super.key,
    required this.item,
    this.restaurantName,
    this.restaurant,
    this.editLine,
    this.allowScheduling = false,
    this.preselected = const [],
    this.sheetScrollController,
  });
  final MenuItem item;
  final String? restaurantName;

  /// A line already in the bag, opened to change its options (TL-051): the
  /// screen starts on its choices and quantity, and replaces it.
  final CartItem? editLine;

  /// Where the item comes from: one basket holds one restaurant, and a
  /// closed restaurant cannot be ordered from (audit CA-08)...
  final Restaurant? restaurant;

  /// ...unless the customer is ordering for later (plan R7): checkout then
  /// asks for the time.
  final bool allowScheduling;

  /// Options chosen before, for a new line ("Your usual" whose options
  /// changed since): the ones still on the dish start ticked.
  final List<String> preselected;

  /// Set when shown as a sheet: the sheet's drag follows this list.
  final ScrollController? sheetScrollController;

  @override
  State<CustomizeOrderScreen> createState() => _CustomizeOrderScreenState();
}

class _CustomizeOrderScreenState extends State<CustomizeOrderScreen> {
  late final MenuItem _item;
  // One set of selected option indices per modifier group. Single-select groups
  // hold exactly one index; multi-select groups hold zero or more.
  late final List<Set<int>> _selections;
  late final List<GlobalKey> _groupKeys;
  int _quantity = 1;

  /// Add was tapped with a choice missing: every group still missing one
  /// says so (plan O2).
  bool _attempted = false;

  /// The group flashed after Add found it missing a choice, for a moment.
  int? _flashing;

  /// The full multi-choice group whose "Up to 3" turns orange for a second
  /// after a greyed option is tapped (plan O4).
  int? _capFlash;

  Timer? _flashTimer;
  Timer? _capTimer;

  bool get _asSheet => widget.sheetScrollController != null;

  /// Why this cannot go in the basket at all right now, or null (audit
  /// CA-08). A missing choice is not one of these: Add stays tappable and
  /// shows the customer what is missing (plan O2).
  String? get _blockedReason {
    // Not served at this hour is not sold out (customer app audit P0 item
    // 3): it says when it is available.
    if (!_item.available) {
      final from = _item.availableFrom;
      return from != null ? CatalogueAssembler.availableFromNote(from) : tr('Sold out');
    }
    // One state, worded as everywhere else (P0 item 1). Busy still takes
    // orders, so it never reads "Closed now".
    final r = widget.restaurant;
    if (r != null && !r.canOrder && !widget.allowScheduling) return BranchStateText.short(r.status) ?? tr('Closed now');
    return null;
  }

  /// The first group still short of its minimum (audit CA-15), or null.
  int? get _firstMissing {
    for (var g = 0; g < _item.modifiers.length; g++) {
      if (_selections[g].length < minimumOf(_item.modifiers[g])) return g;
    }
    return null;
  }

  static int minimumOf(ModifierGroup g) => choicesNeeded(g);

  /// One restaurant per basket (audit CA-08). Asks before replacing a basket
  /// from somewhere else; true when the item may be added.
  Future<bool> _bindCartToRestaurant() async {
    final r = widget.restaurant;
    if (r == null) return true;
    return bindBasketTo(context, r);
  }

  @override
  void initState() {
    super.initState();
    _item = widget.item;
    // A group starts empty, required or not (TL-054, audit CA-15): a
    // required choice that started on its first option ("Medium rare") was
    // easy to add without noticing. The one exception is a required group
    // with no real choice in it - as many options as it needs - which is
    // chosen and shown ticked (plan O3).
    final chosen = widget.editLine?.modifierIds.toSet() ?? widget.preselected.toSet();
    _selections = [
      for (final g in _item.modifiers)
        {
          for (var i = 0; i < g.options.length; i++)
            if (g.options[i].id != null && chosen.contains(g.options[i].id)) i,
        },
    ];
    for (var g = 0; g < _item.modifiers.length; g++) {
      final group = _item.modifiers[g];
      if (_selections[g].isEmpty && isOnlyChoice(group)) {
        _selections[g].addAll(List.generate(group.options.length, (i) => i));
      }
    }
    _groupKeys = List.generate(_item.modifiers.length, (_) => GlobalKey());
    _quantity = widget.editLine?.quantity ?? 1;
    _notes = TextEditingController(text: widget.editLine?.noteText ?? '');
    _initialSelections = [for (final s in _selections) {...s}];
    _initialQuantity = _quantity;
    _initialNote = _notes.text;
  }

  /// What the sheet opened with, to tell whether the customer changed
  /// anything before closing it (staging QA R13).
  late final List<Set<int>> _initialSelections;
  late final int _initialQuantity;
  late final String _initialNote;

  /// The customer chose, counted or wrote something since the sheet opened.
  bool get _changed {
    if (_quantity != _initialQuantity || _notes.text.trim() != _initialNote.trim()) return true;
    for (var g = 0; g < _selections.length; g++) {
      final a = _selections[g];
      final b = _initialSelections[g];
      if (a.length != b.length || !a.containsAll(b)) return true;
    }
    return false;
  }

  /// Back, the close button or a drag down (staging QA R13): choices made
  /// are not thrown away without asking.
  Future<void> _requestClose() async {
    final navigator = Navigator.of(context);
    if (!navigator.canPop()) return;
    if (!_changed) {
      navigator.pop();
      return;
    }
    final discard = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        key: const Key('options-discard-dialog'),
        title: Text(tr('Discard your choices?')),
        content: Text(tr('The options you picked for {dish} will not be added to your bag.', {'dish': _item.name})),
        actions: [
          TextButton(
            key: const Key('options-keep-choosing'),
            onPressed: () => Navigator.pop(ctx, false),
            child: Text(tr('Keep choosing')),
          ),
          FilledButton(
            key: const Key('options-discard'),
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(tr('Discard')),
          ),
        ],
      ),
    );
    if (discard == true && mounted) navigator.pop();
  }

  /// "Anything the kitchen should know?" (plan O5): sent as the line's notes.
  late final TextEditingController _notes;

  /// The most a note may say. The API takes 255; a kitchen ticket reads
  /// better short.
  static const maxNoteLength = 140;

  @override
  void dispose() {
    _flashTimer?.cancel();
    _capTimer?.cancel();
    _notes.dispose();
    super.dispose();
  }

  bool get _editing => widget.editLine != null;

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

  /// The chosen options, short: "Well done, Extra cheese, Bacon" (TL-051).
  /// It used to repeat every question: "How would you like it cooked?: ...".
  String _selectedSummary() {
    if (_item.modifiers.isEmpty) return '';
    final names = <String>[];
    for (var g = 0; g < _item.modifiers.length; g++) {
      for (final i in _selections[g]) {
        names.add(_item.modifiers[g].options[i].name);
      }
    }
    return names.join(', ');
  }

  String _deltaLabel(double d) =>
      '+ ${formatFc(d.round())}';

  String _groupHint(ModifierGroup g) {
    if (!g.multiSelect) return minimumOf(g) > 0 ? tr('Select 1 option') : tr('Up to 1 option');
    if (minimumOf(g) > 1) return tr('Choose at least {min}', {'min': minimumOf(g)});
    if (g.maxSelect != null) return tr('Choose up to {maxSelect}', {'maxSelect': g.maxSelect});
    return tr('Add as many as you like');
  }

  bool get _reduceMotion => MediaQuery.disableAnimationsOf(context);

  /// Add found a choice missing (plan O2): scroll to the first such group,
  /// flash it once, buzz, and say what is missing. Nothing is added.
  Future<void> _showMissing(int group) async {
    HapticFeedback.heavyImpact();
    setState(() {
      _attempted = true;
      _flashing = group;
    });
    _flashTimer?.cancel();
    _flashTimer = Timer(const Duration(milliseconds: 900), () {
      if (mounted) setState(() => _flashing = null);
    });
    final target = _groupKeys[group].currentContext;
    if (target != null) {
      await Scrollable.ensureVisible(
        target,
        alignment: 0.1,
        duration: _reduceMotion ? Duration.zero : TastyMotion.durationMd,
        curve: TastyMotion.standard,
      );
    }
  }

  /// A greyed option in a full group was tapped (plan O4): its "Up to 3"
  /// turns orange for a second.
  void _showCap(int group) {
    HapticFeedback.selectionClick();
    setState(() => _capFlash = group);
    _capTimer?.cancel();
    _capTimer = Timer(const Duration(seconds: 1), () {
      if (mounted) setState(() => _capFlash = null);
    });
  }

  Future<void> _add() async {
    final missing = _firstMissing;
    if (missing != null) {
      await _showMissing(missing);
      return;
    }
    HapticFeedback.mediumImpact();
    if (!_editing && !await _bindCartToRestaurant()) return;
    if (!mounted) return;
    final line = CartItem(
      id: _item.id,
      // The backend's ids, carried from the menu this item was opened from.
      // What the order is placed against.
      menuItemId: _item.id,
      modifierIds: _selectedModifierIds(),
      assetKey: _item.assetKey,
      name: _item.name,
      price: _unitPrice,
      image: _item.image,
      modifier: _selectedSummary().isEmpty ? null : _selectedSummary(),
      quantity: _quantity,
      notes: _notes.text.trim().isEmpty ? null : _notes.text.trim(),
    );
    if (_editing) {
      CartController.instance.replace(widget.editLine!, line);
    } else {
      CartController.instance.add(line);
    }
    // Added: nothing to discard, so straight out (pop, not maybePop, which
    // would ask). Not when this screen is the only page there is.
    final navigator = Navigator.of(context);
    if (navigator.canPop()) navigator.pop();
  }

  /// The quick choices whose every option is still on the dish, with their
  /// option names.
  List<({Set<String> ids, List<String> names, int? orderCount})> get _quickChoices {
    final names = <String, String>{};
    for (final g in _item.modifiers) {
      for (final o in g.options) {
        if (o.id != null) names[o.id!] = o.name;
      }
    }
    return [
      for (final c in _item.quickChoices)
        if (c.modifierIds.every(names.containsKey))
          (ids: c.modifierIds.toSet(), names: [for (final id in c.modifierIds) names[id]!], orderCount: c.orderCount),
    ];
  }

  void _applyQuickChoice(Set<String> ids) {
    setState(() {
      for (var g = 0; g < _item.modifiers.length; g++) {
        final group = _item.modifiers[g];
        final picked = {
          for (var i = 0; i < group.options.length; i++)
            if (group.options[i].id != null && ids.contains(group.options[i].id)) i,
        };
        // None of this group's options in the choice: an optional group is
        // left empty, a required one keeps what was chosen.
        if (picked.isEmpty) {
          if (minimumOf(group) == 0) _selections[g].clear();
          continue;
        }
        _selections[g]
          ..clear()
          ..addAll(group.multiSelect ? picked : {picked.first});
      }
    });
  }

  /// "Often ordered with" (design benchmark, Dec 2026): up to three dishes
  /// from this restaurant's menu that customers put in the same orders as
  /// this one most often, from the server. Available ones only.
  List<MenuItem> get _oftenWith {
    final r = widget.restaurant;
    if (r == null || widget.editLine != null) return const [];
    final byId = {for (final m in r.menu) m.id: m};
    return [
      for (final id in _item.oftenWith)
        if (byId[id] case final m? when m.available && m.id != _item.id) m,
    ];
  }

  final Set<String> _addedWith = {};

  Widget _buildOftenWith(TextTheme text, ColorScheme scheme, List<MenuItem> items) {
    return Padding(
      key: const Key('options-often-with'),
      padding: const EdgeInsets.only(top: TastySpacing.stackLg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('Often ordered with'), style: text.titleMedium),
          const SizedBox(height: TastySpacing.stackSm),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              for (final m in items)
                Expanded(
                  child: Padding(
                    padding: const EdgeInsetsDirectional.only(end: TastySpacing.stackSm),
                    child: Semantics(
                      button: true,
                      label: tr('Add {item}, {price}', {'item': m.name, 'price': formatFc(m.price.round())}),
                      excludeSemantics: true,
                      child: InkWell(
                        key: Key('options-often-with-${m.id}'),
                        borderRadius: TastyRadii.mdRadius,
                        onTap: () async {
                          final r = widget.restaurant;
                          if (r == null) return;
                          await addAlsoLike(context, r, m);
                          if (mounted) setState(() => _addedWith.add(m.id));
                        },
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            AspectRatio(
                              aspectRatio: 4 / 3,
                              child: Stack(
                                fit: StackFit.expand,
                                children: [
                                  TastyFoodImage(path: m.image, fit: BoxFit.cover, borderRadius: TastyRadii.mdRadius),
                                  PositionedDirectional(
                                    end: 4,
                                    bottom: 4,
                                    child: Container(
                                      width: 26,
                                      height: 26,
                                      decoration: BoxDecoration(
                                        color: scheme.surfaceContainerLowest,
                                        shape: BoxShape.circle,
                                        border: Border.all(color: scheme.outlineVariant),
                                      ),
                                      child: Icon(
                                        _addedWith.contains(m.id) ? Icons.check : Icons.add,
                                        size: 16,
                                        color: scheme.onSurface,
                                      ),
                                    ),
                                  ),
                                ],
                              ),
                            ),
                            const SizedBox(height: 4),
                            Text(m.name, maxLines: 1, overflow: TextOverflow.ellipsis, style: text.labelMedium),
                            Text(formatFc(m.price.round()), style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant)),
                          ],
                        ),
                      ),
                    ),
                  ),
                ),
              for (var i = items.length; i < 3; i++) const Expanded(child: SizedBox.shrink()),
            ],
          ),
        ],
      ),
    );
  }

  Widget _buildQuickChoices(TextTheme text, ColorScheme scheme) {
    final chosen = _selectedModifierIds().toSet();
    return Padding(
      padding: const EdgeInsets.only(top: TastySpacing.stackLg),
      child: Column(
        key: const Key('options-quick-choices'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('Quick choices'), style: text.titleSmall),
          const SizedBox(height: 4),
          Text(tr('What people order most with this dish.'), style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
          const SizedBox(height: 12),
          SizedBox(
            height: 96,
            child: ListView.separated(
              scrollDirection: Axis.horizontal,
              itemCount: _quickChoices.length,
              separatorBuilder: (_, _) => const SizedBox(width: 10),
              itemBuilder: (context, i) {
                final c = _quickChoices[i];
                final on = chosen.length == c.ids.length && chosen.containsAll(c.ids);
                return SizedBox(
                  width: 190,
                  child: Material(
                    color: on ? scheme.primary.withValues(alpha: 0.10) : scheme.surfaceContainerLowest,
                    shape: RoundedRectangleBorder(
                      borderRadius: TastyRadii.cardRadius,
                      side: BorderSide(color: on ? scheme.primary : scheme.outlineVariant, width: on ? 1.5 : 1),
                    ),
                    child: InkWell(
                      key: Key('options-quick-choice-$i'),
                      borderRadius: TastyRadii.cardRadius,
                      onTap: () => _applyQuickChoice(c.ids),
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(
                              children: [
                                if (c.orderCount != null) ...[
                                  Icon(Icons.trending_up_rounded, size: 14, color: scheme.tertiary),
                                  const SizedBox(width: 4),
                                  Expanded(
                                    child: Text(
                                      orderCountLabel(c.orderCount!),
                                      overflow: TextOverflow.ellipsis,
                                      style: text.labelSmall?.copyWith(fontWeight: FontWeight.w700),
                                    ),
                                  ),
                                ] else
                                  const Spacer(),
                                Icon(
                                  on ? Icons.check_circle_rounded : Icons.radio_button_unchecked,
                                  size: 18,
                                  color: on ? scheme.primary : scheme.outlineVariant,
                                ),
                              ],
                            ),
                            const SizedBox(height: 8),
                            Text(
                              c.names.join(', '),
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                              style: text.bodySmall,
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                );
              },
            ),
          ),
        ],
      ),
    );
  }

  /// Builds one modifier group: a header + hint + either radio rows
  /// (single-select) or checkbox rows (multi-select, with optional cap).
  Widget _buildModifierGroup(int g, TextTheme text, ColorScheme scheme) {
    final grp = _item.modifiers[g];
    final sel = _selections[g];
    // Required whenever a choice must be made, single or multiple (CA-15).
    final isRequired = minimumOf(grp) > 0;
    final missing = sel.length < minimumOf(grp);
    final atCap = grp.maxSelect != null && sel.length >= grp.maxSelect!;
    final flashing = _flashing == g;
    final capFlash = _capFlash == g;
    final duration = _reduceMotion ? Duration.zero : TastyMotion.durationSm;
    return AnimatedContainer(
      key: _groupKeys[g],
      duration: duration,
      margin: const EdgeInsets.only(top: TastySpacing.stackLg),
      padding: const EdgeInsets.all(8),
      decoration: BoxDecoration(
        color: flashing ? scheme.primary.withValues(alpha: 0.14) : Colors.transparent,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(
          color: flashing || (_attempted && missing) ? scheme.primary : Colors.transparent,
          width: 1.5,
        ),
      ),
      // The option rows' own surface, over the flash colour.
      child: Material(
        type: MaterialType.transparency,
        child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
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
          AnimatedDefaultTextStyle(
            duration: duration,
            style: (text.labelMedium ?? const TextStyle()).copyWith(
              color: capFlash ? scheme.primary : scheme.onSurfaceVariant,
              fontWeight: capFlash ? FontWeight.w800 : null,
            ),
            child: Text(_groupHint(grp), key: Key('group-hint-$g')),
          ),
          if (_attempted && missing)
            Padding(
              padding: const EdgeInsets.only(top: 2),
              child: Semantics(
                liveRegion: true,
                child: Text(
                  // Under the group's own heading, which is often a
                  // question ("How would you like it cooked?"): "Please
                  // choose How would you like it cooked?" read oddly (R13).
                  minimumOf(grp) > 1
                      ? tr('Choose at least {min} to continue', {'min': minimumOf(grp)})
                      : tr('Choose one to continue'),
                  key: Key('group-missing-$g'),
                  style: text.labelMedium?.copyWith(color: scheme.error, fontWeight: FontWeight.w700),
                ),
              ),
            ),
          const SizedBox(height: 8),
          if (grp.multiSelect)
            for (var i = 0; i < grp.options.length; i++)
              _option(
                // Unchecked options grey out once the group is full; a tap on
                // one says why instead of doing nothing (plan O4).
                greyed: !sel.contains(i) && atCap,
                onGreyedTap: () => _showCap(g),
                child: CheckboxListTile(
                  value: sel.contains(i),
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
                ),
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
        ],
      ),
      ),
    );
  }

  /// An option row; a greyed one still answers a tap, with [onGreyedTap].
  Widget _option({required bool greyed, required VoidCallback onGreyedTap, required Widget child}) {
    if (!greyed) return child;
    return GestureDetector(
      behavior: HitTestBehavior.opaque,
      onTap: onGreyedTap,
      child: child,
    );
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
        // A dark disc behind a white arrow, so it shows on a white photo in
        // either theme (TL-028); the glass alone vanished on light pictures.
        child: DecoratedBox(
          decoration: BoxDecoration(
            color: Colors.black.withValues(alpha: 0.45),
            shape: BoxShape.circle,
          ),
          child: GlassIconButton(
            icon: Icon(icon, size: 20, color: Colors.white),
            onPressed: onPressed,
            size: 40,
          ),
        ),
      ),
    );
  }

  /// The name, price, words, details and option groups.
  List<Widget> _content(TextTheme text, ColorScheme scheme) => [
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
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  Text(
                    formatFc(_item.price.round()),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: text.headlineSmall?.copyWith(
                      color: scheme.onSurface,
                    ),
                  ),
                  // The price before the discount, crossed out.
                  if (_item.hasWasPrice)
                    Text(
                      formatFc(_item.wasPrice!.round()),
                      key: const Key('options-was-price'),
                      maxLines: 1,
                      semanticsLabel: tr('Was {price}', {'price': formatFc(_item.wasPrice!.round())}),
                      style: text.bodyMedium?.copyWith(
                        color: scheme.onSurfaceVariant,
                        decoration: TextDecoration.lineThrough,
                      ),
                    ),
                ],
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
        // Serving times, allergens, dietary marks and extra
        // photos (audit G-125).
        DishDetails(item: _item),
        if (_item.modifiers.isEmpty) ...[
          const SizedBox(height: TastySpacing.sectionGap),
          Container(
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLow,
              borderRadius: TastyRadii.cardRadius,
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
        // The option sets customers chose most (Home 2027): one tap
        // picks them all, and the groups below can still be changed.
        if (_quickChoices.isNotEmpty) _buildQuickChoices(text, scheme),
        for (var g = 0; g < _item.modifiers.length; g++)
          _buildModifierGroup(g, text, scheme),
        if (_oftenWith case final with_ when with_.isNotEmpty) _buildOftenWith(text, scheme, with_),
        // A note for the kitchen (plan O5), sent with this line.
        Padding(
          padding: const EdgeInsets.only(top: TastySpacing.stackLg),
          child: TextField(
            key: const Key('options-notes'),
            controller: _notes,
            maxLength: maxNoteLength,
            maxLines: 3,
            minLines: 1,
            textCapitalization: TextCapitalization.sentences,
            textInputAction: TextInputAction.done,
            decoration: InputDecoration(
              labelText: tr('Anything the kitchen should know?'),
              hintText: tr('For example: no onions, sauce on the side'),
            ),
          ),
        ),
      ];

  /// The quantity stepper and the Add button, pinned at the bottom.
  Widget _addBar(TextTheme text, ColorScheme scheme, double total) {
    final blocked = _blockedReason;
    return Container(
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
                    tooltip: tr('One fewer'),
                    onPressed: _quantity > 1
                        ? () {
                            HapticFeedback.selectionClick();
                            setState(() => _quantity--);
                          }
                        : null,
                  ),
                  AnimatedSwitcher(
                    duration: _reduceMotion ? Duration.zero : TastyMotion.durationSm,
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
                    tooltip: tr('One more'),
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
                // Always tappable while the dish can be ordered (plan O2): a
                // missing choice is shown, not hidden behind a grey button.
                onPressed: blocked != null ? null : _add,
                // Brand orange with black ink in both themes (TL-028):
                // dark mode's container colour was a deep brown.
                style: FilledButton.styleFrom(
                  backgroundColor: scheme.primary,
                  foregroundColor: scheme.onPrimary,
                  minimumSize: const Size(0, 48),
                  padding: const EdgeInsets.symmetric(vertical: 14),
                ),
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Flexible(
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
                  ],
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    // Never popped by the system on its own: back asks first when choices
    // were made (staging QA R13). Adding pops directly.
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) _requestClose();
      },
      child: _body(context),
    );
  }

  Widget _body(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final total = _unitPrice * _quantity;
    final logoAsset = widget.restaurant?.logoAsset;
    // No photo: a short header with the logo, so the dish's name is not
    // pushed half way down the screen by a grey box (UI audit).
    final hasPhoto = _item.image.trim().isNotEmpty;

    // Bottom padding must clear the sticky Add bar + the device's bottom nav
    // inset, or the last option hides behind it.
    final contentPadding = EdgeInsets.fromLTRB(
      TastySpacing.marginPage,
      TastySpacing.stackLg,
      TastySpacing.marginPage,
      150 + MediaQuery.viewPaddingOf(context).bottom,
    );

    if (_asSheet) {
      return Material(
        key: const Key('options-sheet'),
        color: scheme.surface,
        clipBehavior: Clip.antiAlias,
        shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.vertical(top: Radius.circular(TastyRadii.xl)),
        ),
        child: Stack(
          children: [
            CustomScrollView(
              controller: widget.sheetScrollController,
              slivers: [
                SliverToBoxAdapter(
                  child: SizedBox(
                    height: hasPhoto ? 220 : 120,
                    child: Stack(
                      fit: StackFit.expand,
                      children: [
                        DishPhoto(path: _item.image, logoAsset: logoAsset),
                        // The drag handle, over the photo.
                        Align(
                          alignment: Alignment.topCenter,
                          child: Container(
                            margin: const EdgeInsets.only(top: 10),
                            width: 40,
                            height: 4,
                            decoration: BoxDecoration(
                              color: Colors.white.withValues(alpha: 0.85),
                              borderRadius: TastyRadii.fullRadius,
                            ),
                          ),
                        ),
                        Positioned(
                          top: 4,
                          right: 4,
                          child: _circleButton(Icons.close, () {
                            Navigator.of(context).maybePop();
                          }, label: tr('Close')),
                        ),
                      ],
                    ),
                  ),
                ),
                SliverPadding(
                  padding: contentPadding,
                  sliver: SliverList(delegate: SliverChildListDelegate(_content(text, scheme))),
                ),
              ],
            ),
            Positioned(left: 0, right: 0, bottom: 0, child: _addBar(text, scheme, total)),
          ],
        ),
      );
    }

    return Scaffold(
      backgroundColor: scheme.surface,
      body: Stack(
        children: [
          CustomScrollView(
            slivers: [
              SliverAppBar(
                pinned: true,
                expandedHeight: hasPhoto ? 320 : 150,
                backgroundColor: scheme.surface,
                surfaceTintColor: Colors.transparent,
                leadingWidth: 56,
                leading: _circleButton(Icons.arrow_back, () {
                  Navigator.of(context).maybePop();
                }, label: tr('Back')),
                // No heart here: dishes cannot be saved, and a button that
                // only vibrated said otherwise (audit CA-40).
                actions: const [SizedBox(width: TastySpacing.stackMd)],
                flexibleSpace: FlexibleSpaceBar(
                  background: DishPhoto(path: _item.image, logoAsset: logoAsset),
                ),
              ),
              SliverPadding(
                padding: contentPadding,
                sliver: SliverList(delegate: SliverChildListDelegate(_content(text, scheme))),
              ),
            ],
          ),
          // Sticky add-to-cart bar
          Positioned(left: 0, right: 0, bottom: 0, child: _addBar(text, scheme, total)),
        ],
      ),
    );
  }
}

/// "1,000+ orders", with the number grouped the customer's way.
String orderCountLabel(int count) {
  final digits = count.toString();
  final grouped = digits.replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ' ');
  return tr('{count}+ orders', {'count': grouped});
}
