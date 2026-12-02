import 'package:flutter/material.dart';

/// Renders restaurant and menu photography.
///
/// Every food image in the customer journey is a **local asset** under
/// `assets/restaurants/`, so the ordering flow renders identically on a slow
/// or offline connection — the QA sweep flagged blank heroes while remote
/// Unsplash images loaded.
///
/// Use this instead of [Image.asset] or [Image.network] directly: it keeps the
/// fit, the placeholder and the failure state consistent, and it is the single
/// place that knows food images are assets.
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
  });

  /// Asset path, e.g. `assets/restaurants/cheese-burger-ek.jpg`.
  final String path;

  final double? width;
  final double? height;

  /// Defaults to [BoxFit.cover] so a photo fills its frame without distortion.
  final BoxFit fit;

  /// Lets a caller bias the crop — food is rarely centred in the frame.
  final Alignment alignment;

  final BorderRadius? borderRadius;
  final String? semanticLabel;

  /// Optional bespoke failure widget. Defaults to a neutral plate icon.
  final ImageErrorWidgetBuilder? errorBuilder;

  bool get _isAsset => path.startsWith('assets/');

  @override
  Widget build(BuildContext context) {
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

  Widget _fallback(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      width: width,
      height: height,
      color: scheme.surfaceContainerHighest,
      alignment: Alignment.center,
      child: Icon(
        Icons.restaurant_menu,
        color: scheme.onSurfaceVariant,
        size: 24,
      ),
    );
  }
}

/// Every restaurant/menu asset, so tests can assert each one exists and the
/// catalogue can reference them without stringly-typed typos.
class TastyFoodAssets {
  TastyFoodAssets._();

  static const String _dir = 'assets/restaurants';

  // Burger Lab
  static const boneInWings = '$_dir/bone-in-wings.jpg';
  static const bonelessWings = '$_dir/boneless-wings.jpg';
  static const buffaloChickenSalad = '$_dir/buffalo-chicken-salad.jpg';
  static const cheeseBurgerEk = '$_dir/cheese-burger-ek.jpg';
  static const cheeseBurger = '$_dir/cheese-burger.jpg';
  static const crispyChickenBurger = '$_dir/crispy-chicken-burger.jpg';
  static const swissMushroomBurger = '$_dir/swiss-mushroom-burger.jpg';

  // Shawar’Mama
  static const plateauMixShawarma = '$_dir/plateau-mix-shawarma.jpg';
  static const pouletGrilleRiz = '$_dir/poulet-grille-avec-des-riz.jpg';
  static const saladeDeSaumon = '$_dir/salade-de-saumon.jpg';
  static const sandwichShawarmaPoulet = '$_dir/sandwich-shawarma-poulet.jpg';
  static const sandwichAuChimichurri = '$_dir/sandwich-au-chimichurri.jpg';
  static const shawarmaBoeufRiz =
      '$_dir/shawarma-de-boeuf-sur-son-lit-de-riz.jpg';
  static const tartineHalloumi = '$_dir/tartine-halloumi.jpg';
  static const tacosALaViande = '$_dir/tacos-a-la-viande.jpg';

  // N’ice Cream
  static const specialeAuxPistaches = '$_dir/speciale-aux-pistaches.jpg';
  static const tacosGlaces = '$_dir/tacos-glaces.jpg';

  // Chocolate Sarayi
  static const crepeAuChocolat = '$_dir/crepe-au-chocolat.jpg';
  static const crepeFettuccineCrunch = '$_dir/crepe-fettuccine-crunch.jpg';
  static const crepeRouleeAuxSpeculoos = '$_dir/crepe-roulee-aux-speculoos.jpg';
  static const gaufreAuxSpeculoos = '$_dir/gaufre-aux-speculoos.jpg';
  static const gaufreSpeciale = '$_dir/gaufre-speciale.jpg';
  static const gaufresAuxOreos = '$_dir/gaufres-aux-oreos.jpg';
  static const painAuChocolat = '$_dir/pain-au-chocolat.jpg';
  static const pancakeCrunch = '$_dir/pancake-crunch.jpg';
  static const saintHonore = '$_dir/saint-honore.jpg';

  /// Photography by the asset key the backend carries for each menu item.
  ///
  /// The join between a backend menu row and the picture that belongs to it.
  /// Keyed, not name-matched: a display name is presentation - it gets edited,
  /// re-cased and translated - and matching on one means the photograph
  /// silently disappears the day somebody fixes an apostrophe.
  ///
  /// An item with no entry renders without a photograph rather than with
  /// somebody else's.
  static const Map<String, String> byAssetKey = <String, String>{
    'bl-cheese-burger-ek': cheeseBurgerEk,
    'bl-cheese-burger': cheeseBurger,
    'bl-swiss-mushroom-burger': swissMushroomBurger,
    'bl-crispy-chicken-burger': crispyChickenBurger,
    'bl-bone-in-wings': boneInWings,
    'bl-boneless-wings': bonelessWings,
    'bl-buffalo-chicken-salad': buffaloChickenSalad,
    'sm-plateau-mix-shawarma': plateauMixShawarma,
    'sm-shawarma-boeuf-riz': shawarmaBoeufRiz,
    'sm-poulet-grille-riz': pouletGrilleRiz,
    'sm-sandwich-shawarma-poulet': sandwichShawarmaPoulet,
    'sm-sandwich-chimichurri': sandwichAuChimichurri,
    'sm-tacos-a-la-viande': tacosALaViande,
    'sm-tartine-halloumi': tartineHalloumi,
    'sm-salade-de-saumon': saladeDeSaumon,
    'nc-tacos-glaces': tacosGlaces,
    'nc-speciale-aux-pistaches': specialeAuxPistaches,
    'cs-crepe-au-chocolat': crepeAuChocolat,
    'cs-crepe-fettuccine-crunch': crepeFettuccineCrunch,
    'cs-crepe-roulee-speculoos': crepeRouleeAuxSpeculoos,
    'cs-gaufre-aux-speculoos': gaufreAuxSpeculoos,
    'cs-gaufre-speciale': gaufreSpeciale,
    'cs-gaufres-aux-oreos': gaufresAuxOreos,
    'cs-pancake-crunch': pancakeCrunch,
    'cs-pain-au-chocolat': painAuChocolat,
    'cs-saint-honore': saintHonore,
  };

  static String? forAssetKey(String? key) => key == null ? null : byAssetKey[key];

  /// All 26 assets, in catalogue order.
  static const List<String> all = [
    boneInWings,
    bonelessWings,
    buffaloChickenSalad,
    cheeseBurgerEk,
    cheeseBurger,
    crispyChickenBurger,
    swissMushroomBurger,
    plateauMixShawarma,
    pouletGrilleRiz,
    saladeDeSaumon,
    sandwichShawarmaPoulet,
    sandwichAuChimichurri,
    shawarmaBoeufRiz,
    tartineHalloumi,
    tacosALaViande,
    specialeAuxPistaches,
    tacosGlaces,
    crepeAuChocolat,
    crepeFettuccineCrunch,
    crepeRouleeAuxSpeculoos,
    gaufreAuxSpeculoos,
    gaufreSpeciale,
    gaufresAuxOreos,
    painAuChocolat,
    pancakeCrunch,
    saintHonore,
  ];
}
