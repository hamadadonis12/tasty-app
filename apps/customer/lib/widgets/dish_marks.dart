import 'package:flutter/material.dart';

import '../features/account/dietary_preferences_screen.dart';
import '../l10n/tr.dart';
import '../models/menu_item.dart';

/// The allergens the signed-in customer said they avoid, or none (a guest,
/// or nothing saved yet).
Set<String> avoidedAllergens() => DietaryPreferencesStore.instance.current?.allergens ?? const <String>{};

/// Small badges under a dish in a list (QA Q1): a red "Contains Milk" when
/// the dish has an allergen the customer avoids, then its dietary marks
/// ("Halal", "Vegetarian"), in the customer's language.
///
/// Nothing at all for a dish with no marks and nothing to warn about.
class DishMarkBadges extends StatelessWidget {
  const DishMarkBadges({super.key, required this.item, this.maxMarks = 3});

  final MenuItem item;

  /// The most dietary marks shown, so a row stays one line on a small phone.
  final int maxMarks;

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: DietaryPreferencesStore.instance,
      builder: (context, _) {
        final warn = item.allergensIn(avoidedAllergens());
        if (warn.isEmpty && item.dietary.isEmpty) return const SizedBox.shrink();
        final scheme = Theme.of(context).colorScheme;
        return Padding(
          padding: const EdgeInsets.only(top: 4),
          child: Wrap(
            spacing: 4,
            runSpacing: 4,
            children: [
              if (warn.isNotEmpty)
                _Badge(
                  key: Key('dish-allergy-badge-${item.id}'),
                  icon: Icons.warning_amber_rounded,
                  label: tr('Contains {allergens}', {'allergens': warn.join(', ')}),
                  background: scheme.errorContainer,
                  foreground: scheme.onErrorContainer,
                ),
              for (final mark in item.dietary.take(maxMarks))
                _Badge(
                  label: mark,
                  background: scheme.secondaryContainer,
                  foreground: scheme.onSecondaryContainer,
                ),
            ],
          ),
        );
      },
    );
  }
}

/// A plain warning at the top of the dish sheet when the dish has an
/// allergen the customer avoids (QA Q1). Nothing otherwise.
class DishAllergyWarning extends StatelessWidget {
  const DishAllergyWarning({super.key, required this.item});

  final MenuItem item;

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: DietaryPreferencesStore.instance,
      builder: (context, _) {
        final warn = item.allergensIn(avoidedAllergens());
        if (warn.isEmpty) return const SizedBox.shrink();
        final scheme = Theme.of(context).colorScheme;
        final text = Theme.of(context).textTheme;
        return Container(
          key: const Key('dish-allergy-warning'),
          margin: const EdgeInsets.only(top: 12),
          padding: const EdgeInsets.all(12),
          decoration: BoxDecoration(
            color: scheme.errorContainer,
            borderRadius: BorderRadius.circular(12),
          ),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(Icons.warning_amber_rounded, color: scheme.onErrorContainer),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  tr('This dish contains {allergens}, which you told us you avoid.', {'allergens': warn.join(', ')}),
                  style: text.bodyMedium?.copyWith(color: scheme.onErrorContainer),
                ),
              ),
            ],
          ),
        );
      },
    );
  }
}

class _Badge extends StatelessWidget {
  const _Badge({super.key, required this.label, required this.background, required this.foreground, this.icon});

  final String label;
  final Color background;
  final Color foreground;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 2),
      decoration: BoxDecoration(color: background, borderRadius: BorderRadius.circular(999)),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (icon != null) ...[
            Icon(icon, size: 12, color: foreground),
            const SizedBox(width: 3),
          ],
          Flexible(
            child: Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: Theme.of(context).textTheme.labelSmall?.copyWith(color: foreground),
            ),
          ),
        ],
      ),
    );
  }
}
