import 'package:flutter/material.dart';
import 'colors.dart';

/// Type ramp mirroring the Stitch design system.
///
/// One bundled family, **Plus Jakarta Sans**, for titles and body alike.
///
/// Sizes: hero 28 / title-lg 22 / section-title 17 / body-main 15 / caption-md 12.
/// Legacy names (`headline`, `title`, `bodyLg`, `caption`, `labelSm`) are
/// retained so existing app code keeps compiling — they now point at the new
/// Stitch ramp.
class TastyTypography {
  TastyTypography._();

  /// One typeface, bundled with the app (design benchmark, Dec 2026): no
  /// download on first open, no fallback flash on a slow network. The
  /// `packages/design_tokens/` prefix is how a font bundled in this package
  /// is named from any app.
  static const String fontFamily = 'packages/design_tokens/PlusJakartaSans';
  static const String displayFontFamily = fontFamily;
  static const String bodyFontFamily = fontFamily;

  static TextStyle _f({
    required double fontSize,
    double? height,
    double? letterSpacing,
    FontWeight? fontWeight,
    Color? color,
  }) =>
      TextStyle(
        fontFamily: fontFamily,
        fontSize: fontSize,
        height: height,
        letterSpacing: letterSpacing,
        fontWeight: fontWeight,
        color: color,
      );

  // Legacy field — kept so existing code that references it still compiles.
  static const String uiFontFamily = displayFontFamily;
  static const String logoFontFamily = displayFontFamily;

  // ---------- Display / titles ----------
  static TextStyle get hero => _f(
        fontSize: 28,
        height: 1.2,
        letterSpacing: -0.02 * 32,
        fontWeight: FontWeight.w700,
        color: TastyColors.onSurface,
      );

  static TextStyle get titleLg => _f(
        fontSize: 22,
        height: 1.25,
        fontWeight: FontWeight.w700,
        color: TastyColors.onSurface,
      );

  static TextStyle get sectionTitle => _f(
        fontSize: 17,
        height: 1.3,
        fontWeight: FontWeight.w600,
        color: TastyColors.onSurface,
      );

  // ---------- Body / captions ----------
  static TextStyle get bodyMain => _f(
        fontSize: 15,
        height: 1.45,
        fontWeight: FontWeight.w400,
        color: TastyColors.onSurface,
      );

  static TextStyle get bodyEmphasis => _f(
        fontSize: 15,
        height: 1.45,
        fontWeight: FontWeight.w600,
        color: TastyColors.onSurface,
      );

  static TextStyle get captionMd => _f(
        fontSize: 12,
        height: 1.35,
        letterSpacing: 0.01 * 12,
        fontWeight: FontWeight.w500,
        color: TastyColors.onSurfaceVariant,
      );

  static TextStyle get labelStrong => _f(
        fontSize: 12,
        height: 1.35,
        letterSpacing: 0.04 * 12,
        fontWeight: FontWeight.w700,
        color: TastyColors.onSurface,
      );

  // ---------- Legacy aliases (kept so existing screens render correctly) ----------
  // These MUST remain `const TextStyle` so existing code that wraps
  // `Text('...', style: TastyTypography.X)` inside a `const` Widget keeps
  // compiling. They reference font family by name only — actual font glyphs
  // come from the font bundled with this package (fonts/), so they render
  // anywhere else. Sizes upgraded from the old broken ramp (caption was 11,
  // labelSm was 9.5 — both below mobile readability bars).
  static const TextStyle headline = TextStyle(
    fontFamily: displayFontFamily,
    fontSize: 17,
    height: 1.3,
    fontWeight: FontWeight.w600,
    color: TastyColors.onSurface,
  );
  static const TextStyle title = TextStyle(
    fontFamily: bodyFontFamily,
    fontSize: 15,
    height: 1.4,
    fontWeight: FontWeight.w600,
    color: TastyColors.onSurface,
  );
  static const TextStyle bodyLg = TextStyle(
    fontFamily: bodyFontFamily,
    fontSize: 15,
    height: 1.45,
    fontWeight: FontWeight.w400,
    color: TastyColors.onSurface,
  );
  static const TextStyle caption = TextStyle(
    fontFamily: bodyFontFamily,
    fontSize: 12,
    height: 1.4,
    fontWeight: FontWeight.w500,
    color: TastyColors.onSurfaceVariant,
  );
  static const TextStyle labelSm = TextStyle(
    fontFamily: bodyFontFamily,
    fontSize: 12,
    height: 1.4,
    letterSpacing: 0.4,
    fontWeight: FontWeight.w700,
    color: TastyColors.onSurfaceVariant,
  );

  /// Full Material 3 [TextTheme] anchored on the Stitch ramp.
  ///
  /// The everyday ramp (UI audit, Dec 2026), one size per level:
  /// page title 24 (headlineSmall), app bar title 20 (titleLarge), section
  /// title 18 bold (titleMedium), card title 15 bold (titleSmall), body 14
  /// (bodyMedium; 15 for long reading, bodyLarge), details 13 grey
  /// (bodySmall), buttons 15 bold (labelLarge), chips and meta 13
  /// (labelMedium), badges 11 (labelSmall). Bold means "title or price";
  /// screens take these styles instead of typing sizes and weights.
  ///
  /// Color comes from the supplied [ColorScheme] so the same builder works
  /// for both light and dark themes.
  static TextTheme textThemeFor(ColorScheme scheme) {
    final onSurface = scheme.onSurface;
    final onSurfaceVariant = scheme.onSurfaceVariant;

    return TextTheme(
      displayLarge: _f(
        fontSize: 48,
        height: 1.1,
        letterSpacing: -1.12,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      displayMedium: _f(
        fontSize: 40,
        height: 1.12,
        letterSpacing: -0.88,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      displaySmall: _f(
        fontSize: 32,
        height: 1.15,
        letterSpacing: -0.72,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      headlineLarge: _f(
        fontSize: 28,
        height: 1.2,
        letterSpacing: -0.64,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      headlineMedium: _f(
        fontSize: 24,
        height: 1.22,
        letterSpacing: -0.4,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      headlineSmall: _f(
        fontSize: 24,
        height: 1.22,
        letterSpacing: -0.3,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      titleLarge: _f(
        fontSize: 20,
        height: 1.3,
        letterSpacing: -0.2,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      titleMedium: _f(
        fontSize: 18,
        height: 1.3,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      titleSmall: _f(
        fontSize: 15,
        height: 1.3,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      bodyLarge: _f(
        fontSize: 15,
        height: 1.45,
        fontWeight: FontWeight.w400,
        color: onSurface,
      ),
      bodyMedium: _f(
        fontSize: 14,
        height: 1.45,
        fontWeight: FontWeight.w400,
        color: onSurface,
      ),
      bodySmall: _f(
        fontSize: 13,
        height: 1.4,
        fontWeight: FontWeight.w400,
        color: onSurfaceVariant,
      ),
      labelLarge: _f(
        fontSize: 15,
        height: 1.35,
        fontWeight: FontWeight.w700,
        color: onSurface,
      ),
      labelMedium: _f(
        fontSize: 13,
        height: 1.35,
        fontWeight: FontWeight.w500,
        color: onSurfaceVariant,
      ),
      labelSmall: _f(
        fontSize: 11,
        height: 1.3,
        letterSpacing: 0.4,
        fontWeight: FontWeight.w600,
        color: onSurfaceVariant,
      ),
    );
  }
}
