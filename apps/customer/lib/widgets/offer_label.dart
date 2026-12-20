import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../domain/models/browse_models.dart';
import '../l10n/tr.dart';
import 'sheet_header.dart';
import 'restaurant_facts.dart';

/// The offer label on a restaurant row and in the menu header
/// (HungerStation plan F4): the best offer's label ("20% off"), with "+1"
/// when there are more. A tap opens the conditions. Nothing at all when the
/// restaurant has no offer: an empty chip would promise something.
class OfferLabel extends StatelessWidget {
  const OfferLabel({super.key, required this.offers, this.maxLines});

  final List<StorefrontOffer> offers;

  /// Caps the chip on a rail card of fixed height. Rows and the menu keep
  /// the full label, which wraps.
  final int? maxLines;

  @override
  Widget build(BuildContext context) {
    if (offers.isEmpty) return const SizedBox.shrink();

    final scheme = Theme.of(context).colorScheme;
    final first = offers.first;
    final more = offers.length - 1;

    void open() => showOffersSheet(context, offers);

    return Semantics(
      button: true,
      label: more == 0
          ? tr('Offer: {label}. Show the conditions', {'label': offerLabel(first)})
          : tr('{count} offers: {label} and more. Show the conditions', {'count': offers.length, 'label': offerLabel(first)}),
      // The InkWell's own tap is hidden with its text, so the screen
      // reader gets the tap here.
      onTap: open,
      excludeSemantics: true,
      child: InkWell(
        borderRadius: TastyRadii.fullRadius,
        onTap: open,
        // At least 44 high to tap, the chip itself smaller inside.
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: 44, minWidth: 44),
          child: Align(
            alignment: AlignmentDirectional.centerStart,
            widthFactor: 1,
            child: Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
              decoration: BoxDecoration(
                color: TastyColors.discountFor(scheme.brightness).withValues(alpha: 0.14),
                borderRadius: TastyRadii.fullRadius,
              ),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Icon(Icons.percent_rounded, size: 15, color: TastyColors.discountFor(scheme.brightness)),
                  const SizedBox(width: 6),
                  // Wraps rather than overflows at large text on a narrow phone.
                  Flexible(
                    child: Text(
                      more == 0 ? offerLabel(first) : '${offerLabel(first)}  +$more',
                      key: const Key('offer-label-text'),
                      maxLines: maxLines,
                      overflow: maxLines == null ? null : TextOverflow.ellipsis,
                      style: Theme.of(context).textTheme.labelMedium?.copyWith(
                            color: scheme.onSurface,
                            fontWeight: FontWeight.w700,
                          ),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Each offer with its conditions, in a small sheet over the page, and the
/// code to type at checkout with a button to copy it (plan F4). The menu
/// header shows a restaurant's offers; the Offers screen one, with
/// [restaurantName] saying where it is on.
Future<void> showOffersSheet(BuildContext context, List<StorefrontOffer> offers, {String? restaurantName}) {
  HapticFeedback.lightImpact();
  final scheme = Theme.of(context).colorScheme;
  final text = Theme.of(context).textTheme;
  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: false, // draws its own handle
    isScrollControlled: true,
    backgroundColor: scheme.surfaceContainerLowest,
    constraints: BoxConstraints(maxHeight: MediaQuery.sizeOf(context).height * 0.85),
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(20)),
    ),
    builder: (sheetContext) => SafeArea(
      child: Padding(
        key: const Key('offers-sheet'),
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackMd, TastySpacing.marginPage, TastySpacing.stackLg),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Center(
              child: Container(
                width: 40,
                height: 4,
                decoration: BoxDecoration(color: scheme.outlineVariant, borderRadius: TastyRadii.fullRadius),
              ),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            SheetHeader(title: tr('Offers')),
            if (restaurantName != null)
              Text(tr('At {restaurant}', {'restaurant': restaurantName}), style: text.bodyMedium),
            const SizedBox(height: TastySpacing.stackSm),
            Flexible(
              child: SingleChildScrollView(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    for (var i = 0; i < offers.length; i++) ...[
                      if (i > 0) const Divider(height: TastySpacing.stackLg),
                      Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Padding(
                            padding: const EdgeInsets.only(top: 2),
                            child: Icon(Icons.local_offer_outlined, size: 20, color: TastyColors.discountFor(scheme.brightness)),
                          ),
                          const SizedBox(width: TastySpacing.stackSm),
                          Expanded(
                            child: Text(
                              offerLabel(offers[i]),
                              key: Key('offer-$i-label'),
                              style: text.titleMedium?.copyWith(fontWeight: FontWeight.w700),
                            ),
                          ),
                        ],
                      ),
                      if (offers[i].code.isNotEmpty)
                        Padding(
                          padding: const EdgeInsets.only(top: TastySpacing.stackSm, left: 28),
                          child: _CodeToCopy(code: offers[i].code, index: i, pageContext: context),
                        ),
                      for (final condition in offerConditions(offers[i]))
                        Padding(
                          padding: const EdgeInsets.only(top: 6, left: 28),
                          child: Row(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              ExcludeSemantics(child: Text('•  ', style: text.bodyMedium)),
                              Expanded(child: Text(condition, style: text.bodyMedium)),
                            ],
                          ),
                        ),
                    ],
                  ],
                ),
              ),
            ),
          ],
        ),
      ),
    ),
  );
}

/// The code to type at checkout, and a button that copies it, closes the
/// sheet and says where to paste it.
class _CodeToCopy extends StatelessWidget {
  const _CodeToCopy({required this.code, required this.index, required this.pageContext});

  final String code;
  final int index;

  /// The page under the sheet: its messenger outlives the sheet.
  final BuildContext pageContext;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      padding: const EdgeInsets.fromLTRB(16, 6, 6, 6),
      decoration: BoxDecoration(
        color: scheme.primaryContainer.withValues(alpha: 0.4),
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.discountFor(scheme.brightness).withValues(alpha: 0.5)),
      ),
      child: Row(
        children: [
          Expanded(
            child: SelectableText(
              code,
              key: Key('offer-$index-code'),
              style: text.titleLarge?.copyWith(fontWeight: FontWeight.w800, letterSpacing: 2),
            ),
          ),
          FilledButton.tonalIcon(
            key: Key('offer-$index-copy'),
            onPressed: () async {
              await Clipboard.setData(ClipboardData(text: code));
              HapticFeedback.lightImpact();
              if (!context.mounted) return;
              Navigator.of(context).pop();
              if (!pageContext.mounted) return;
              ScaffoldMessenger.maybeOf(pageContext)?.showSnackBar(
                SnackBar(
                  content: Text(tr('Code {code} copied. Paste it at checkout.', {'code': code})),
                  behavior: SnackBarBehavior.floating,
                ),
              );
            },
            icon: const Icon(Icons.copy, size: 18),
            label: Text(tr('Copy code')),
          ),
        ],
      ),
    );
  }
}
