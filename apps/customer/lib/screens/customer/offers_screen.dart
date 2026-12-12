import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/browse_models.dart';
import '../../domain/models/branch_status.dart';
import '../../features/catalogue/branch_state_label.dart';
import '../../features/session/customer_services.dart';
import '../../features/session/customer_session.dart';
import '../../l10n/tr.dart';
import '../../models/restaurant.dart';
import '../../widgets/restaurant_facts.dart';
import '../../widgets/skeleton.dart';
import '../../widgets/tasty_brand_logos.dart';
import 'restaurant_detail_screen.dart';

/// "Offers" (customer app "Deals"): every restaurant that reaches the
/// customer and has something on - an advertised discount code, free
/// delivery, or a promotion - best deal first.
///
/// Opens on what the restaurant list already knows and reads the server's
/// own ranking behind it, so it is never a blank page.
class OffersScreen extends StatefulWidget {
  const OffersScreen({super.key});

  @override
  State<OffersScreen> createState() => _OffersScreenState();
}

class _OffersScreenState extends State<OffersScreen> {
  @override
  void initState() {
    super.initState();
    CustomerServices.instance.browse.refreshOffers();
  }

  Future<void> _refresh() async {
    final services = CustomerServices.instance;
    await Future.wait<void>([
      services.catalogue.refreshAll(),
      services.browse.refreshOffers(),
    ]);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final services = CustomerServices.instance;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Offers'))),
      body: ListenableBuilder(
        listenable: Listenable.merge([services.browse, services.catalogue]),
        builder: (context, _) {
          final deals = services.browse.offers;
          final loading = services.catalogue.status == DiscoveryStatus.loading || services.browse.offersLoading;

          if (deals.isEmpty && loading) {
            return ListView(
              padding: const EdgeInsets.only(top: TastySpacing.stackMd),
              children: const [SkeletonRestaurantList(count: 5)],
            );
          }

          return RefreshIndicator(
            onRefresh: _refresh,
            child: deals.isEmpty
                ? ListView(
                    padding: const EdgeInsets.all(TastySpacing.marginPage),
                    children: [
                      const SizedBox(height: TastySpacing.sectionGap),
                      Icon(Icons.local_offer_outlined, size: 40, color: scheme.onSurfaceVariant),
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(
                        tr('No offers near you right now'),
                        key: const Key('offers-empty'),
                        textAlign: TextAlign.center,
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(
                        tr('Deals from restaurants that deliver to you will show up here.'),
                        textAlign: TextAlign.center,
                        style: Theme.of(context).textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                    ],
                  )
                : ListView.separated(
                    key: const Key('offers-list'),
                    physics: const AlwaysScrollableScrollPhysics(),
                    padding: EdgeInsets.fromLTRB(
                      TastySpacing.marginPage,
                      TastySpacing.stackMd,
                      TastySpacing.marginPage,
                      TastySpacing.stackLg + MediaQuery.viewPaddingOf(context).bottom,
                    ),
                    itemCount: deals.length,
                    separatorBuilder: (_, _) => const SizedBox(height: TastySpacing.stackMd),
                    itemBuilder: (context, i) => DealRestaurantRow(restaurant: deals[i]),
                  ),
          );
        },
      ),
    );
  }
}

/// A restaurant with its deals spelled out: every advertised code, free
/// delivery, a promotion; then the rating, time and fee.
class DealRestaurantRow extends StatelessWidget {
  const DealRestaurantRow({super.key, required this.restaurant});

  final Restaurant restaurant;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final r = restaurant;

