import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/offer_zone_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/ads/home_ads.dart';
import '../../features/auth/auth_gate.dart';
import '../../features/auth/sign_in_invitation.dart';
import '../../features/rewards/my_codes_screen.dart';
import '../../features/session/customer_services.dart';
import '../../l10n/tr.dart';
import '../../models/restaurant.dart';
import '../../state/app_state.dart';
import '../../widgets/placeholder_list.dart';
import '../../widgets/shell_insets.dart';
import 'offers_screen.dart' show DealRestaurantRow;
import 'restaurant_detail_screen.dart';

/// The chips at the top of the Offer zone.
enum OfferZoneFilter { all, freeDelivery, percentOff, mealDeals }

extension OfferZoneFilterWords on OfferZoneFilter {
  String get label => switch (this) {
        OfferZoneFilter.all => tr('All'),
        OfferZoneFilter.freeDelivery => tr('Free delivery'),
        OfferZoneFilter.percentOff => tr('% off'),
        OfferZoneFilter.mealDeals => tr('Meal deals'),
      };

  String get keyName => switch (this) {
        OfferZoneFilter.all => 'all',
        OfferZoneFilter.freeDelivery => 'free-delivery',
        OfferZoneFilter.percentOff => 'percent-off',
        OfferZoneFilter.mealDeals => 'meal-deals',
      };
}

/// Which offers each chip keeps, apart from the widgets so a test applies
/// them the same way.
class OfferZoneRules {
  const OfferZoneRules._();

  static bool restaurant(Restaurant r, OfferZoneFilter filter) => switch (filter) {
        OfferZoneFilter.all => r.hasDeal,
        OfferZoneFilter.freeDelivery => r.freeDelivery || r.deals.any((d) => d.isFreeDelivery),
        OfferZoneFilter.percentOff => r.deals.any((d) => d.kind == 'percent') || r.offers.any((o) => o.isPercent),
        OfferZoneFilter.mealDeals => r.deals.any((d) => d.kind == 'buy_x_get_y'),
      };

  /// A voucher's kind is in its words ("10% off"): the server sends no figure.
  static bool voucher(MyDiscountCode code, OfferZoneFilter filter) => switch (filter) {
        OfferZoneFilter.all => true,
        OfferZoneFilter.percentOff => code.label.contains('%'),
        OfferZoneFilter.freeDelivery || OfferZoneFilter.mealDeals => false,
      };

  static bool mealDeals(OfferZoneFilter filter) => filter == OfferZoneFilter.all || filter == OfferZoneFilter.mealDeals;

  static bool banners(OfferZoneFilter filter) => filter == OfferZoneFilter.all;
}

/// "Offer zone" (customer app tab, like HungerStation's): every deal near
/// the customer in one place - the restaurants' own approved offers and
/// advertised codes, the vouchers they can use, meal deals that save
/// something, and the promoted banners. Chips narrow it down; each card
/// opens its restaurant.
///
/// For a signed-in customer only: a guest is invited to sign in.
class OfferZoneScreen extends StatefulWidget {
  const OfferZoneScreen({super.key});

  @override
  State<OfferZoneScreen> createState() => _OfferZoneScreenState();
}

class _OfferZoneScreenState extends State<OfferZoneScreen> {
  OfferZoneFilter _filter = OfferZoneFilter.all;
  List<MyDiscountCode> _vouchers = const [];
  List<MealDeal> _mealDeals = const [];
  bool _loaded = false;
  String? _loadedFor;

  /// Shown now: false while this is a tab the customer has not opened (the
  /// shell keeps every tab built). Read only once it is shown, so opening
  /// the app does not ask for offers nobody looked at.
  bool _visible = false;

  @override
  void initState() {
    super.initState();
    AppState.instance.addListener(_onAccountChanged);
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _visible = TickerMode.valuesOf(context).enabled;
    if (_visible) _onAccountChanged();
  }

  @override
  void dispose() {
    AppState.instance.removeListener(_onAccountChanged);
    super.dispose();
  }

