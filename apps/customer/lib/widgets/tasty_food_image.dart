import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import 'tasty_brand_logos.dart';

/// Renders restaurant and menu photography.
///
/// A restaurant's own photos come from the server (https). Where it has none,
/// the image is a branded placeholder - the restaurant's logo, or TastyLife's,
/// on the brand orange - and never a bundled photo of somebody else's food
/// (tracker RM-39): a demo burger standing in for a restaurant that sells
/// fish is a claim about its menu. Bundled assets are only decorative
/// category art (see [TastyCategoryArt]).
///
/// Use this instead of [Image.asset] or [Image.network] directly: it keeps the
/// fit, the placeholder and the failure state consistent.
class TastyFoodImage extends StatelessWidget {
  const TastyFoodImage({
    super.key,
    required this.path,
    this.width,
    this.height,
    this.fit = BoxFit.cover,
    this.alignment = Alignment.center,
    this.borderRadius,
    this.semanticLabel,
    this.errorBuilder,
    this.logoAsset,
  });

  /// A photo address (https), a bundled asset path, or empty for none.
  final String path;

  /// The restaurant's logo for the placeholder, when it has one bundled;
  /// TastyLife's mark otherwise.
  final String? logoAsset;

  final double? width;
  final double? height;

  /// Defaults to [BoxFit.cover] so a photo fills its frame without distortion.
  final BoxFit fit;

  /// Lets a caller bias the crop — food is rarely centred in the frame.
  final Alignment alignment;

  final BorderRadius? borderRadius;
  final String? semanticLabel;

  /// Optional bespoke failure widget. Defaults to the branded placeholder.
  final ImageErrorWidgetBuilder? errorBuilder;

  bool get _isAsset => path.startsWith('assets/');

  @override
  Widget build(BuildContext context) {
    // No photo: the branded placeholder, without a doomed network request.
    if (path.trim().isEmpty) {
      final placeholder = _fallback(context);
      if (borderRadius == null) return placeholder;
      return ClipRRect(borderRadius: borderRadius!, child: placeholder);
    }

    final image = _isAsset
        ? Image.asset(
            path,
            width: width,
            height: height,
            fit: fit,
            alignment: alignment,
            semanticLabel: semanticLabel,
            errorBuilder: errorBuilder ?? (context, _, _) => _fallback(context),
          )
        // Non-food imagery (avatars, editorial) may still be remote. Asset
        // paths must never reach here — see tasty_food_image_test.dart.
        : Image.network(
            path,
            width: width,
            height: height,
            fit: fit,
            alignment: alignment,
            semanticLabel: semanticLabel,
            errorBuilder: errorBuilder ?? (context, _, _) => _fallback(context),
          );

    if (borderRadius == null) return image;
    return ClipRRect(borderRadius: borderRadius!, child: image);
  }

  Widget _fallback(BuildContext context) => TastyBrandPlaceholder(
        width: width,
        height: height,
        logoAsset: logoAsset,
        semanticLabel: semanticLabel,
      );
}

/// A dish or restaurant without a photo: its logo (or TastyLife's) small on
/// a quiet neutral tile (tracker RM-39; the design benchmark of Dec 2026
/// replaced the full orange square, which made menus look unfinished).
class TastyBrandPlaceholder extends StatelessWidget {
  const TastyBrandPlaceholder({
    super.key,
    this.width,
    this.height,
    this.logoAsset,
    this.semanticLabel,
  });

  final double? width;
  final double? height;
  final String? logoAsset;
  final String? semanticLabel;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: semanticLabel,
      image: semanticLabel != null,
      child: Container(
        width: width,
        height: height,
        color: Theme.of(context).colorScheme.surfaceContainerHigh,
        alignment: Alignment.center,
        child: LayoutBuilder(
          builder: (context, constraints) {
            // A badge about two fifths of the shorter side, within limits, so
            // a thumbnail and a full-width header both look deliberate.
            final shortest = [
              constraints.maxWidth,
              constraints.maxHeight,
            ].where((side) => side.isFinite).fold<double>(160, (a, b) => a < b ? a : b);
            final side = (shortest * 0.42).clamp(24.0, 96.0);

            return Container(
              width: side,
              height: side,
              padding: EdgeInsets.all(side * 0.12),
              decoration: BoxDecoration(
                color: Colors.white,
                borderRadius: BorderRadius.circular(side * 0.24),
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

/// The bundled photos still in the app: decorative art for the food
/// categories on Home and Explore - never a stand-in for a restaurant's own
/// photo (RM-39). Every file under assets/restaurants/ is listed here, and a
/// test checks there are no others.
class TastyCategoryArt {
  TastyCategoryArt._();

  static const String _dir = 'assets/restaurants';

  static const List<String> all = [
    '$_dir/buffalo-chicken-salad.jpg',
    '$_dir/cheese-burger.jpg',
    '$_dir/crepe-au-chocolat.jpg',
    '$_dir/crispy-chicken-burger.jpg',
    '$_dir/pain-au-chocolat.jpg',
    '$_dir/plateau-mix-shawarma.jpg',
    '$_dir/shawarma-de-boeuf-sur-son-lit-de-riz.jpg',
    '$_dir/tacos-glaces.jpg',
  ];
}