    return Material(
      key: Key('deal-${r.id}'),
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onTap: () {
          HapticFeedback.lightImpact();
          Navigator.of(context).push(MaterialPageRoute(builder: (_) => RestaurantDetailScreen(restaurant: r)));
        },
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              RestaurantLogoBadge(restaurantId: r.assetKey ?? r.id, restaurantName: r.name, size: 56),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(r.name, style: text.titleSmall, maxLines: 2, overflow: TextOverflow.ellipsis),
                    if (r.cuisine.isNotEmpty)
                      Text(
                        r.cuisine,
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    const SizedBox(height: 6),
                    Wrap(
                      spacing: 6,
                      runSpacing: 6,
                      children: [
                        for (final offer in r.offers)
                          GestureDetector(
                            onTap: () => showOfferSheet(context, offer, restaurant: r),
                            child: DealPill(label: offerLabel(offer)),
                          ),
                        // The restaurant's own offers (close-out): no code,
                        // taken off at checkout.
                        for (final deal in r.deals)
                          GestureDetector(
                            key: Key('deal-${r.id}-${deal.id}'),
                            onTap: () => showDealSheet(context, deal, restaurant: r),
                            child: DealPill(
                              label: dealLabel(deal),
                              icon: deal.isFreeDelivery ? Icons.pedal_bike : Icons.local_offer_outlined,
                            ),
                          ),
                        if (r.freeDelivery && !r.deals.any((d) => d.isFreeDelivery))
                          DealPill(label: tr('Free delivery'), icon: Icons.pedal_bike),
                        if (r.promoted && r.offers.isEmpty && r.deals.isEmpty && !r.freeDelivery)
                          DealPill(label: tr('Featured'), icon: Icons.auto_awesome_outlined),
                      ],
                    ),
                    const SizedBox(height: 6),
                    if (r.status.state != BranchState.open) ...[
                      BranchStateChip(status: r.status),
                      const SizedBox(height: 4),
                    ],
                    RestaurantFactsLine(restaurant: r),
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

/// A restaurant's own offer, in full (close-out): what it gives, where, its
/// conditions in the server's words, and that no code is needed.
Future<void> showDealSheet(BuildContext context, RestaurantDeal deal, {Restaurant? restaurant}) {
  HapticFeedback.selectionClick();
  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: true,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (sheetContext) {
      final scheme = Theme.of(sheetContext).colorScheme;
      final text = Theme.of(sheetContext).textTheme;
      final lines = [...deal.conditions, tr('No code needed: it is taken off at checkout.')];
      return SingleChildScrollView(
        key: const Key('deal-sheet'),
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackLg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              deal.headline.isEmpty ? dealLabel(deal) : deal.headline,
              style: text.headlineSmall?.copyWith(color: scheme.primary, fontWeight: FontWeight.w800),
            ),
            if (restaurant != null) ...[
              const SizedBox(height: 4),
              Text(tr('At {restaurant}', {'restaurant': restaurant.name}), style: text.bodyMedium),
            ],
            const SizedBox(height: TastySpacing.stackMd),
            for (final line in lines)
              Padding(
                padding: const EdgeInsets.only(bottom: 6),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(Icons.check_circle_outline, size: 18, color: scheme.onSurfaceVariant),
                    const SizedBox(width: 8),
                    Expanded(child: Text(line, style: text.bodyMedium)),
                  ],
                ),
              ),
          ],
        ),
      );
    },
  );
}

/// One offer, in full (plan F4): what it takes off, the code to type at
/// checkout with a button to copy it, and its conditions in plain words.
Future<void> showOfferSheet(BuildContext context, StorefrontOffer offer, {Restaurant? restaurant}) {
  HapticFeedback.selectionClick();
  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: true,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (sheetContext) {
      final scheme = Theme.of(sheetContext).colorScheme;
      final text = Theme.of(sheetContext).textTheme;
      return SingleChildScrollView(
        key: const Key('offer-sheet'),
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackLg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(offerLabel(offer), style: text.headlineSmall?.copyWith(color: scheme.primary, fontWeight: FontWeight.w800)),
            if (restaurant != null) ...[
              const SizedBox(height: 4),
              Text(tr('At {restaurant}', {'restaurant': restaurant.name}), style: text.bodyMedium),
            ],
            const SizedBox(height: TastySpacing.stackMd),
            Container(
              padding: const EdgeInsets.fromLTRB(16, 6, 6, 6),
              decoration: BoxDecoration(
                color: scheme.primaryContainer.withValues(alpha: 0.4),
                borderRadius: TastyRadii.lgRadius,
                border: Border.all(color: scheme.primary.withValues(alpha: 0.5)),
              ),
              child: Row(
                children: [
                  Expanded(
                    child: SelectableText(
                      offer.code,
                      key: const Key('offer-code'),
                      style: text.titleLarge?.copyWith(fontWeight: FontWeight.w800, letterSpacing: 2),
                    ),
                  ),
                  FilledButton.tonalIcon(
                    key: const Key('offer-copy'),
                    onPressed: () async {
                      await Clipboard.setData(ClipboardData(text: offer.code));
                      HapticFeedback.lightImpact();
                      if (!sheetContext.mounted) return;
                      Navigator.of(sheetContext).pop();
                      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
                        SnackBar(
                          content: Text(tr('Code {code} copied. Paste it at checkout.', {'code': offer.code})),
                          behavior: SnackBarBehavior.floating,
                        ),
                      );
                    },
                    icon: const Icon(Icons.copy, size: 18),
                    label: Text(tr('Copy code')),
                  ),
                ],
              ),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            for (final line in offerConditions(offer))
              Padding(
                padding: const EdgeInsets.only(bottom: 6),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(Icons.check_circle_outline, size: 18, color: scheme.onSurfaceVariant),
                    const SizedBox(width: 8),
                    Expanded(child: Text(line, style: text.bodyMedium)),
                  ],
                ),
              ),
          ],
        ),
      );
    },
  );
}