  /// Read on sign-in, and dropped on sign-out: one customer's vouchers never
  /// show to the next.
  void _onAccountChanged() {
    final signedIn = AppState.instance.isAuthenticated;
    if (!signedIn) {
      if (_vouchers.isNotEmpty || _mealDeals.isNotEmpty || _loaded) {
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (!mounted) return;
          setState(() {
            _vouchers = const [];
            _mealDeals = const [];
            _loaded = false;
            _loadedFor = null;
          });
        });
      }
      return;
    }
    final who = AppState.instance.phone;
    if (!_visible || _loadedFor == who) return;
    _loadedFor = who;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _refresh();
    });
  }

  Future<void> _refresh() async {
    final services = CustomerServices.instance;
    final point = services.session.deliveryPoint;
    final mealRepository = services.offerZoneRepository;

    final offers = services.browse.refreshOffers();
    final codesAsked = services.session.loyalty.discountCodes();
    final dealsAsked = mealRepository == null || point == null ? null : mealRepository.mealDeals(lat: point.lat, lng: point.lng);
    await offers;
    final codes = await codesAsked;
    final deals = dealsAsked == null ? null : await dealsAsked;
    if (!mounted) return;

    setState(() {
      _loaded = true;
      _vouchers = codes.valueOrNull ?? _vouchers;
      if (deals != null) _mealDeals = deals.valueOrNull ?? _mealDeals;
    });
  }

  void _openBranch(BuildContext context, String branchId) {
    final restaurant = CustomerServices.instance.catalogue.byBranchId(branchId);
    if (restaurant == null) {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(content: Text(tr('This restaurant does not deliver to your address right now.'))),
      );
      return;
    }
    HapticFeedback.lightImpact();
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => RestaurantDetailScreen(restaurant: restaurant)));
  }

  void _openVoucher(BuildContext context, MyDiscountCode code) {
    final restaurantId = code.restaurantId;
    if (restaurantId != null) {
      for (final r in CustomerServices.instance.catalogue.restaurants) {
        if (r.id == restaurantId) {
          Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => RestaurantDetailScreen(restaurant: r)));
          return;
        }
      }
    }
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const MyCodesScreen()));
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final services = CustomerServices.instance;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Offer zone'))),
      body: ListenableBuilder(
        listenable: Listenable.merge([AppState.instance, services.browse, services.catalogue]),
        builder: (context, _) {
          if (!AppState.instance.isAuthenticated) {
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                SignInInvitation(
                  key: const Key('offer-zone-guest'),
                  icon: Icons.local_offer_outlined,
                  headline: tr('Sign in to see the Offer zone'),
                  detail: tr('Restaurant offers, your vouchers and meal deals near you, in one place.'),
                  onSignIn: () => showAuthGate(context),
                ),
              ],
            );
          }

          final restaurants = services.browse.offers.where((r) => OfferZoneRules.restaurant(r, _filter)).toList();
          final vouchers = _vouchers.where((v) => OfferZoneRules.voucher(v, _filter)).toList();
          final deals = OfferZoneRules.mealDeals(_filter) ? _mealDeals : const <MealDeal>[];
          final loading = !_loaded || services.browse.offersLoading;
          final empty = restaurants.isEmpty && vouchers.isEmpty && deals.isEmpty;

          return ShellInsetBuilder(
            builder: (context, bottom) => RefreshIndicator(
              onRefresh: _refresh,
              child: ListView(
                key: const Key('offer-zone-list'),
                physics: const AlwaysScrollableScrollPhysics(),
                padding: EdgeInsets.fromLTRB(0, TastySpacing.stackSm, 0, TastySpacing.marginPage + bottom + TastySpacing.stackLg),
                children: [
                  SizedBox(
                    height: 48,
                    child: ListView(
                      scrollDirection: Axis.horizontal,
                      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                      children: [
                        for (final filter in OfferZoneFilter.values)
                          Padding(
                            padding: const EdgeInsets.only(right: 8),
                            child: ChoiceChip(
                              key: Key('offer-filter-${filter.keyName}'),
                              label: Text(filter.label),
                              selected: _filter == filter,
                              onSelected: (_) {
                                HapticFeedback.selectionClick();
                                setState(() => _filter = filter);
                              },
                            ),
                          ),
                      ],
                    ),
                  ),
                  const SizedBox(height: TastySpacing.stackMd),
                  if (OfferZoneRules.banners(_filter)) const HomeAdCarousel(),
                  if (empty && loading)
                    const Padding(
                      padding: EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                      child: PlaceholderList(count: 4),
                    )
                  else if (empty)
                    _Empty(filter: _filter)
                  else ...[
                    if (restaurants.isNotEmpty) ...[
                      _Heading(tr('Restaurant offers')),
                      for (final r in restaurants)
                        Padding(
                          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackMd),
                          child: DealRestaurantRow(restaurant: r),
                        ),
                    ],
                    if (vouchers.isNotEmpty) ...[
                      _Heading(tr('Your vouchers')),
                      for (final v in vouchers)
                        Padding(
                          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackMd),
                          child: _VoucherCard(code: v, onTap: () => _openVoucher(context, v)),
                        ),
                    ],
                    if (deals.isNotEmpty) ...[
                      _Heading(tr('Meal deals')),
                      for (final d in deals)
                        Padding(
                          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackMd),
                          child: _MealDealCard(deal: d, onTap: () => _openBranch(context, d.branchId)),
                        ),
                    ],
                  ],
                ],
              ),
            ),
          );
        },
      ),
    );
  }
}

