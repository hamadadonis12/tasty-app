import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../domain/models/catalogue_models.dart';
import '../l10n/tr.dart';
import '../models/menu_item.dart';
import '../state/app_state.dart';
import 'tasty_food_image.dart';

/// What a customer needs to know about a dish beyond its name and price
/// (audit G-125): when it is served, its allergens and dietary marks, and the
/// restaurant's extra photos. The words come from the backend, already in the
/// customer's language.
class DishDetails extends StatelessWidget {
  const DishDetails({super.key, required this.item});

  final MenuItem item;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final note = item.servingNote;

    if (note == null && item.allergens.isEmpty && item.dietary.isEmpty && item.gallery.isEmpty) {
      return const SizedBox.shrink();
    }

    return Column(
      key: const Key('dish-details'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (note != null) ...[
          const SizedBox(height: TastySpacing.stackMd),
          Row(
            children: [
              Icon(Icons.schedule, size: 16, color: scheme.onSurfaceVariant),
              const SizedBox(width: 6),
              Expanded(
                child: Text(
                  tr('Served {times}', {'times': note}),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ),
            ],
          ),
        ],
        if (item.dietary.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.stackMd),
          Wrap(
            spacing: 6,
            runSpacing: 6,
            children: [
              for (final mark in item.dietary)
                Chip(
                  label: Text(mark),
                  visualDensity: VisualDensity.compact,
                  backgroundColor: scheme.secondaryContainer,
                ),
            ],
          ),
        ],
        if (item.allergens.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.stackMd),
          Text(tr('Contains'), style: text.labelMedium),
          const SizedBox(height: 4),
          Text(
            item.allergens.join(', '),
            key: const Key('dish-allergens'),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ],
        if (item.gallery.isNotEmpty) ...[
          const SizedBox(height: TastySpacing.stackMd),
          SizedBox(
            height: 84,
            child: ListView.separated(
              scrollDirection: Axis.horizontal,
              itemCount: item.gallery.length,
              separatorBuilder: (_, _) => const SizedBox(width: 8),
              itemBuilder: (context, index) => TastyFoodImage(
                path: item.gallery[index],
                width: 84,
                height: 84,
                borderRadius: TastyRadii.lgRadius,
                semanticLabel: tr('Photo of {dish}', {'dish': item.name}),
              ),
            ),
          ),
        ],
      ],
    );
  }
}

/// The restaurant's meal deals, each at its one price (audit G-125).
///
/// Shown so customers see the offer and what is in it. Ordering a combo goes
/// through the restaurant; the basket in this version holds single dishes.
class CombosSection extends StatelessWidget {
  const CombosSection({super.key, required this.combos, this.currency = 'CDF'});

  final List<ComboDto> combos;
  final String currency;

  @override
  Widget build(BuildContext context) {
    if (combos.isEmpty) return const SizedBox.shrink();

    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Column(
      key: const Key('combos-section'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(tr('Meal deals'), style: text.titleMedium),
        const SizedBox(height: TastySpacing.stackSm),
        for (final combo in combos)
          Container(
            margin: const EdgeInsets.only(bottom: TastySpacing.stackSm),
            padding: const EdgeInsets.all(TastySpacing.stackMd),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLow,
              borderRadius: TastyRadii.lgRadius,
            ),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(combo.name, style: text.titleSmall),
                      const SizedBox(height: 2),
                      Text(
                        combo.items.join(' + '),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: 12),
                Text(formatMoney(combo.priceCentimes, currency), style: text.titleSmall),
              ],
            ),
          ),
      ],
    );
  }
}
