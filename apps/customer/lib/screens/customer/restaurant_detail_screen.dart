import 'dart:async';
import 'dart:math' as math;
import '../../widgets/dish_details.dart';
import '../../widgets/dish_marks.dart';
import '../../features/account/dietary_preferences_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../widgets/add_stepper.dart';
import '../../widgets/bag_bar.dart';
import '../../widgets/dish_photo.dart';
import '../../widgets/offer_label.dart';
import '../../widgets/placeholder_list.dart';
import '../../widgets/restaurant_cover.dart';
import '../../widgets/restaurant_facts.dart';
import '../../widgets/restaurant_row.dart';
import '../../widgets/tasty_brand_logos.dart';
import 'package:flutter/services.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart'
    show GlassIconButton;

import '../../domain/models/branch_status.dart';
import '../../domain/models/catalogue_models.dart';
import '../../domain/models/checkout_models.dart';
import '../../features/catalogue/branch_state_label.dart';
import '../../features/catalogue/catalogue_assembler.dart';
import '../../features/catalogue/search_text.dart';
import '../../features/session/customer_services.dart';
import '../../models/menu_item.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import 'customize_order_screen.dart';
import 'offers_screen.dart' show showDealSheet;
import '../../l10n/tr.dart';
import '../../widgets/sheet_header.dart';
import '../../services/analytics.dart';

/// `restaurant_detail` — parallax hero → sticky tab bar (Menu / Reviews /
/// Info) → menu list / reviews list / info panel → sticky bottom bag pill.
/// The Reviews tab is there only once [RestaurantDetailScreen.reviewsMinimum]
/// customers have rated (plan R6).
///
/// Driven by a passed-in [Restaurant] so every search / category / home
/// tap shows the actual restaurant the customer picked.
class RestaurantDetailScreen extends StatefulWidget {
  const RestaurantDetailScreen({super.key, required this.restaurant, this.openItemId});
  final Restaurant restaurant;

  /// A dish to open as soon as the menu is in (a promoted banner for that
  /// dish); null to just show the menu.
  final String? openItemId;

  /// Fewer ratings than this and there is no Reviews tab (plan R6): an
  /// average of two opinions says little.
  static const int reviewsMinimum = 5;
  @override
  State<RestaurantDetailScreen> createState() => _RestaurantDetailScreenState();
}

