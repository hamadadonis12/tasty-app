import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/plus_models.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../session/customer_services.dart';
import 'plus_screen.dart';

/// A day as dd/mm/yyyy, read the same way in French and English.
String plusDate(DateTime at) =>
    '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')}/${at.year}';

/// The small "Plus" mark beside a member's name or balance.
class PlusBadge extends StatelessWidget {
  const PlusBadge({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Semantics(
      label: tr('TastyLife Plus member'),
      child: Container(
        key: const Key('plus-badge'),
        padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
        decoration: BoxDecoration(
          color: scheme.tertiary,
          borderRadius: TastyRadii.fullRadius,
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.workspace_premium, size: 14, color: scheme.onTertiary),
            const SizedBox(width: 4),
            ExcludeSemantics(
              child: Text(
                'Plus',
                style: text.labelSmall?.copyWith(color: scheme.onTertiary, fontWeight: FontWeight.w800),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// TastyLife Plus on the Points page and on Profile: for a member, their
/// plan and its end date; for anybody else, what it gives and the way in.
/// Opens the Plus page. Says nothing when the app has no Plus to show.
class PlusCard extends StatefulWidget {
  const PlusCard({super.key});

  @override
  State<PlusCard> createState() => _PlusCardState();
}

class _PlusCardState extends State<PlusCard> {
  @override
  void initState() {
    super.initState();
    final plus = CustomerServices.instance.plus;
    if (plus != null && plus.overview == null && !plus.isLoading) plus.load();
  }

  @override
  Widget build(BuildContext context) {
    final plus = CustomerServices.instance.plus;
    if (plus == null) return const SizedBox.shrink();

    return ListenableBuilder(
      listenable: plus,
      builder: (context, _) {
        final overview = plus.overview;
        if (plus.isGuest || overview == null) return const SizedBox.shrink();
        // No plan offered and no membership: nothing to show yet.
        if (overview.plans.isEmpty && overview.subscription == null) return const SizedBox.shrink();

        final scheme = Theme.of(context).colorScheme;
        final text = Theme.of(context).textTheme;
        final sub = overview.subscription;
        final member = overview.isMember;
        final cheapest = overview.plans.isEmpty
            ? null
            : overview.plans.reduce((a, b) => a.priceMinor <= b.priceMinor ? a : b);

        final String subtitle;
        if (member && sub != null) {
          final end = sub.endsAt == null ? '' : plusDate(sub.endsAt!);
          subtitle = sub.renews
              ? tr('Renews on {date}', {'date': end})
              : tr('Free delivery and extra points until {date}', {'date': end});
        } else if (sub != null && sub.isWaitingForPayment) {
          subtitle = tr('Approve the payment on your phone to start.');
        } else if (cheapest != null && cheapest.freeDelivery) {
          subtitle = tr('Free delivery and extra points from {price}', {'price': formatMoney(cheapest.priceMinor, cheapest.currency)});
        } else {
          subtitle = tr('Extra points on every order');
        }

        return Material(
          key: const Key('plus-card'),
          color: scheme.tertiaryContainer,
          borderRadius: TastyRadii.cardRadius,
          clipBehavior: Clip.antiAlias,
          child: InkWell(
            onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const PlusScreen())),
            child: Padding(
              padding: const EdgeInsets.all(TastySpacing.gutterCard),
              child: Row(
                children: [
                  Icon(Icons.workspace_premium, color: scheme.onTertiaryContainer, size: 32),
                  const SizedBox(width: TastySpacing.stackMd),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Wrap(
                          spacing: 8,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          children: [
                            Text(
                              'TastyLife Plus',
                              style: text.titleMedium?.copyWith(color: scheme.onTertiaryContainer, fontWeight: FontWeight.w800),
                            ),
                            if (member) const PlusBadge(),
                          ],
                        ),
                        const SizedBox(height: 4),
                        Text(subtitle, style: text.bodySmall?.copyWith(color: scheme.onTertiaryContainer)),
                      ],
                    ),
                  ),
                  Icon(Icons.chevron_right, color: scheme.onTertiaryContainer),
                ],
              ),
            ),
          ),
        );
      },
    );
  }
}

/// What a plan gives, one line each, in the customer's words.
List<String> plusBenefitLines(PlusPlanInfo plan) => [
      if (plan.freeDelivery)
        plan.freeDeliveryMinOrderMinor != null && plan.freeDeliveryMinOrderMinor! > 0
            ? tr('Free delivery on orders of {amount} or more', {'amount': formatMoney(plan.freeDeliveryMinOrderMinor!, 'CDF')})
            : tr('Free delivery on your orders'),
      if (plan.freeDelivery && plan.freeDeliveriesPerMonth != null)
        tr('Up to {count} free deliveries a month', {'count': plan.freeDeliveriesPerMonth}),
      if (plan.freeDelivery && plan.limitedArea) tr('Free delivery in some areas only'),
      if (plan.pointsMultiplierPercent > 100)
        tr('{times}× the points on every order', {'times': _times(plan.pointsMultiplierPercent)}),
      ?plan.otherPerks,
    ];

String _times(int percent) {
  final value = percent / 100;
  final text = value == value.truncateToDouble() ? value.toStringAsFixed(0) : value.toStringAsFixed(1);
  return AppLocale.active == 'en' ? text : text.replaceAll('.', ',');
}
