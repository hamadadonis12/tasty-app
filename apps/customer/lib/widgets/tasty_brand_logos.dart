import 'package:flutter/material.dart';
import '../l10n/tr.dart';

/// Every official brand logo bundled with the customer app.
///
/// The files are extracted from the partners' own logo sheet (`LOGOS.pdf`) and
/// stored under `assets/logos/` as **local assets**, so branding renders with
/// no network. They also stand in for a restaurant without photos (see
/// [TastyBrandPlaceholder]).
///
/// Identity is keyed by the stable restaurant **id**, never by display name:
/// the names carry typographic apostrophes (`Shawar’Mama`, `N’ice Cream`) and
/// must be free to change without breaking a lookup.
class TastyLogoAssets {
  TastyLogoAssets._();

  static const String _dir = 'assets/logos';

  /// The TastyLife product mark. Brand chrome only — it is never a
  /// restaurant's logo. See [logoForRestaurant].
  static const String tastyLife = '$_dir/tasty-life.png';

  // ── Restaurant marks ──
  static const String burgerLab = '$_dir/burger-lab.png';
  static const String shawarMama = '$_dir/shawar-mama.png';
  static const String niceCream = '$_dir/nice-cream.png';
  static const String chocolateSarayi = '$_dir/chocolate-sarayi.png';

  /// Extracted and preserved from the partner logo sheet, but **not** wired to
  /// a storefront: Eric Kayser is not part of the four-restaurant demo
  /// catalogue and has no menu or pricing data. Displaying it would imply a
  /// partner the demo cannot actually order from.
  static const String ericKayser = '$_dir/eric-kayser.png';

  /// Restaurant id → logo asset. The only mapping in the app; a card, a
  /// detail header or a test all resolve through here.
  static const Map<String, String> byRestaurantId = <String, String>{
    'burger-lab': burgerLab,
    'shawarmaman': shawarMama,
    'nice-cream': niceCream,
    'chocolate-sarayi': chocolateSarayi,
  };

  /// Logo for [restaurantId], or null when that storefront has none.
  static String? logoForRestaurant(String restaurantId) =>
      byRestaurantId[restaurantId];

  /// Every registered file, so a test can assert each one is bundled.
  static const List<String> all = <String>[
    tastyLife,
    burgerLab,
    shawarMama,
    niceCream,
    chocolateSarayi,
    ericKayser,
  ];
}

/// The shared brand-logo renderer: one place that knows how a logo is sized,
/// fitted, clipped and labelled.
///
/// Always [BoxFit.contain] with internal padding, so a wide wordmark
/// (`N’ice Cream`) and a square mark (`Burger Lab`) both sit inside the same
/// badge without being cropped or stretched.
class BrandLogo extends StatelessWidget {
  const BrandLogo({
    super.key,
    required this.asset,
    required this.size,
    required this.semanticLabel,
    this.padding = 4,
    this.background,
    this.borderRadius,
    this.fallback,
    this.url,
  });

  /// Bundled asset path from [TastyLogoAssets]; empty for none.
  final String asset;

  /// The logo the restaurant uploaded (https), shown instead of [asset]
  /// when there is one. If it cannot be loaded, [asset] is shown.
  final String? url;

  /// Side length of the square badge in logical pixels.
  final double size;

  /// Spoken label, e.g. `Burger Lab logo`.
  final String semanticLabel;

  /// Breathing room so a full-width wordmark is not clipped by the badge edge.
  final double padding;

  final Color? background;
  final BorderRadius? borderRadius;