class _RestaurantDetailScreenState extends State<RestaurantDetailScreen>
    with TickerProviderStateMixin {
  late Restaurant _r = widget.restaurant;

  /// One tab per entry of [_tabIds]; made again when the Reviews tab comes
  /// or goes ([_syncTabs]).
  late TabController _tabs = TabController(length: _tabIds.length, vsync: this, initialIndex: _tabIds.indexOf(_tab))
    ..addListener(_onTabController);

  /// The tabs shown, by id (0 Menu, 1 Reviews, 2 Info): Reviews only once
  /// enough customers have rated (plan R6).
  List<int> get _tabIds => [0, if (_showReviews) 1, 2];

  bool get _showReviews => _r.branchId != null && _r.reviewCount >= RestaurantDetailScreen.reviewsMinimum;

  /// The restaurant's ratings and newest comments (plan R6), read the first
  /// time the Reviews tab opens.
  RestaurantRatings? _ratings;
  bool _ratingsLoading = false;
  bool _ratingsFailed = false;

  /// The one scroll view of the page (HungerStation pass). The tabs used to
  /// be pages of a sideways TabBarView inside a NestedScrollView, the menu
  /// with a scroll controller of its own: switching tab put the header back
  /// on the photo, and the menu page could be drawn squeezed over Info while
  /// the two were out of step. Now each tab is just the content below one
  /// pinned tab bar, in the same list: only the chosen tab is built, at full
  /// width, and the header stays where it was.
  final ScrollController _scroll = ScrollController();

  /// 0 Menu, 1 Reviews, 2 Info: the id of the tab shown, not its place in
  /// the bar (Reviews may be absent).
  int _tab = 0;

  /// Where each tab was left, to come back to it.
  final Map<int, double> _tabOffsets = <int, double>{};

  /// Marks where the tab bar starts in the list.
  final GlobalKey _tabAnchor = GlobalKey();

  /// The list itself, to measure positions against.
  final GlobalKey _listKey = GlobalKey();

  /// The menu, grouped by category, with a key per section so the chips can
  /// follow the scroll and jump to a section.
  int? _groupedFor;
  List<String> _order = const [];
  Map<String, List<MenuItem>> _byCategory = const {};
  List<GlobalKey> _sectionKeys = const [];
  int _active = 0;
  bool _programmaticScroll = false;

  static const double _tabBarHeight = 48;
  static const double _categoryBarHeight = 52;

  /// Whether the branch's menu is still on its way.
  bool _loadingMenu = false;
  bool _menuFailed = false;
  String? _menuFailureMessage;

  /// The branch no longer reaches the customer's address (its menu was
  /// refused for that reason).
  bool _outOfZone = false;

  /// Reads the menu and the branch's state again while the page is open
  /// (customer app audit P0 item 2).
  Timer? _refreshTimer;

  /// The times this closed branch takes orders for later (plan R7), once
  /// read; null until then or when it offers none.
  DeliverySlots? _slots;
  bool _slotsAsked = false;

  /// The customer chose to order for later from a closed branch: dishes can
  /// go in the bag, and checkout asks for the time.
  bool _scheduling = false;

  /// The greyed closed page was set aside to read the menu.
  bool _greyDismissed = false;

  /// Closed, and the restaurant chose the greyed page with a card (owner
  /// request) over the message at the top.
  bool get _greyed =>
      (_status.state == BranchState.closed || _status.state == BranchState.closedToday) && _r.closedLook == 'greyed';

  /// Busy, and the restaurant chose a small badge by its name.
  bool get _busyBadge => _status.state == BranchState.busy && _r.busyLook == 'badge';

  /// Where the menu was last read for: a new delivery point reads it again.
  String? _menuPoint;

  static String _pointKey() {
    final p = CustomerServices.instance.session.deliveryPoint;
    return p == null ? '' : '${p.addressId}|${p.lat}|${p.lng}';
  }

  /// The state shown in the banner, on the tiles and on dish pages.
  BranchStatus get _status => _outOfZone ? BranchStatus.outOfZone : _r.status;

  /// The storefront as dish pages should see it: with the state shown here.
  Restaurant get _shown => _outOfZone ? _r.withStatus(BranchStatus.outOfZone) : _r;

  /// Fetch the menu for this branch from the backend.
  ///
  /// The listing only carries enough to draw a card; the prices, the options
  /// and the availability come from here, for this branch and this location.
  /// A menu read more than a few minutes ago is read again.
  Future<void> _loadMenu({bool force = false}) async {
    final branchId = _r.branchId;

    // A storefront with no branch did not come from the backend, so there is
    // no menu to ask for.
    if (branchId == null) return;

    final catalogue = CustomerServices.instance.catalogue;
    if (!force && _r.menu.isNotEmpty && catalogue.isMenuFresh(branchId)) return;

    // The spinner only when there is nothing to show yet: a menu being read
    // again stays on screen.
    if (_r.menu.isEmpty) setState(() => _loadingMenu = true);

    _menuPoint = _pointKey();
    final loaded = await catalogue.loadMenu(branchId, force: force);

    if (!mounted) return;

    final failure = catalogue.menuFailure(branchId);
    setState(() {
      _loadingMenu = false;
      if (loaded != null && loaded.menu.isNotEmpty) _r = loaded;
      _menuFailed = failure != null;
      _menuFailureMessage = failure?.message;
      _outOfZone = catalogue.isOutOfZone(branchId);
    });
    _loadSlots();
    _openRequestedItem();
  }

  bool _openedRequestedItem = false;

  /// Open the dish a banner pointed at, once, when it is on the menu: its
  /// options sheet, as a tap on it would (plan O1).
  void _openRequestedItem() {
    final wanted = widget.openItemId;
    if (wanted == null || _openedRequestedItem || !mounted) return;
    MenuItem? item;
    for (final candidate in _r.menu) {
      if (candidate.id == wanted) item = candidate;
    }
    if (item == null) return;
    _openedRequestedItem = true;
    showOptionsSheet(context, item: item, restaurant: _shown, allowScheduling: _scheduling);
  }

  /// A branch that cannot take an order now may take one for later (plan
  /// R7): its times are read once, to offer "Schedule for later".
  Future<void> _loadSlots() async {
    final branchId = _r.branchId;
    if (branchId == null || _slotsAsked || _status.canOrder || _outOfZone) return;
    _slotsAsked = true;
    final point = CustomerServices.instance.session.deliveryPoint;
    final result = await CustomerServices.instance.session.ordering.deliverySlots(
      branchId: branchId,
      addressId: point?.addressId,
      lat: point?.addressId == null ? point?.lat : null,
      lng: point?.addressId == null ? point?.lng : null,
    );
    if (!mounted) return;
    final slots = result.valueOrNull;
    if (slots != null && slots.offered) setState(() => _slots = slots);
  }

  /// Pull to refresh: the branch's state and its menu, read again.
  Future<void> _refresh() async {
    final branchId = _r.branchId;
    if (branchId == null) return;
    await Future.wait<void>([
      CustomerServices.instance.session.refreshDiscovery(quiet: true),
      _loadMenu(force: true),
      if (_tab == 1) _loadRatings(force: true),
    ]);
  }

  /// Read the ratings (plan R6). Kept once read; a failure keeps what was
  /// shown and offers to try again.
  Future<void> _loadRatings({bool force = false}) async {
    if (_ratingsLoading || (!force && _ratings != null) || _r.branchId == null) return;
    setState(() {
      _ratingsLoading = true;
      _ratingsFailed = false;
    });
    final result = await CustomerServices.instance.session.discovery.ratings(_r.id);
    if (!mounted) return;
    final loaded = result.valueOrNull;
    setState(() {
      _ratingsLoading = false;
      _ratingsFailed = loaded == null;
      if (loaded != null) _ratings = loaded;
    });
  }

  /// The catalogue changed (the app came back, another screen refreshed):
  /// follow it, so this page never shows an older state than Home.
  void _onCatalogue() {
    if (!mounted) return;
    final branchId = _r.branchId;
    if (branchId == null) return;
    final catalogue = CustomerServices.instance.catalogue;
    final latest = catalogue.byBranchId(branchId);
    final outOfZone = catalogue.isOutOfZone(branchId);
    if (latest == null || latest.menu.isEmpty) {
      if (outOfZone != _outOfZone) setState(() => _outOfZone = outOfZone);
      // The delivery point moved (the address sheet): the menus were let go
      // with it, so this one is read again for the new place - once.
      if (!_loadingMenu && _menuPoint != null && _menuPoint != _pointKey()) _loadMenu(force: true);
      return;
    }
    if (identical(latest, _r) && outOfZone == _outOfZone) return;
    setState(() {
      _r = latest;
      _outOfZone = outOfZone;
    });
  }

  @override
  void initState() {
    super.initState();
    Analytics.instance.track(AnalyticsEvent.viewRestaurant, {
      'restaurant_id': widget.restaurant.id,
      'branch_id': widget.restaurant.branchId,
    });
    // For the "Contains Milk" badges on the dishes (QA Q1).
    DietaryPreferencesStore.instance.load();
    _loadMenu();
    _loadSlots();
    // A menu already in hand: open the banner's dish after the first frame.
    if (widget.openItemId != null) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _openRequestedItem());
    }
    _scroll.addListener(_onScroll);
    CustomerServices.instance.catalogue.addListener(_onCatalogue);
    _refreshTimer = Timer.periodic(const Duration(minutes: 2), (_) {
      if (mounted) _loadMenu(force: true);
    });
    // Re-bind the cart to this restaurant if it's empty (avoids cross-restaurant
    // cart corruption). If the cart already belongs to another restaurant,
    // the customize screen will surface that conflict when adding.
    if (CartController.instance.items.isEmpty) {
      CartController.instance.setRestaurant(
        id: _r.id,
        name: _r.name,
        // The branch is what every database-facing call names, and the asset
        // key is how the bundled artwork is found.
        branchId: _r.branchId,
        assetKey: _r.assetKey,
        branchName: _r.branchName,
      );
    }
  }

  @override
  void dispose() {
    _refreshTimer?.cancel();
    CustomerServices.instance.catalogue.removeListener(_onCatalogue);
    _tabs.removeListener(_onTabController);
    _tabs.dispose();
    _scroll.removeListener(_onScroll);
    _scroll.dispose();
    _searchCtrl.dispose();
    super.dispose();
  }

  // --- Tabs and the one scroll view ------------------------------------------

  /// The height pinned at the top once the photo has collapsed: the status
  /// bar and the app bar.
  double get _collapsedAppBar => MediaQuery.paddingOf(context).top + kToolbarHeight;

  /// The scroll offset at which the tab bar reaches the collapsed app bar,
  /// or null before the first layout.
  double? _pinOffset() {
    final reveal = _revealOffset(_tabAnchor);
    return reveal == null ? null : math.max(0.0, reveal - _collapsedAppBar);
  }

  /// The scroll offset that puts [key]'s top at the top of the list: where
  /// it is now on screen, plus how far the list has scrolled. Content below
  /// the pinned bars moves one for one with the scroll, so this holds
  /// whether the photo is open or collapsed.
  double? _revealOffset(GlobalKey key) {
    final object = key.currentContext?.findRenderObject();
    final list = _listKey.currentContext?.findRenderObject();
    if (object is! RenderBox || list is! RenderBox || !object.attached || !list.attached) return null;
    if (!_scroll.hasClients) return null;
    return _scroll.offset + object.localToGlobal(Offset.zero, ancestor: list).dy;
  }

  void _onTabController() {
    if (_tabs.indexIsChanging) return;
    final ids = _tabIds;
    if (_tabs.index < ids.length) _selectTab(ids[_tabs.index]);
  }

  /// A new tab bar when the Reviews tab comes or goes (the rating count
  /// changed on a refresh); the page stays on its tab, or goes back to the
  /// menu if that was Reviews.
  void _syncTabs() {
    final ids = _tabIds;
    if (_tabs.length == ids.length) return;
    if (!ids.contains(_tab)) _tab = 0;
    final old = _tabs..removeListener(_onTabController);
    _tabs = TabController(length: ids.length, vsync: this, initialIndex: ids.indexOf(_tab))..addListener(_onTabController);
    WidgetsBinding.instance.addPostFrameCallback((_) => old.dispose());
  }

  /// Show one tab's content. The photo stays collapsed if it was: a page
  /// scrolled down stays scrolled down, at the start of the new tab (or
  /// where that tab was left), with the tab bar still pinned.
  void _selectTab(int index) {
    if (index == _tab) return;
    HapticFeedback.selectionClick();
    final offset = _scroll.hasClients ? _scroll.offset : 0.0;
    final pin = _pinOffset();
    _tabOffsets[_tab] = offset;
    setState(() => _tab = index);
    final place = _tabIds.indexOf(index);
    if (place >= 0 && _tabs.index != place) _tabs.animateTo(place);
    if (index == 1) _loadRatings();

    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || !_scroll.hasClients || pin == null) return;
      final position = _scroll.position;
      if (offset < pin) {
        // The header was showing: it stays exactly as it was.
        _scroll.jumpTo(math.min(offset, position.maxScrollExtent));
        return;
      }
      final saved = _tabOffsets[index];
      final target = saved != null && saved >= pin ? saved : pin;
      _scroll.jumpTo(target.clamp(0.0, position.maxScrollExtent).toDouble());
      _onScroll();
    });
  }

  // --- Search inside the menu (plan R3) --------------------------------------

  /// The search field is open over the menu.
  bool _searching = false;
  String _menuQuery = '';
  final TextEditingController _searchCtrl = TextEditingController();

  void _openSearch() {
    HapticFeedback.selectionClick();
    if (_tab != 0) _selectTab(0);
    setState(() => _searching = true);
    // The field pinned under the tabs, the photo folded away.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final pin = _pinOffset();
      if (!mounted || !_scroll.hasClients || pin == null || _scroll.offset >= pin) return;
      _scroll.jumpTo(pin.clamp(0.0, _scroll.position.maxScrollExtent).toDouble());
    });
  }

  void _closeSearch() {
    HapticFeedback.selectionClick();
    _searchCtrl.clear();
    setState(() {
      _searching = false;
      _menuQuery = '';
    });
  }

  /// Group the menu by category, once per menu.
  void _groupMenu(Restaurant shown) {
    final query = _menuQuery.trim();
    final signature = Object.hash(_menuSignature(shown), query);
    if (_groupedFor == signature) return;
    _groupedFor = signature;
    final order = <String>[];
    final byCategory = <String, List<MenuItem>>{};
    // What this branch sells most, first (plan R4): at most six, in the
    // order the API ranks them. Nothing when it sends none, or while the
    // customer searches.
    final popular = query.isEmpty ? popularDishes(shown) : const <MenuItem>[];
    final popularName = tr('Popular');
    if (popular.isNotEmpty) {
      order.add(popularName);
      byCategory[popularName] = popular;
    }
    for (final item in shown.menu) {
      // Name and description, accents forgiven (plan R3).
      if (query.isNotEmpty && !SearchText.matches('${item.name} ${item.description}', query)) continue;
      var cat = item.category.isEmpty ? tr('Menu') : item.category;
      // A kitchen's own "Popular" category stays apart from ours.
      if (popular.isNotEmpty && cat == popularName) cat = '$cat ';
      (byCategory[cat] ??= <MenuItem>[]).add(item);
      if (!order.contains(cat)) order.add(cat);
    }
    _order = order;
    _byCategory = byCategory;
    _sectionKeys = List.generate(order.length, (_) => GlobalKey());
    if (_active >= order.length) _active = 0;
  }

  /// The dishes the API ranks most ordered here, in its order, at most six.
  static List<MenuItem> popularDishes(Restaurant r) {
    if (r.popularItemIds.isEmpty) return const [];
    final byId = {for (final item in r.menu) item.id: item};
    return [
      for (final id in r.popularItemIds) ?byId[id],
    ].take(6).toList();
  }

  /// The rating, as it is (plan R5): the average and how many customers gave
  /// one. No breakdown the API does not send, and no invented reviews.
  void _showRatings() {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: false, // draws its own handle
      backgroundColor: scheme.surfaceContainerLowest,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(TastyRadii.xl)),
      ),
      builder: (sheetContext) => SafeArea(
        child: Padding(
          key: const Key('rating-sheet'),
          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackMd, TastySpacing.marginPage, TastySpacing.stackLg),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Container(
                width: 40,
                height: 4,
                decoration: BoxDecoration(color: scheme.outlineVariant, borderRadius: TastyRadii.fullRadius),
              ),
              const SizedBox(height: TastySpacing.stackMd),
              SheetHeader(title: tr('Ratings')),
              const SizedBox(height: TastySpacing.stackMd),
              Text(_r.rating.toStringAsFixed(1), key: const Key('rating-average'), style: text.displaySmall?.copyWith(fontWeight: FontWeight.w800)),
              const SizedBox(height: 4),
              ExcludeSemantics(
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    for (var i = 1; i <= 5; i++)
                      Icon(
                        _r.rating >= i
                            ? Icons.star_rounded
                            : _r.rating >= i - 0.5
                                ? Icons.star_half_rounded
                                : Icons.star_outline_rounded,
                        color: TastyColors.star,
                        size: 28,
                      ),
                  ],
                ),
              ),
              const SizedBox(height: TastySpacing.stackSm),
              Text(
                _r.reviewCount == 1 ? tr('From 1 rating') : tr('From {count} ratings', {'count': _r.reviewCount}),
                key: const Key('rating-count'),
                style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
              ),
              const SizedBox(height: TastySpacing.stackSm),
              Text(
                tr('Given by customers after their order.'),
                textAlign: TextAlign.center,
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ],
          ),
        ),
      ),
    );
  }

  /// The height pinned above the menu: app bar, tab bar, category chips.
  double get _menuPinned => _collapsedAppBar + _tabBarHeight + _menuBarHeight;

  /// The bar pinned under the tabs on the Menu tab: the search field while
  /// searching, else the category chips when there are several.
  double get _menuBarHeight => _searching || _order.length > 1 ? _categoryBarHeight : 0;

  /// The highlighted chip follows the section on screen.
  void _onScroll() {
    if (_programmaticScroll || _tab != 0 || !_scroll.hasClients || _sectionKeys.isEmpty) return;
    final offset = _scroll.offset;
    var current = 0;
    for (var i = 0; i < _sectionKeys.length; i++) {
      final reveal = _revealOffset(_sectionKeys[i]);
      if (reveal == null) continue;
      // A section counts once its title reaches the chips (a little slack
      // so a section scrolled to exactly is the one highlighted).
      if (reveal - _menuPinned <= offset + 8) current = i;
    }
    // At the very end the last section is the one being read, even when it
    // is too short to reach the top.
    if (offset >= _scroll.position.maxScrollExtent - 1 && _sectionKeys.isNotEmpty) {
      final lastReveal = _revealOffset(_sectionKeys.last);
      if (lastReveal != null && lastReveal - _menuPinned > offset) current = _sectionKeys.length - 1;
    }
    if (current != _active) setState(() => _active = current);
  }

  /// A chip tapped: scroll so that section starts just under the chips.
  Future<void> _jumpTo(int index) async {
    HapticFeedback.selectionClick();
    setState(() => _active = index);
    final reveal = _revealOffset(_sectionKeys[index]);
    if (reveal == null || !_scroll.hasClients) return;
    final target = (reveal - _menuPinned).clamp(0.0, _scroll.position.maxScrollExtent).toDouble();
    _programmaticScroll = true;
    try {
      await _scroll.animateTo(
        target,
        duration: TastyMotion.durationMd,
        curve: TastyMotion.emphasizedDecelerate,
      );
    } finally {
      if (mounted) _programmaticScroll = false;
    }
  }

  void _openCategorySheet() {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: false, // draws its own handle
      backgroundColor: scheme.surfaceContainerLowest,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(
          top: Radius.circular(TastyRadii.xl),
        ),
      ),
      builder: (sheetCtx) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(
            TastySpacing.marginPage,
            TastySpacing.stackMd,
            TastySpacing.marginPage,
            TastySpacing.stackMd,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Center(
                child: Container(
                  width: 40,
                  height: 4,
                  decoration: BoxDecoration(
                    color: scheme.outlineVariant,
                    borderRadius: TastyRadii.fullRadius,
                  ),
                ),
              ),
              const SizedBox(height: 12),
              Text(tr('Categories'), style: text.titleLarge),
              const SizedBox(height: TastySpacing.stackSm),
              Flexible(
                child: ListView.builder(
                  shrinkWrap: true,
                  itemCount: _order.length,
                  itemBuilder: (_, i) {
                    final selected = i == _active;
                    return ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(
                        _order[i],
                        style: text.bodyLarge?.copyWith(
                          color: selected ? scheme.primary : scheme.onSurface,
                          fontWeight: selected ? FontWeight.w700 : FontWeight.w500,
                        ),
                      ),
                      trailing: Text(
                        '${_byCategory[_order[i]]!.length}',
                        style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                      onTap: () {
                        Navigator.of(sheetCtx).pop();
                        _jumpTo(i);
                      },
                    );
                  },
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  /// Fixed 40px circular glass button for the hero app bar — identical to the
  /// item detail screen so back/favorite look consistent and never balloon as
  /// the SliverAppBar collapses.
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
    final shown = _shown;
    _syncTabs();
    _groupMenu(shown);
    // Each tab is at least a screen tall below the pinned bars, so moving
    // between a long menu and a short Info tab never drags the header back
    // down (the scroll position stays reachable).
    final bodyMinHeight = math.max(
      0.0,
      MediaQuery.sizeOf(context).height - _collapsedAppBar - _tabBarHeight,
    );
    return Scaffold(
      backgroundColor: scheme.surface,
      body: Stack(
        children: [
          // Pull down to read the branch's state and menu again (customer
          // app audit P0 item 2).
          _GreyedWhenClosed(
            on: _greyed && !_greyDismissed && !_scheduling,
            child: RefreshIndicator(
            key: const Key('restaurant-refresh'),
            notificationPredicate: (n) => n.depth == 0 && n.metrics.axis == Axis.vertical,
            onRefresh: _refresh,
            child: CustomScrollView(
              key: _listKey,
              controller: _scroll,
              physics: const AlwaysScrollableScrollPhysics(),
              slivers: [
              SliverAppBar(
                pinned: true,
                expandedHeight: 280,
                backgroundColor: scheme.surface,
                surfaceTintColor: Colors.transparent,
                leadingWidth: 56,
                leading: _circleButton(Icons.arrow_back, () {
                  Navigator.of(context).maybePop();
                }, label: tr('Back')),
                actions: [
                  // Search inside the menu (plan R3).
                  if (shown.menu.isNotEmpty)
                    KeyedSubtree(
                      key: const Key('menu-search'),
                      child: _circleButton(Icons.search, _openSearch, label: tr('Search the menu')),
                    ),
                  // Saves the restaurant (audit G-103); the heart used to do
                  // nothing on this page.
                  ListenableBuilder(
                    listenable: CartController.instance,
                    builder: (context, _) => _circleButton(
                      CartController.instance.isFavorite(_r.id) ? Icons.favorite : Icons.favorite_border,
                      () {
                        HapticFeedback.lightImpact();
                        CartController.instance.toggleFavorite(_r.id);
                      },
                      label: CartController.instance.isFavorite(_r.id)
                          ? tr('Remove from favourites')
                          : tr('Add to favourites'),
                    ),
                  ),
                  const SizedBox(width: TastySpacing.stackMd),
                ],
                flexibleSpace: FlexibleSpaceBar(
                  background: Stack(
                    fit: StackFit.expand,
                    children: [
                      // The restaurant's cover (owner request, like
                      // HungerStation), or a food photo for its cuisine.
                      RestaurantCover(restaurant: _r, width: 1200, showLogo: false),
                      // Fades into the page in either theme (TL-028): a fixed
                      // cream veil lit up the photo's foot in dark mode.
                      DecoratedBox(
                        key: const Key('restaurant-hero-fade'),
                        decoration: BoxDecoration(
                          gradient: LinearGradient(
                            begin: Alignment.topCenter,
                            end: Alignment.bottomCenter,
                            colors: [Colors.transparent, scheme.surface.withValues(alpha: 0.8)],
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
              ),
              SliverToBoxAdapter(
                child: Container(
                  margin: const EdgeInsets.symmetric(
                    horizontal: TastySpacing.marginPage,
                    vertical: TastySpacing.stackMd,
                  ),
                  padding: const EdgeInsets.all(TastySpacing.gutterCard),
                  decoration: BoxDecoration(
                    color: scheme.surfaceContainerLowest,
                    borderRadius: TastyRadii.cardRadius,
                    boxShadow: TastyShadows.ambient,
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      // Storefront identity leads the header, matching the
                      // cards the customer tapped to get here.
                      Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          RestaurantLogoBadge(
                            key: const Key('restaurant-header-logo'),
                            restaurantId: _r.assetKey ?? _r.id,
                            restaurantName: _r.name,
                            logoUrl: _r.logoUrl,
                            size: 48,
                          ),
                          const SizedBox(width: TastySpacing.stackSm),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Wrap(
                                  crossAxisAlignment: WrapCrossAlignment.center,
                                  spacing: TastySpacing.stackSm,
                                  runSpacing: 4,
                                  children: [
                                    Text(_r.name, style: text.titleLarge),
                                    if (_busyBadge)
                                      KeyedSubtree(
                                        key: const Key('restaurant-busy-badge'),
                                        child: BranchStateChip(status: _status),
                                      ),
                                  ],
                                ),
                                const SizedBox(height: 4),
                                Text(
                                  [
                                    _r.cuisine,
                                    _r.district,
                                    _r.priceLevel,
                                  ].where((p) => p.isNotEmpty).join(' · '),
                                  style: text.bodyMedium?.copyWith(
                                    color: scheme.onSurfaceVariant,
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: TastySpacing.stackMd),
                      // The facts in one line (plan R5): "★ 4.6 (120) ·
                      // 20–30 min · Delivery 2 000 FC". The fee only when
                      // the API sends it; the rating opens its sheet.
                      KeyedSubtree(
                        key: const Key('restaurant-header-facts'),
                        child: RestaurantFactsLine(
                          restaurant: _r,
                          style: text.labelLarge,
                          onRatingTap: _r.hasRating ? _showRatings : null,
                        ),
                      ),
                      if (RestaurantFacts.freeOver(_r) case final over?) ...[
                        const SizedBox(height: 4),
                        Text(
                          over,
                          key: const Key('restaurant-free-over'),
                          style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      ],
                      // What the restaurant takes off (plan F4); a tap
                      // shows the conditions.
                      if (_r.offers.isNotEmpty) ...[
                        const SizedBox(height: 4),
                        OfferLabel(key: const Key('restaurant-offer-label'), offers: _r.offers),
                      ],
                      // The restaurant's own offers ("20% off", "Free
                      // delivery"; close-out), applied at checkout without a
                      // code; a tap shows the conditions. Free delivery
                      // already shows as the fee.
                      if (_r.deals.any((d) => !(d.isFreeDelivery && RestaurantFacts.isFree(_r)))) ...[
                        const SizedBox(height: 4),
                        Wrap(
                          spacing: TastySpacing.stackSm,
                          runSpacing: 4,
                          children: [
                            for (final deal in _r.deals)
                              if (!(deal.isFreeDelivery && RestaurantFacts.isFree(_r)))
                                Semantics(
                                  button: true,
                                  child: InkWell(
                                    key: Key('restaurant-deal-${deal.id}'),
                                    borderRadius: TastyRadii.fullRadius,
                                    onTap: () => showDealSheet(context, deal, restaurant: _r),
                                    child: ConstrainedBox(
                                      constraints: const BoxConstraints(minHeight: 44),
                                      child: Align(
                                        widthFactor: 1,
                                        child: DealPill(
                                          label: dealLabel(deal),
                                          icon: deal.isFreeDelivery ? Icons.pedal_bike : Icons.local_offer_outlined,
                                        ),
                                      ),
                                    ),
                                  ),
                                ),
                          ],
                        ),
                      ],
                      // Busy, paused, closed, not delivering here (customer
                      // app audit P0 item 1): said up front, not first on
                      // a dish's add button.
                      if (_status.state != BranchState.open && !_busyBadge && !(_greyed && !_greyDismissed)) ...[
                        const SizedBox(height: TastySpacing.stackMd),
                        BranchStateBanner(status: _status),
                      ],
                      // Closed, but taking orders for later (plan R7): the
                      // menu stays open and the bag can be filled now.
                      if (!_status.canOrder && _slots != null) ...[
                        const SizedBox(height: TastySpacing.stackSm),
                        if (_scheduling)
                          Row(
                            key: const Key('restaurant-scheduling'),
                            children: [
                              Icon(Icons.event_available, size: 20, color: scheme.onSurface),
                              const SizedBox(width: TastySpacing.stackSm),
                              Expanded(
                                child: Text(
                                  tr('Ordering for later: you choose the time at checkout.'),
                                  style: text.bodyMedium,
                                ),
                              ),
                            ],
                          )
                        else
                          Align(
                            alignment: AlignmentDirectional.centerStart,
                            child: OutlinedButton.icon(
                              key: const Key('restaurant-schedule'),
                              style: OutlinedButton.styleFrom(minimumSize: const Size(0, 48)),
                              onPressed: () {
                                HapticFeedback.selectionClick();
                                setState(() => _scheduling = true);
                              },
                              icon: const Icon(Icons.schedule),
                              label: Text(tr('Schedule for later')),
                            ),
                          ),
                      ],
                    ],
                  ),
                ),
              ),
              SliverToBoxAdapter(
                child: SizedBox(key: _tabAnchor, height: 0, width: double.infinity),
              ),
              SliverPersistentHeader(
                pinned: true,
                delegate: _TabBarDelegate(
                  height: _tabBarHeight,
                  child: Container(
                    color: scheme.surface,
                    child: TabBar(
                      key: const Key('restaurant-tabs'),
                      controller: _tabs,
                      isScrollable: true,
                      onTap: (place) => _selectTab(_tabIds[place]),
                      tabs: [
                        Tab(text: tr('Menu')),
                        if (_showReviews) Tab(key: const Key('restaurant-reviews-tab'), text: tr('Reviews')),
                        Tab(text: tr('Info')),
                      ],
                    ),
                  ),
                ),
              ),
              // Only the chosen tab is built, full width.
              ...switch (_tab) {
                1 => [
                    SliverToBoxAdapter(
                      child: ConstrainedBox(
                        constraints: BoxConstraints(minHeight: bodyMinHeight),
                        child: _ReviewsPanel(
                          ratings: _ratings,
                          loading: _ratingsLoading,
                          failed: _ratingsFailed,
                          onRetry: () => _loadRatings(force: true),
                        ),
                      ),
                    ),
                  ],
                2 => [
                    SliverToBoxAdapter(
                      child: ConstrainedBox(
                        constraints: BoxConstraints(minHeight: bodyMinHeight),
                        child: _InfoPanel(
                          restaurant: _r,
                          status: _status,
                          menu: _r.branchId == null
                              ? null
                              : CustomerServices.instance.catalogue.cachedMenu(_r.branchId!),
                        ),
                      ),
                    ),
                  ],
                _ => _menuSlivers(context, shown, bodyMinHeight),
              },
            ],
          ),
          ),
          ),
          // Closed, shown as the restaurant chose (owner request): a card
          // over the greyed page. Taps outside it still reach the page.
          if (_greyed && !_greyDismissed && !_scheduling)
            Positioned.fill(
              child: Center(
                child: _ClosedCard(
                  status: _status,
                  canSchedule: !_status.canOrder && _slots != null,
                  onSchedule: () {
                    HapticFeedback.selectionClick();
                    setState(() => _scheduling = true);
                  },
                  onMenu: () => setState(() => _greyDismissed = true),
                ),
              ),
            ),
          // The bag bar (plan R2), once something is in the bag: it lifts
          // above the device's bottom inset.
          Positioned(
            left: TastySpacing.marginPage,
            right: TastySpacing.marginPage,
            bottom: 16 + MediaQuery.viewPaddingOf(context).bottom,
            child: BagBar(restaurant: shown),
          ),
        ],
      ),
    );
  }

  /// The Menu tab: the category chips pinned under the tab bar, then every
  /// section. Built in full (a menu is a handful of dishes) so every section
  /// can be scrolled to.
  List<Widget> _menuSlivers(BuildContext context, Restaurant shown, double minHeight) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    if (_loadingMenu && shown.menu.isEmpty) {
      // The shape of the menu while it comes (plan F10), not a spinner.
      return [
        SliverToBoxAdapter(
          child: ConstrainedBox(
            constraints: BoxConstraints(minHeight: minHeight),
            child: const Padding(
              key: Key('menu-loading'),
              padding: EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackLg, TastySpacing.marginPage, 0),
              child: PlaceholderList(kind: PlaceholderKind.menuRow, count: 5),
            ),
          ),
        ),
      ];
    }

    if (_menuFailed && shown.menu.isEmpty) {
      // Says so, with a way to try again (audit CA-21); it used to show an
      // empty menu as if the kitchen had none.
      return [
        SliverToBoxAdapter(
          child: SizedBox(
            height: minHeight,
            child: Center(
                        key: const Key('menu-load-failed'),
                        child: Padding(
                          padding: const EdgeInsets.all(TastySpacing.marginPage),
                          child: Column(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              Icon(Icons.cloud_off_outlined, size: 40, color: scheme.onSurfaceVariant),
                              const SizedBox(height: TastySpacing.stackSm),
                              Text(
                                _menuFailureMessage ?? tr('The menu could not be loaded.'),
                                textAlign: TextAlign.center,
                              ),
                              const SizedBox(height: TastySpacing.stackMd),
                              FilledButton(onPressed: _loadMenu, child: Text(tr('Try again'))),
                            ],
                          ),
                        ),
                      ),
          ),
        ),
      ];
    }

    final query = _menuQuery.trim();
    return [
      if (_searching)
        SliverPersistentHeader(
          pinned: true,
          delegate: _TabBarDelegate(
            height: _categoryBarHeight,
            child: Container(
              color: scheme.surface,
              padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage, vertical: 4),
              child: TextField(
                key: const Key('menu-search-field'),
                controller: _searchCtrl,
                autofocus: true,
                textInputAction: TextInputAction.search,
                onChanged: (value) => setState(() => _menuQuery = value),
                decoration: InputDecoration(
                  isDense: true,
                  hintText: tr('Search the menu'),
                  prefixIcon: const Icon(Icons.search),
                  suffixIcon: IconButton(
                    key: const Key('menu-search-close'),
                    tooltip: tr('Close'),
                    icon: const Icon(Icons.close),
                    onPressed: _closeSearch,
                  ),
                  filled: true,
                  fillColor: scheme.surfaceContainerLow,
                  border: OutlineInputBorder(borderRadius: TastyRadii.fullRadius, borderSide: BorderSide.none),
                ),
              ),
            ),
          ),
        )
      else if (_order.length > 1)
        SliverPersistentHeader(
          pinned: true,
          delegate: _TabBarDelegate(
            height: _categoryBarHeight,
            child: _CategoryBar(
              categories: _order,
              activeIndex: _active,
              onSelect: _jumpTo,
              onMenuTap: _openCategorySheet,
              height: _categoryBarHeight - 1,
            ),
          ),
        ),
      SliverToBoxAdapter(
        child: ConstrainedBox(
          constraints: BoxConstraints(minHeight: math.max(0.0, minHeight - _menuBarHeight)),
          child: Padding(
            // Clear the bag pill, which sits above the nav inset.
            padding: EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              TastySpacing.stackLg,
              TastySpacing.marginPage,
              150 + MediaQuery.viewPaddingOf(context).bottom,
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                // Nothing on this menu answers the search (plan R3).
                if (query.isNotEmpty && _order.isEmpty)
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: TastySpacing.stackLg),
                    child: Text(
                      tr('No dish called "{query}" here', {'query': query}),
                      key: const Key('menu-search-empty'),
                      textAlign: TextAlign.center,
                      style: text.bodyLarge?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  ),
                // Meal deals at their bundle price (audit G-125).
                if (shown.combos.isNotEmpty && query.isEmpty) ...[
                  CombosSection(
                    combos: shown.combos,
                    currency: shown.currency,
                    restaurant: shown,
                  ),
                  const SizedBox(height: TastySpacing.sectionGap),
                ],
                for (var s = 0; s < _order.length; s++) ...[
                  if (s > 0) const SizedBox(height: TastySpacing.sectionGap),
                  Padding(
                    key: _sectionKeys[s],
                    padding: const EdgeInsets.only(bottom: TastySpacing.stackMd),
                    child: Row(
                      children: [
                        Flexible(
                          child: Text(
                            _order[s],
                            maxLines: 2,
                            overflow: TextOverflow.ellipsis,
                            style: text.titleMedium,
                          ),
                        ),
                        const SizedBox(width: 8),
                        Text(
                          '${_byCategory[_order[s]]!.length}',
                          style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      ],
                    ),
                  ),
                  for (final item in _byCategory[_order[s]]!) ...[
                    // Flat rows with a hairline between them (design
                    // benchmark, Dec 2026), not a stack of cards.
                    _MenuItemTile(item: item, restaurant: shown, scheduling: _scheduling),
                  ],
                ],
              ],
            ),
          ),
        ),
      ),
    ];
  }
}

/// The page greyed and softened while the restaurant is closed, when it
/// chose that look (owner request).
class _GreyedWhenClosed extends StatelessWidget {
  const _GreyedWhenClosed({required this.on, required this.child});

  final bool on;
  final Widget child;

  static const _grey = ColorFilter.matrix(<double>[
    0.5, 0.4, 0.1, 0, 0, //
    0.3, 0.6, 0.1, 0, 0, //
    0.3, 0.4, 0.3, 0, 0, //
    0, 0, 0, 1, 0,
  ]);

  @override
  Widget build(BuildContext context) {
    if (!on) return child;
    return KeyedSubtree(
      key: const Key('restaurant-greyed'),
      child: Opacity(opacity: 0.55, child: ColorFiltered(colorFilter: _grey, child: child)),
    );
  }
}

/// "Closed now", when it opens, and what the customer can do: order for
/// later when the restaurant takes orders ahead, or read the menu.
class _ClosedCard extends StatelessWidget {
  const _ClosedCard({required this.status, required this.canSchedule, required this.onSchedule, required this.onMenu});

  final BranchStatus status;
  final bool canSchedule;
  final VoidCallback onSchedule;
  final VoidCallback onMenu;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Semantics(
      liveRegion: true,
      child: Container(
        key: const Key('restaurant-closed-card'),
        width: 280,
        padding: const EdgeInsets.all(TastySpacing.gutterCard),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLowest,
          borderRadius: TastyRadii.cardRadius,
          boxShadow: TastyShadows.ambient,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.schedule, size: 32, color: scheme.onSurface),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              status.state == BranchState.closedToday ? tr('Closed today') : tr('Closed now'),
              textAlign: TextAlign.center,
              style: text.titleLarge?.copyWith(fontWeight: FontWeight.w700),
            ),
            if (status.opensAt case final at?) ...[
              const SizedBox(height: 4),
              Text(
                BranchStatus.isSameDay(at, DateTime.now())
                    ? tr('Opens today at {time}', {'time': BranchStateText.hhmm(at)})
                    : tr('Opens {day} at {time}', {'day': BranchStateText.dayLabel(at), 'time': BranchStateText.hhmm(at)}),
                textAlign: TextAlign.center,
                style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ],
            const SizedBox(height: TastySpacing.stackMd),
            if (canSchedule)
              SizedBox(
                width: double.infinity,
                child: OutlinedButton.icon(
                  key: const Key('restaurant-closed-schedule'),
                  style: OutlinedButton.styleFrom(minimumSize: const Size(0, 48)),
                  onPressed: onSchedule,
                  icon: const Icon(Icons.event_available),
                  label: Text(tr('Order for later')),
                ),
              ),
            TextButton(
              key: const Key('restaurant-closed-menu'),
              style: TextButton.styleFrom(minimumSize: const Size(0, 48)),
              onPressed: onMenu,
              child: Text(tr('See the menu')),
            ),
          ],
        ),
      ),
    );
  }
}

