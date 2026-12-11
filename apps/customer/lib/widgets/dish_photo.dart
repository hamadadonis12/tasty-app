import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import 'tasty_brand_logos.dart';
import 'tasty_food_image.dart';

/// A dish's photo box on the menu and in the options sheet.
///
/// The restaurant's own photo when it has one. Otherwise its logo on a
/// plate: on the brand orange in light mode, and on the dark surface in dark
/// mode (TL-028), where a full orange box glared out of every menu row. A
/// photo that fails to load falls back to the same box, never to a light
/// grey one.
class DishPhoto extends StatelessWidget {
  const DishPhoto({super.key, required this.path, this.logoAsset, this.semanticLabel});

  final String path;
  final String? logoAsset;
  final String? semanticLabel;

  @override
  Widget build(BuildContext context) {
    if (path.trim().isEmpty) return _placeholder(context);
    return TastyFoodImage(
      path: path,
      logoAsset: logoAsset,
      fit: BoxFit.cover,
      semanticLabel: semanticLabel,
      errorBuilder: (context, _, _) => _placeholder(context),
    );
  }

  Widget _placeholder(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    if (!dark) return TastyBrandPlaceholder(logoAsset: logoAsset, semanticLabel: semanticLabel);
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      label: semanticLabel,
      image: semanticLabel != null,
      child: Container(
        key: const Key('dish-photo-dark'),
        color: scheme.surfaceContainerHigh,
        alignment: Alignment.center,
        child: LayoutBuilder(
          builder: (context, constraints) {
            final shortest = [constraints.maxWidth, constraints.maxHeight]
                .where((side) => side.isFinite)
                .fold<double>(160, (a, b) => a < b ? a : b);
            final side = (shortest * 0.42).clamp(24.0, 96.0);
            return Container(
              width: side,
              height: side,
              padding: EdgeInsets.all(side * 0.12),
              decoration: BoxDecoration(
                // The partner marks are drawn for a light plate.
                color: Colors.white,
                borderRadius: BorderRadius.circular(side * 0.24),
                border: Border.all(color: TastyColors.primary.withValues(alpha: 0.6), width: 1.5),
              ),
              child: Image.asset(
                logoAsset ?? TastyLogoAssets.tastyLife,
                fit: BoxFit.contain,
                excludeFromSemantics: true,
                errorBuilder: (context, _, _) => const Icon(Icons.restaurant_menu, color: TastyColors.primary),
              ),
            );
          },
        ),
      ),
    );
  }
}
