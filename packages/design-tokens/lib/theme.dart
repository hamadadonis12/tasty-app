import 'package:flutter/cupertino.dart' show CupertinoPageTransitionsBuilder;
import 'package:flutter/foundation.dart' show defaultTargetPlatform;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'colors.dart';
import 'radii.dart';
import 'spacing.dart';
import 'typography.dart';

/// Light + dark themes built from the Stitch tokens.
///
/// `TastyTheme.defaultTheme` is kept as a getter (legacy name used by the
/// customer prototype) and now aliases [lightTheme].
class TastyTheme {
  TastyTheme._();

  /// Material 3 light scheme assembled from Stitch tokens.
  static const ColorScheme lightScheme = ColorScheme(
    brightness: Brightness.light,
    primary: TastyColors.primary,
    onPrimary: TastyColors.onPrimary,
    primaryContainer: TastyColors.primaryContainer,
    onPrimaryContainer: TastyColors.onPrimaryContainer,
    secondary: TastyColors.secondary,
    onSecondary: TastyColors.onSecondary,
    secondaryContainer: TastyColors.secondaryContainer,
    onSecondaryContainer: TastyColors.onSecondaryContainer,
    tertiary: TastyColors.tertiary,
    onTertiary: TastyColors.onTertiary,
    tertiaryContainer: TastyColors.tertiaryContainer,
    onTertiaryContainer: TastyColors.onTertiaryContainer,
    error: TastyColors.error,
    onError: TastyColors.onError,
    errorContainer: TastyColors.errorContainer,
    onErrorContainer: TastyColors.onErrorContainer,
    surface: TastyColors.surface,
    onSurface: TastyColors.onSurface,
    surfaceContainerLowest: TastyColors.surfaceContainerLowest,
    surfaceContainerLow: TastyColors.surfaceContainerLow,
    surfaceContainer: TastyColors.surfaceContainer,
    surfaceContainerHigh: TastyColors.surfaceContainerHigh,
    surfaceContainerHighest: TastyColors.surfaceContainerHighest,
    surfaceDim: TastyColors.surfaceDim,
    surfaceBright: TastyColors.surfaceBright,
    onSurfaceVariant: TastyColors.onSurfaceVariant,
    outline: TastyColors.outline,
    outlineVariant: TastyColors.outlineVariant,
    inverseSurface: TastyColors.inverseSurface,
    onInverseSurface: TastyColors.inverseOnSurface,
    inversePrimary: TastyColors.inversePrimary,
    surfaceTint: TastyColors.surfaceTint,
    scrim: TastyColors.scrim,
    shadow: TastyColors.shadow,
  );

  /// Material 3 dark scheme assembled from Stitch tokens.
  static const ColorScheme darkScheme = ColorScheme(
    brightness: Brightness.dark,
    primary: TastyColors.primaryDark,
    onPrimary: TastyColors.onPrimaryDark,
    primaryContainer: TastyColors.primaryContainerDark,
    onPrimaryContainer: TastyColors.onPrimaryContainerDark,
    secondary: TastyColors.secondaryDark,
    onSecondary: TastyColors.onSecondaryDark,
    secondaryContainer: TastyColors.secondaryContainerDark,
    onSecondaryContainer: TastyColors.onSecondaryContainerDark,
    tertiary: TastyColors.tertiaryDark,
    onTertiary: TastyColors.onTertiaryDark,
    tertiaryContainer: TastyColors.tertiaryContainerDark,
    onTertiaryContainer: TastyColors.onTertiaryContainerDark,
    error: TastyColors.errorDark,
    onError: TastyColors.onErrorDark,
    errorContainer: TastyColors.errorContainerDark,
    onErrorContainer: TastyColors.onErrorContainerDark,
    surface: TastyColors.surfaceDark,
    onSurface: TastyColors.onSurfaceDark,
    surfaceContainerLowest: TastyColors.surfaceContainerLowestDark,
    surfaceContainerLow: TastyColors.surfaceContainerLowDark,
    surfaceContainer: TastyColors.surfaceContainerDark,
    surfaceContainerHigh: TastyColors.surfaceContainerHighDark,
    surfaceContainerHighest: TastyColors.surfaceContainerHighestDark,
    surfaceDim: TastyColors.surfaceDimDark,
    surfaceBright: TastyColors.surfaceBrightDark,
    onSurfaceVariant: TastyColors.onSurfaceVariantDark,
    outline: TastyColors.outlineDark,
    outlineVariant: TastyColors.outlineVariantDark,
    inverseSurface: TastyColors.inverseSurfaceDark,
    onInverseSurface: TastyColors.inverseOnSurfaceDark,
    inversePrimary: TastyColors.inversePrimaryDark,
    surfaceTint: TastyColors.surfaceTintDark,
    scrim: TastyColors.scrim,
    shadow: TastyColors.shadow,
  );