/// What the menu list is built from, so a change in it rebuilds the list.
int _menuSignature(Restaurant r) => Object.hash(
      r.status,
      Object.hashAll(r.menu.map((i) => Object.hash(i.id, i.available, i.availableFrom, i.price))),
      Object.hashAll(r.popularItemIds),
    );

/// Horizontal, scrollable category selector with a leading "≡" button that
/// opens the full vertical category list. Mirrors the Toters / Uber-Eats menu
/// nav. The active chip auto-scrolls into view as the menu scrolls.
class _CategoryBar extends StatefulWidget {
  const _CategoryBar({
    required this.categories,
    required this.activeIndex,
    required this.onSelect,
    required this.onMenuTap,
    required this.height,
  });
  final List<String> categories;
  final int activeIndex;
  final ValueChanged<int> onSelect;
  final VoidCallback onMenuTap;

  /// Supplied by the parent, the only level that knows how much vertical space
  /// the TabBarView actually offered.
  final double height;

  @override
  State<_CategoryBar> createState() => _CategoryBarState();
}

class _CategoryBarState extends State<_CategoryBar> {
  final ScrollController _hScroll = ScrollController();
  late List<GlobalKey> _chipKeys = List.generate(
    widget.categories.length,
    (_) => GlobalKey(),
  );