  /// Shown when the asset cannot be decoded. Defaults to a neutral mark.
  final Widget? fallback;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final radius = borderRadius ?? BorderRadius.circular(size * 0.28);
    return Semantics(
      label: semanticLabel,
      image: true,
      child: Container(
        width: size,
        height: size,
        padding: EdgeInsets.all(padding),
        decoration: BoxDecoration(
          // A light plate keeps dark wordmarks legible on any surface, and the
          // partner marks are drawn for light backgrounds.
          color: background ?? Colors.white,
          borderRadius: radius,
          border: Border.all(color: scheme.outlineVariant.withValues(alpha: 0.5)),
        ),
        clipBehavior: Clip.antiAlias,
        child: url != null
            ? Image.network(
                url!,
                fit: BoxFit.contain,
                excludeFromSemantics: true,
                errorBuilder: (context, _, _) => _bundled(scheme),
              )
            : _bundled(scheme),
      ),
    );
  }

  /// The bundled logo, or a neutral mark when there is none.
  Widget _bundled(ColorScheme scheme) {
    final missing = fallback ??
        Icon(
          Icons.storefront,
          size: size * 0.5,
          color: scheme.onSurfaceVariant,
        );
    if (asset.isEmpty) return missing;
    return Image.asset(
      asset,
      fit: BoxFit.contain,
      // Labelled by the Semantics wrapper above; a second label here would
      // make screen readers announce the logo twice.
      excludeFromSemantics: true,
      errorBuilder: (context, _, _) => missing,
    );
  }
}

/// A restaurant's official logo badge, resolved from its **id**.
///
/// Renders nothing when the storefront has no registered logo, so a future
/// restaurant without artwork degrades to the previous layout instead of
/// showing a broken tile.
class RestaurantLogoBadge extends StatelessWidget {
  const RestaurantLogoBadge({
    super.key,
    required this.restaurantId,
    required this.restaurantName,
    this.size = 38,
    this.logoUrl,
  });

  /// The logo the restaurant uploaded (owner request, like HungerStation).
  /// Wins over the bundled one; null for none.
  final String? logoUrl;

  /// The stable key the logo is registered under.
  ///
  /// For a storefront that came from the backend this is its asset key, not
  /// its database id - the artwork is bundled with the app and the backend has
  /// never heard of it. Still an identifier either way: never the name, which
  /// gets edited and would take the logo with it.
  final String restaurantId;

  /// Used only for the semantic label — never for identity.
  final String restaurantName;

  /// 36–40 reads clearly beside the price tier without crowding the card.
  final double size;

  @override
  Widget build(BuildContext context) {
    final asset = TastyLogoAssets.logoForRestaurant(restaurantId);
    if (asset == null && logoUrl == null) return const SizedBox.shrink();
    return BrandLogo(
      asset: asset ?? '',
      url: logoUrl,
      size: size,
      semanticLabel: tr('{restaurantName} logo', {'restaurantName': restaurantName}),
    );
  }
}

/// The official TastyLife mark for app chrome (welcome + splash).
///
/// The wordmark is black ink over an orange bowl, drawn for light
/// backgrounds. On the dark welcome screen it therefore sits on its own light
/// plate rather than being recoloured — the logo itself is never altered.
class TastyLifeBrandMark extends StatelessWidget {
  const TastyLifeBrandMark({
    super.key,
    this.width = 100,
    this.onDarkBackground = false,
  });

  /// Target width; the logo keeps its own aspect ratio inside it.
  final double width;

  /// Adds the light plate needed for contrast over dark artwork.
  final bool onDarkBackground;

  @override
  Widget build(BuildContext context) {
    final logo = Image.asset(
      TastyLogoAssets.tastyLife,
      width: width,
      fit: BoxFit.contain,
      excludeFromSemantics: true,
      errorBuilder: (context, _, _) => SizedBox(
        width: width,
        child: Text(
          'TastyLife',
          style: Theme.of(context).textTheme.titleLarge?.copyWith(
                color: onDarkBackground ? Colors.white : null,
              ),
        ),
      ),
    );
    return Semantics(
      label: 'TastyLife',
      image: true,
      child: onDarkBackground
          ? Container(
              padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
              decoration: BoxDecoration(
                color: Colors.white,
                borderRadius: BorderRadius.circular(16),
              ),
              child: logo,
            )
          : logo,
    );
  }
}