  static ThemeData get lightTheme => _buildTheme(lightScheme);
  static ThemeData get darkTheme => _buildTheme(darkScheme);

  /// Legacy alias used by the existing customer / driver prototypes.
  static ThemeData get defaultTheme => lightTheme;

  static ThemeData _buildTheme(ColorScheme scheme) {
    final textTheme = TastyTypography.textThemeFor(scheme);
    final isDark = scheme.brightness == Brightness.dark;
    // iPhone: a pressed card or row dims a little, with no Android ripple
    // (UI audit, micro-interactions). Android keeps its ripple.
    final apple = defaultTargetPlatform == TargetPlatform.iOS || defaultTargetPlatform == TargetPlatform.macOS;

    return ThemeData(
      useMaterial3: true,
      colorScheme: scheme,
      brightness: scheme.brightness,
      scaffoldBackgroundColor: scheme.surface,
      canvasColor: scheme.surface,
      splashFactory: apple ? NoSplash.splashFactory : InkSparkle.splashFactory,
      highlightColor: apple ? scheme.onSurface.withValues(alpha: 0.06) : null,
      visualDensity: VisualDensity.standard,

      // Feel native per platform: iOS/macOS get the interactive Cupertino
      // slide + edge-swipe-back gesture; Android keeps the M3 zoom.
      pageTransitionsTheme: const PageTransitionsTheme(
        builders: {
          TargetPlatform.iOS: CupertinoPageTransitionsBuilder(),
          TargetPlatform.macOS: CupertinoPageTransitionsBuilder(),
          TargetPlatform.android: ZoomPageTransitionsBuilder(),
        },
      ),
      fontFamily: TastyTypography.uiFontFamily,
      textTheme: textTheme,
      primaryTextTheme: textTheme,

      // ---------- App bar ----------
      appBarTheme: AppBarTheme(
        backgroundColor: scheme.surface,
        foregroundColor: scheme.onSurface,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        scrolledUnderElevation: 0,
        centerTitle: false,
        titleTextStyle: textTheme.titleLarge,
        systemOverlayStyle: isDark
            ? SystemUiOverlayStyle.light
            : SystemUiOverlayStyle.dark,
      ),

      // ---------- Cards ----------
      cardTheme: CardThemeData(
        color: scheme.surfaceContainerLowest,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        shadowColor: Colors.black.withValues(alpha: 0.05),
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          borderRadius: TastyRadii.cardRadius,
          side: BorderSide(color: scheme.outlineVariant.withValues(alpha: 0.6), width: 0.5),
        ),
      ),

      // ---------- Buttons ----------
      // Height is themed; WIDTH IS NOT. These used to say
      // `minimumSize: Size.fromHeight(52)`, and `Size.fromHeight` sets the
      // width to double.infinity — so every button in the product carried a
      // minimum width of infinity. In a width-bounded parent that harmlessly
      // reads as "stretch to the container", but a Row hands its non-flex
      // children *unbounded* width, so a button dropped into one threw
      // "BoxConstraints forces an infinite width" and took its whole subtree
      // down. That single line blanked the admin command centre and caused 27
      // of the QA harness's failed render combinations.
      //
      // Full width is a layout decision, not a style one: buttons now size to
      // their content, and a screen opts a CTA into stretching with
      // [TastyButtonStyles.fullWidth] or a stretching parent.
      elevatedButtonTheme: ElevatedButtonThemeData(
        style: ElevatedButton.styleFrom(
          backgroundColor: scheme.primary,
          foregroundColor: scheme.onPrimary,
          disabledBackgroundColor: scheme.surfaceContainerHigh,
          disabledForegroundColor: scheme.onSurfaceVariant,
          elevation: 0,
          shadowColor: Colors.transparent,
          minimumSize: const Size(0, 52),
          padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 14),
          textStyle: textTheme.labelLarge,
          shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
        ),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: scheme.primary,
          foregroundColor: scheme.onPrimary,
          minimumSize: const Size(0, 52),
          padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 14),
          textStyle: textTheme.labelLarge,
          shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
        ),
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          // Secondary actions are neutral: orange is for the one main
          // action on a screen (design benchmark, Dec 2026).
          foregroundColor: scheme.onSurface,
          minimumSize: const Size(0, 52),
          side: BorderSide(color: scheme.outlineVariant),
          padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 14),
          textStyle: textTheme.labelLarge,
          shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(
          // Links and text actions read as dark text, not orange.
          foregroundColor: scheme.onSurface,
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
          textStyle: textTheme.labelLarge,
          shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
        ),
      ),

      // ---------- Inputs ----------
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: scheme.surfaceContainerLow,
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        hintStyle: textTheme.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        labelStyle: textTheme.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
        border: OutlineInputBorder(
          borderRadius: TastyRadii.mdRadius,
          borderSide: BorderSide.none,
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: TastyRadii.mdRadius,
          borderSide: BorderSide.none,
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: TastyRadii.mdRadius,
          borderSide: BorderSide(color: scheme.onSurface, width: 1.5),
        ),
        errorBorder: OutlineInputBorder(
          borderRadius: TastyRadii.mdRadius,
          borderSide: BorderSide(color: scheme.error, width: 1.5),
        ),
      ),

      // ---------- Chips ----------
      // One chip everywhere (UI audit): 13 text, orange when selected.
      chipTheme: ChipThemeData(
        backgroundColor: scheme.surfaceContainerLow,
        selectedColor: scheme.primary,
        checkmarkColor: scheme.onPrimary,
        labelStyle: textTheme.labelMedium?.copyWith(color: scheme.onSurface),
        secondaryLabelStyle:
            textTheme.labelMedium?.copyWith(color: scheme.onPrimary, fontWeight: FontWeight.w700),
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
        side: BorderSide.none,
        shape: const RoundedRectangleBorder(borderRadius: TastyRadii.fullRadius),
      ),

      // ---------- Sheets / dialogs ----------
      bottomSheetTheme: BottomSheetThemeData(
        backgroundColor: scheme.surfaceContainerLowest,
        surfaceTintColor: Colors.transparent,
        modalBackgroundColor: scheme.surfaceContainerLowest,
        modalElevation: 0,
        elevation: 0,
        // One sheet style everywhere (design benchmark, Dec 2026): a small
        // handle, 24 corners on top, the content, the action pinned below.
        showDragHandle: true,
        dragHandleSize: const Size(36, 4),
        dragHandleColor: scheme.outlineVariant,
        shape: const RoundedRectangleBorder(
          borderRadius: BorderRadius.vertical(top: Radius.circular(TastyRadii.xl)),
        ),
      ),
      dialogTheme: DialogThemeData(
        backgroundColor: scheme.surfaceContainerLowest,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        shape: const RoundedRectangleBorder(borderRadius: TastyRadii.lgRadius),
      ),

      // ---------- Navigation ----------
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: scheme.surface,
        surfaceTintColor: Colors.transparent,
        indicatorColor: scheme.primaryContainer.withValues(alpha: 0.18),
        labelTextStyle: WidgetStateProperty.resolveWith((states) {
          final selected = states.contains(WidgetState.selected);
          return textTheme.labelMedium?.copyWith(
            fontWeight: selected ? FontWeight.w600 : FontWeight.w500,
            color: selected ? scheme.primary : scheme.onSurfaceVariant,
          );
        }),
        iconTheme: WidgetStateProperty.resolveWith((states) {
          final selected = states.contains(WidgetState.selected);
          return IconThemeData(
            color: selected ? scheme.primary : scheme.onSurfaceVariant,
            size: 24,
          );
        }),
        elevation: 0,
        height: 72,
      ),

      // ---------- Dividers ----------
      dividerTheme: DividerThemeData(
        color: scheme.outlineVariant.withValues(alpha: 0.6),
        thickness: 1,
        space: TastySpacing.stackMd,
      ),

      // ---------- Snackbars ----------
      snackBarTheme: SnackBarThemeData(
        backgroundColor: scheme.inverseSurface,
        contentTextStyle: textTheme.bodyMedium?.copyWith(color: scheme.onInverseSurface),
        actionTextColor: scheme.inversePrimary,
        behavior: SnackBarBehavior.floating,
        shape: const RoundedRectangleBorder(borderRadius: TastyRadii.mdRadius),
      ),
    );
  }
}