  @override
  void didUpdateWidget(_CategoryBar old) {
    super.didUpdateWidget(old);
    if (old.categories.length != widget.categories.length) {
      _chipKeys = List.generate(widget.categories.length, (_) => GlobalKey());
    }
    if (old.activeIndex != widget.activeIndex) {
      // Keep the active chip on-screen as the menu scrolls.
      // Only the chip bar scrolls, sideways: Scrollable.ensureVisible would
      // also move the page, and stop the scroll a tapped chip has started.
      WidgetsBinding.instance.addPostFrameCallback((_) {
        final chip = _chipKeys[widget.activeIndex].currentContext?.findRenderObject();
        if (chip != null && chip.attached && _hScroll.hasClients) {
          _hScroll.position.ensureVisible(
            chip,
            duration: TastyMotion.durationSm,
            curve: Curves.easeInOut,
            alignment: 0.5,
          );
        }
      });
    }
  }

  @override
  void dispose() {
    _hScroll.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      color: scheme.surface,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          SizedBox(
            height: widget.height,
            child: Row(
              children: [
                IconButton(
                  icon: const Icon(Icons.menu),
                  color: scheme.onSurface,
                  tooltip: tr('All categories'),
                  onPressed: widget.onMenuTap,
                ),
                Expanded(
                  child: ListView.separated(
                    controller: _hScroll,
                    scrollDirection: Axis.horizontal,
                    padding: const EdgeInsets.only(
                      right: TastySpacing.marginPage,
                    ),
                    itemCount: widget.categories.length,
                    separatorBuilder: (_, _) => const SizedBox(width: 8),
                    itemBuilder: (context, i) {
                      final selected = i == widget.activeIndex;
                      return Center(
                        child: GestureDetector(
                          key: _chipKeys[i],
                          onTap: () => widget.onSelect(i),
                          child: AnimatedContainer(
                            duration: TastyMotion.durationSm,
                            padding: const EdgeInsets.symmetric(
                              horizontal: 16,
                              vertical: 8,
                            ),
                            decoration: BoxDecoration(
                              color: selected
                                  ? scheme.primary
                                  : scheme.surfaceContainerLow,
                              borderRadius: TastyRadii.fullRadius,
                              border: Border.all(
                                color: selected
                                    ? scheme.primary
                                    : scheme.outlineVariant,
                              ),
                            ),
                            child: Text(
                              widget.categories[i],
                              style: text.labelLarge?.copyWith(
                                color: selected
                                    ? scheme.onPrimary
                                    : scheme.onSurface,
                                fontWeight: selected
                                    ? FontWeight.w700
                                    : FontWeight.w500,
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
          ),
          Divider(
            height: 1,
            thickness: 1,
            color: scheme.outlineVariant.withValues(alpha: 0.4),
          ),
        ],
      ),
    );
  }
}

/// The Reviews tab (plan R6): the average and how many rated, then the
/// newest written comments, each "Amani K." with its day and stars. Only
/// what customers wrote: nothing invented, nobody named in full.
class _ReviewsPanel extends StatelessWidget {
  const _ReviewsPanel({required this.ratings, required this.loading, required this.failed, required this.onRetry});

  final RestaurantRatings? ratings;
  final bool loading;
  final bool failed;
  final VoidCallback onRetry;

  static String _day(DateTime at) {
    final local = at.toLocal();
    return '${local.day.toString().padLeft(2, '0')}/${local.month.toString().padLeft(2, '0')}/${local.year}';
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final shown = ratings;

    Widget stars(double value, double size) => ExcludeSemantics(
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              for (var i = 1; i <= 5; i++)
                Icon(
                  value >= i
                      ? Icons.star_rounded
                      : value >= i - 0.5
                          ? Icons.star_half_rounded
                          : Icons.star_outline_rounded,
                  color: TastyColors.star,
                  size: size,
                ),
            ],
          ),
        );

    final List<Widget> children;
    if (shown == null && failed) {
      children = [
        Icon(Icons.cloud_off_outlined, size: 40, color: scheme.onSurfaceVariant),
        const SizedBox(height: TastySpacing.stackSm),
        Text(tr('The reviews could not be loaded.'), key: const Key('reviews-failed'), textAlign: TextAlign.center),
        const SizedBox(height: TastySpacing.stackMd),
        Center(child: FilledButton(onPressed: onRetry, child: Text(tr('Try again')))),
      ];
    } else if (shown == null) {
      // The shape of the list while it comes, not a spinner (plan F8).
      children = const [PlaceholderList(key: Key('reviews-loading'), kind: PlaceholderKind.menuRow, count: 3)];
    } else {
      final average = shown.average;
      children = [
        if (average != null) ...[
          Text(
            average.toStringAsFixed(1),
            key: const Key('reviews-average'),
            textAlign: TextAlign.center,
            style: text.displaySmall?.copyWith(fontWeight: FontWeight.w800),
          ),
          const SizedBox(height: 4),
          Center(child: stars(average, 28)),
          const SizedBox(height: TastySpacing.stackSm),
        ],
        Text(
          shown.count == 1 ? tr('From 1 rating') : tr('From {count} ratings', {'count': shown.count}),
          key: const Key('reviews-count'),
          textAlign: TextAlign.center,
          style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        ),
        const SizedBox(height: TastySpacing.stackLg),
        if (shown.comments.isEmpty)
          Text(
            tr('No written reviews yet'),
            key: const Key('reviews-no-comments'),
            textAlign: TextAlign.center,
            style: text.bodyLarge?.copyWith(color: scheme.onSurfaceVariant),
          )
        else
          for (var i = 0; i < shown.comments.length; i++) ...[
            if (i > 0) const SizedBox(height: TastySpacing.stackSm),
            _ReviewCard(key: Key('review-$i'), review: shown.comments[i], stars: stars, day: _day),
          ],
      ];
    }

    return Padding(
      key: const Key('restaurant-reviews'),
      padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackLg, TastySpacing.marginPage, 140),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // A thin line while ratings already shown are read again.
          if (loading && shown != null) const LinearProgressIndicator(minHeight: 2),
          ...children,
        ],
      ),
    );
  }
}

/// One written review: who (first name and initial), the day, the stars and
/// the words, read out in that order.
class _ReviewCard extends StatelessWidget {
  const _ReviewCard({super.key, required this.review, required this.stars, required this.day});

  final RestaurantReview review;
  final Widget Function(double value, double size) stars;
  final String Function(DateTime at) day;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final author = review.author ?? tr('A TastyLife customer');
    final score = review.score;
    final at = review.createdAt;

    return Semantics(
      container: true,
      label: [
        author,
        if (at != null) day(at),
        if (score != null) tr('{count} out of 5', {'count': score}),
        review.comment,
      ].join('. '),
      excludeSemantics: true,
      child: Container(
        padding: const EdgeInsets.all(TastySpacing.stackMd),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLowest,
          borderRadius: TastyRadii.cardRadius,
          boxShadow: TastyShadows.ambient,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            // Wraps onto two lines rather than squeezing at large text.
            Wrap(
              spacing: TastySpacing.stackSm,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                Text(author, style: text.titleSmall),
                if (at != null) Text(day(at), style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
              ],
            ),
            if (score != null) ...[
              const SizedBox(height: 4),
              stars(score.toDouble(), 16),
            ],
            const SizedBox(height: 8),
            Text(review.comment, style: text.bodyMedium),
          ],
        ),
      ),
    );
  }
}