class _Heading extends StatelessWidget {
  const _Heading(this.label);
  final String label;

  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackSm, TastySpacing.marginPage, TastySpacing.stackSm),
        child: Text(label, style: Theme.of(context).textTheme.titleMedium),
      );
}

class _Empty extends StatelessWidget {
  const _Empty({required this.filter});
  final OfferZoneFilter filter;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      key: const Key('offer-zone-empty'),
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      child: Column(
        children: [
          const SizedBox(height: TastySpacing.sectionGap),
          Icon(Icons.local_offer_outlined, size: 40, color: scheme.onSurfaceVariant),
          const SizedBox(height: TastySpacing.stackSm),
          Text(
            filter == OfferZoneFilter.all ? tr('No offers near you right now') : tr('Nothing here with this filter'),
            textAlign: TextAlign.center,
            style: text.titleMedium,
          ),
          const SizedBox(height: TastySpacing.stackSm),
          Text(
            tr('Deals from restaurants that deliver to you will show up here.'),
            textAlign: TextAlign.center,
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ],
      ),
    );
  }
}

class _VoucherCard extends StatelessWidget {
  const _VoucherCard({required this.code, required this.onTap});
  final MyDiscountCode code;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final where = code.restaurantName;
    return Material(
      key: Key('offer-voucher-${code.code}'),
      color: scheme.secondaryContainer,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            children: [
              Icon(Icons.confirmation_number_outlined, color: scheme.onSecondaryContainer),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(code.label, style: text.titleSmall?.copyWith(color: scheme.onSecondaryContainer)),
                    Text(
                      where == null || where.isEmpty ? tr('Code {code}', {'code': code.code}) : tr('Code {code} · {restaurant}', {'code': code.code, 'restaurant': where}),
                      style: text.bodySmall?.copyWith(color: scheme.onSecondaryContainer),
                    ),
                  ],
                ),
              ),
              Icon(Icons.chevron_right, color: scheme.onSecondaryContainer),
            ],
          ),
        ),
      ),
    );
  }
}

class _MealDealCard extends StatelessWidget {
  const _MealDealCard({required this.deal, required this.onTap});
  final MealDeal deal;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Material(
      key: Key('offer-meal-${deal.id}'),
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: InkWell(
        borderRadius: TastyRadii.cardRadius,
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(Icons.lunch_dining_outlined, color: scheme.onSurface, size: 32),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(deal.name, style: text.titleSmall, maxLines: 2, overflow: TextOverflow.ellipsis),
                    Text(
                      Restaurant.labelWithBranch(deal.restaurantName, deal.branchName),
                      style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                    if (deal.items.isNotEmpty)
                      Text(
                        deal.items.join(' · '),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                      ),
                    const SizedBox(height: 6),
                    Wrap(
                      spacing: 8,
                      crossAxisAlignment: WrapCrossAlignment.center,
                      children: [
                        Text(formatMoney(deal.priceCentimes, deal.currency), style: text.titleSmall?.copyWith(color: scheme.onSurface)),
                        if (deal.separatePriceCentimes > deal.priceCentimes)
                          Text(
                            formatMoney(deal.separatePriceCentimes, deal.currency),
                            style: text.bodySmall?.copyWith(decoration: TextDecoration.lineThrough, color: scheme.onSurfaceVariant),
                          ),
                        Text(
                          tr('Save {amount}', {'amount': formatMoney(deal.savingCentimes, deal.currency)}),
                          key: Key('offer-meal-saving-${deal.id}'),
                          style: text.labelMedium?.copyWith(color: scheme.tertiary, fontWeight: FontWeight.w700),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