/// What a customer wants to know before ordering (TL-029): open or not and
/// until when, the hours, the phone, the address, the cuisine, the minimum
/// order and the delivery fee. Only what the API sent: a row with nothing
/// to say is not shown, never an empty "Cuisine".
class _InfoPanel extends StatelessWidget {
  const _InfoPanel({required this.restaurant, required this.status, this.menu});

  final Restaurant restaurant;
  final BranchStatus status;

  /// The branch's menu as last read, which carries its details.
  final BranchMenu? menu;

  static String _dayName(int day) => switch (day) {
        1 => tr('Monday'),
        2 => tr('Tuesday'),
        3 => tr('Wednesday'),
        4 => tr('Thursday'),
        5 => tr('Friday'),
        6 => tr('Saturday'),
        _ => tr('Sunday'),
      };

  /// "Monday  08:00 – 22:00", one line per day, several periods joined.
  static String? hours(List<OpeningHours> hours) {
    if (hours.isEmpty) return null;
    final lines = <String>[];
    for (var day = 1; day <= 7; day++) {
      final periods = [for (final h in hours) if (h.day == day) '${h.opens} – ${h.closes}'];
      lines.add('${_dayName(day)}  ${periods.isEmpty ? tr('Closed') : periods.join(', ')}');
    }
    return lines.join('\n');
  }

  @override
  Widget build(BuildContext context) {
    final m = menu;
    final currency = m?.currency ?? restaurant.currency;
    final state = status.state == BranchState.open ? tr('Open now') : BranchStateText.short(status);
    final address = [
      (m?.address ?? '').trim(),
      if ((m?.address ?? '').trim().isEmpty) restaurant.district.trim(),
    ].where((p) => p.isNotEmpty).join(', ');
    final cuisine = restaurant.cuisine.trim().isNotEmpty
        ? restaurant.cuisine.trim()
        : (m?.cuisines ?? const <CatalogueEntry>[]).map((c) => c.name).where((n) => n.isNotEmpty).join(', ');
    final phone = (m?.phone ?? '').trim();
    final openingHours = hours(m?.openingHours ?? const []);
    final minimum = m?.minimumOrderCentimes;
    final feeFrom = m?.deliveryFeeFromCentimes;
    final description = (m?.description ?? '').trim();

    final rows = <Widget>[
      if (state != null && state.isNotEmpty)
        _InfoTile(key: const Key('info-state'), icon: Icons.schedule, title: tr('Now'), body: state),
      if (openingHours != null)
        _InfoTile(key: const Key('info-hours'), icon: Icons.access_time, title: tr('Opening hours'), body: openingHours),
      if (phone.isNotEmpty)
        _InfoTile(
          key: const Key('info-phone'),
          icon: Icons.call_outlined,
          title: tr('Phone'),
          body: phone,
          onTap: () => launchUrl(Uri(scheme: 'tel', path: phone)),
        ),
      if (address.isNotEmpty)
        _InfoTile(key: const Key('info-address'), icon: Icons.location_on_outlined, title: tr('Address'), body: address),
      if (cuisine.isNotEmpty)
        _InfoTile(key: const Key('info-cuisine'), icon: Icons.local_dining, title: tr('Cuisine'), body: cuisine),
      if (minimum != null && minimum > 0)
        _InfoTile(
          key: const Key('info-minimum'),
          icon: Icons.shopping_basket_outlined,
          title: tr('Minimum order'),
          body: formatMoney(minimum, currency),
        ),
      if (feeFrom != null)
        _InfoTile(
          key: const Key('info-fee'),
          icon: Icons.pedal_bike,
          title: tr('Delivery fee'),
          body: feeFrom == 0
              ? tr('Free delivery')
              : tr('From {amount}, worked out for your address at checkout', {'amount': formatMoney(feeFrom, currency)}),
        ),
      if (description.isNotEmpty)
        _InfoTile(key: const Key('info-about'), icon: Icons.info_outline, title: tr('About'), body: description),
    ];

    return Padding(
      padding: const EdgeInsets.fromLTRB(
        TastySpacing.marginPage,
        TastySpacing.stackLg,
        TastySpacing.marginPage,
        140,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: rows.isEmpty
            ? [
                Text(
                  tr('No details yet.'),
                  key: const Key('info-empty'),
                  textAlign: TextAlign.center,
                  style: Theme.of(context).textTheme.bodyMedium,
                ),
              ]
            : rows,
      ),
    );
  }
}

class _InfoTile extends StatelessWidget {
  const _InfoTile({
    super.key,
    required this.icon,
    required this.title,
    required this.body,
    this.onTap,
  });
  final IconData icon;
  final String title;
  final String body;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Material(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        child: InkWell(
          borderRadius: TastyRadii.cardRadius,
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Container(
                  width: 40,
                  height: 40,
                  decoration: BoxDecoration(
                    color: scheme.onSurface.withValues(alpha: 0.12),
                    shape: BoxShape.circle,
                  ),
                  child: Icon(icon, color: scheme.onSurface, size: 20),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(title, style: text.titleSmall),
                      const SizedBox(height: 4),
                      Text(body, style: text.bodyMedium),
                    ],
                  ),
                ),
                if (onTap != null) Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _TabBarDelegate extends SliverPersistentHeaderDelegate {
  _TabBarDelegate({required this.child, this.height = 48});
  final Widget child;
  final double height;
  @override
  double get minExtent => height;
  @override
  double get maxExtent => height;
  @override
  Widget build(
    BuildContext context,
    double shrinkOffset,
    bool overlapsContent,
  ) {
    return SizedBox.expand(child: child);
  }

  /// Rebuilt with the page, so the highlighted chip follows the scroll.
  @override
  bool shouldRebuild(covariant _TabBarDelegate oldDelegate) =>
      oldDelegate.child != child || oldDelegate.height != height;
}

class _MenuItemTile extends StatelessWidget {
  const _MenuItemTile({required this.item, required this.restaurant, this.scheduling = false});
  final MenuItem item;
  final Restaurant restaurant;

  /// The customer is ordering for later from a closed branch (plan R7).
  final bool scheduling;

  /// A dish that cannot go in the basket now is greyed (customer app audit
  /// P0 item 3): "Sold out" when it has run out, "Available from 07:00" when
  /// it is only outside its serving hours. Neither has the "+".
  String? get _unavailableLabel {
    if (item.available) return null;
    final from = item.availableFrom;
    return from != null ? CatalogueAssembler.availableFromNote(from) : tr('Sold out');
  }

  @override
  Widget build(BuildContext context) {
    final label = _unavailableLabel;
    final tile = _tile(context, label);
    if (label == null) return tile;

    return Semantics(
      label: '${item.name}, $label',
      child: Opacity(key: Key('menu-item-unavailable-${item.id}'), opacity: 0.55, child: tile),
    );
  }

  /// The dish's options over the menu (plan O1).
  void _open(BuildContext context) => showOptionsSheet(
        context,
        item: item,
        restaurant: restaurant,
        allowScheduling: scheduling,
      );

  Widget _tile(BuildContext context, String? unavailable) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    // The "+" straight on the row (plan R1), while the dish can be ordered.
    final canAdd = unavailable == null && (restaurant.canOrder || scheduling);
    return Material(
      color: Colors.transparent,
      child: InkWell(
        key: Key('menu-item-${item.id}'),
        onTap: () => _open(context),
        child: Container(
          key: Key('menu-item-row-${item.id}'),
          decoration: BoxDecoration(
            border: Border(bottom: BorderSide(color: scheme.outlineVariant.withValues(alpha: 0.6), width: 0.5)),
          ),
          // Use IntrinsicHeight so the image clip lines up with the text
          // column without forcing a Row.stretch inside a Sliver (which
          // previously crashed at scroll time).
          child: IntrinsicHeight(
            child: Row(
              children: [
                Expanded(
                  child: Padding(
                    padding: const EdgeInsets.fromLTRB(0, 14, 12, 14),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        if (item.badge != null)
                          Container(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 8,
                              vertical: 4,
                            ),
                            decoration: BoxDecoration(
                              // Brand orange with dark ink in both themes
                              // (TL-028): the dark container was a deep brown.
                              color: item.featured
                                  ? scheme.primary
                                  : scheme.surfaceContainerHigh,
                              borderRadius: TastyRadii.fullRadius,
                            ),
                            child: Text(
                              item.badge!,
                              style: text.labelSmall?.copyWith(
                                color: item.featured
                                    ? scheme.onPrimary
                                    : scheme.onSurface,
                                fontWeight: FontWeight.w700,
                                letterSpacing: 0.6,
                              ),
                            ),
                          ),
                        if (item.badge != null) const SizedBox(height: 8),
                        Text(item.name, style: text.titleSmall),
                        if (item.description.isNotEmpty) ...[
                          const SizedBox(height: 4),
                          Text(
                            item.description,
                            maxLines: 3,
                            overflow: TextOverflow.ellipsis,
                            style: text.bodySmall?.copyWith(
                              color: scheme.onSurfaceVariant,
                            ),
                          ),
                        ],
                        // Its dietary marks, and a warning when it has an
                        // allergen the customer avoids (QA Q1).
                        DishMarkBadges(item: item),
                        // How often it was ordered here (Home 2027), from 10
                        // orders up, as a round figure.
                        if (item.orderCount != null) ...[
                          const SizedBox(height: 8),
                          Row(
                            key: Key('menu-item-orders-${item.id}'),
                            children: [
                              Icon(Icons.trending_up_rounded, size: 15, color: scheme.tertiary),
                              const SizedBox(width: 4),
                              Text(
                                orderCountLabel(item.orderCount!),
                                style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant, fontWeight: FontWeight.w600),
                              ),
                            ],
                          ),
                        ],
                        const SizedBox(height: TastySpacing.stackSm),
                        Wrap(
                          crossAxisAlignment: WrapCrossAlignment.center,
                          spacing: 8,
                          children: [
                            Text(
                              formatFc(item.price.round()),
                              style: text.titleSmall?.copyWith(
                                color: scheme.onSurface,
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                            // The price before the discount, crossed out.
                            if (item.hasWasPrice)
                              Text(
                                formatFc(item.wasPrice!.round()),
                                key: Key('menu-item-was-${item.id}'),
                                semanticsLabel: tr('Was {price}', {'price': formatFc(item.wasPrice!.round())}),
                                style: text.bodySmall?.copyWith(
                                  color: scheme.onSurfaceVariant,
                                  decoration: TextDecoration.lineThrough,
                                ),
                              ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 14),
                  child: SizedBox(
                    width: 96,
                    child: Stack(
                      clipBehavior: Clip.none,
                      children: [
                        ClipRRect(
                          borderRadius: TastyRadii.smRadius,
                          child: SizedBox(
                            width: 96,
                            height: 96,
                            child: DishPhoto(path: item.image, logoAsset: restaurant.logoAsset),
                          ),
                        ),
                        if (unavailable != null)
                          Positioned(
                            left: 6,
                            right: 6,
                            bottom: 8,
                            child: Container(
                              key: Key('menu-item-state-${item.id}'),
                              padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 4),
                              decoration: BoxDecoration(
                                color: scheme.inverseSurface,
                                borderRadius: TastyRadii.fullRadius,
                              ),
                              child: Text(
                                unavailable,
                                maxLines: 2,
                                textAlign: TextAlign.center,
                                overflow: TextOverflow.ellipsis,
                                style: text.labelSmall?.copyWith(
                                  color: scheme.onInverseSurface,
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ),
                          )
                        else if (canAdd)
                          Positioned(
                            right: 4,
                            bottom: 4,
                            child: AddStepper(item: item, restaurant: restaurant, allowScheduling: scheduling),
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
    );
  }
}
