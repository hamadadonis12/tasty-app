import 'dart:ui';

import 'package:flutter/material.dart';

import 'radii.dart';

/// "Liquid Glass" material tokens + reusable widgets.
///
/// Inspired by the translucent, blurred, light-refracting surfaces Apple
/// introduced in iOS 26 and that apps like WhatsApp adopted for their nav
/// chrome. These widgets layer a [BackdropFilter] blur under a translucent
/// tint, a hairline edge, and a soft top highlight so content underneath
/// shows through as frosted glass.
///
/// Everything here is theme-aware: pass nothing and the surface derives its
/// tint/border from the ambient [Brightness]. All widgets are presentational
/// (no gestures) so they compose cleanly inside bars, cards, and sheets.
class TastyGlass {
  TastyGlass._();

  // ---------- Blur strength (Gaussian sigma) ----------

  /// Light frost — search fields, small pills.
  static const double blurThin = 10;

  /// Standard frost — app bars, cards, the default.
  static const double blurRegular = 20;

  /// Heavy frost — bottom nav, modal sheets sitting over busy content.
  static const double blurThick = 32;

  // ---------- Tint (fill painted over the blur) ----------

  /// Fill gradient for the given [brightness]. A brighter top edge fading to a
  /// calmer base sells the "pane of glass catching light" look.
  static LinearGradient fillGradient(Brightness brightness, {Color? tint}) {
    final bool dark = brightness == Brightness.dark;
    final Color base = tint ?? (dark ? const Color(0xFF1C1B1B) : const Color(0xFFFFFFFF));
    return LinearGradient(
      begin: Alignment.topLeft,
      end: Alignment.bottomRight,
      colors: dark
          ? [base.withValues(alpha: 0.62), base.withValues(alpha: 0.42)]
          : [base.withValues(alpha: 0.72), base.withValues(alpha: 0.52)],
    );
  }

  /// Hairline edge colour — a bright rim reads as a glass bevel.
  static Color borderColor(Brightness brightness) =>
      brightness == Brightness.dark
          ? Colors.white.withValues(alpha: 0.14)
          : Colors.white.withValues(alpha: 0.55);

  /// Specular top highlight painted just inside the top edge.
  static Color highlightColor(Brightness brightness) =>
      brightness == Brightness.dark
          ? Colors.white.withValues(alpha: 0.10)
          : Colors.white.withValues(alpha: 0.65);

  /// Soft ambient shadow that lifts a glass panel off the content behind it.
  static List<BoxShadow> shadow(Brightness brightness) => [
        BoxShadow(
          offset: const Offset(0, 8),
          blurRadius: 28,
          color: Colors.black.withValues(
            alpha: brightness == Brightness.dark ? 0.34 : 0.10,
          ),
        ),
      ];
}

/// A frosted-glass panel: blurs whatever is behind it, then paints a
/// translucent tint, a hairline border, and a soft top highlight.
///
/// Use it for cards, floating pills, checkout bars — anything that should
/// feel like a pane of glass over the content. For full-width navigation
/// chrome prefer [GlassBar]; for an app bar use [GlassAppBar].
class GlassSurface extends StatelessWidget {
  const GlassSurface({
    super.key,
    required this.child,
    this.borderRadius = TastyRadii.xlRadius,
    this.blur = TastyGlass.blurRegular,
    this.padding = EdgeInsets.zero,
    this.tint,
    this.border = true,
    this.highlight = true,
    this.shadow = true,
  });

  final Widget child;
  final BorderRadius borderRadius;
  final double blur;
  final EdgeInsetsGeometry padding;

  /// Optional brand tint. Defaults to white (light) / near-black (dark).
  final Color? tint;
  final bool border;
  final bool highlight;
  final bool shadow;

  @override
  Widget build(BuildContext context) {
    final brightness = Theme.of(context).brightness;
    return DecoratedBox(
      decoration: BoxDecoration(
        borderRadius: borderRadius,
        boxShadow: shadow ? TastyGlass.shadow(brightness) : null,
      ),
      child: ClipRRect(
        borderRadius: borderRadius,
        child: BackdropFilter(
          filter: ImageFilter.blur(sigmaX: blur, sigmaY: blur),
          child: DecoratedBox(
            decoration: BoxDecoration(
              gradient: TastyGlass.fillGradient(brightness, tint: tint),
              borderRadius: borderRadius,
              border: border
                  ? Border.all(color: TastyGlass.borderColor(brightness), width: 1)
                  : null,
            ),
            child: Stack(
              children: [
                if (highlight)
                  Positioned(
                    top: 0,
                    left: 0,
                    right: 0,
                    child: IgnorePointer(
                      child: Container(
                        height: 1,
                        margin: const EdgeInsets.symmetric(horizontal: 1),
                        color: TastyGlass.highlightColor(brightness),
                      ),
                    ),
                  ),
                Padding(padding: padding, child: child),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Full-width glass navigation chrome (bottom nav / floating header).
///
/// Unlike [GlassSurface] it draws a single hairline on one edge instead of a
/// full border, so it reads as a bar fused to the screen edge. It is
/// safe-area aware: pass [safeAreaBottom]/[safeAreaTop] so the blur extends
/// under the home indicator / status bar while the [child] stays clear of it.
class GlassBar extends StatelessWidget {
  const GlassBar({
    super.key,
    required this.child,
    this.blur = TastyGlass.blurThick,
    this.edge = GlassBarEdge.top,
    this.safeAreaTop = false,
    this.safeAreaBottom = false,
    this.tint,
  });

  final Widget child;
  final double blur;

  /// Which edge carries the hairline separator.
  final GlassBarEdge edge;
  final bool safeAreaTop;
  final bool safeAreaBottom;
  final Color? tint;

  @override
  Widget build(BuildContext context) {
    final brightness = Theme.of(context).brightness;
    final media = MediaQuery.of(context);
    final hairline = BorderSide(color: TastyGlass.borderColor(brightness), width: 1);

    return ClipRect(
      child: BackdropFilter(
        filter: ImageFilter.blur(sigmaX: blur, sigmaY: blur),
        child: DecoratedBox(
          decoration: BoxDecoration(
            gradient: TastyGlass.fillGradient(brightness, tint: tint),
            border: Border(
              top: edge == GlassBarEdge.top ? hairline : BorderSide.none,
              bottom: edge == GlassBarEdge.bottom ? hairline : BorderSide.none,
            ),
          ),
          child: Padding(
            padding: EdgeInsets.only(
              top: safeAreaTop ? media.padding.top : 0,
              bottom: safeAreaBottom ? media.padding.bottom : 0,
            ),
            child: child,
          ),
        ),
      ),
    );
  }
}

/// Which edge of a [GlassBar] carries the hairline separator.
enum GlassBarEdge { top, bottom }

/// A glass [AppBar] drop-in. Transparent scaffold background shows through the
/// blur, so set `extendBodyBehindAppBar: true` on the [Scaffold] for the full
/// effect (content scrolls under the frosted bar).
class GlassAppBar extends StatelessWidget implements PreferredSizeWidget {
  const GlassAppBar({
    super.key,
    this.title,
    this.leading,
    this.actions,
    this.centerTitle,
    this.blur = TastyGlass.blurRegular,
    this.bottom,
  });

  final Widget? title;
  final Widget? leading;
  final List<Widget>? actions;
  final bool? centerTitle;
  final double blur;
  final PreferredSizeWidget? bottom;

  @override
  Size get preferredSize =>
      Size.fromHeight(kToolbarHeight + (bottom?.preferredSize.height ?? 0));

  @override
  Widget build(BuildContext context) {
    final brightness = Theme.of(context).brightness;
    // The frost lives in [flexibleSpace] so the AppBar keeps its native
    // sizing + status-bar handling while the blur fills the whole bar.
    return AppBar(
      title: title,
      leading: leading,
      actions: actions,
      centerTitle: centerTitle,
      backgroundColor: Colors.transparent,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      scrolledUnderElevation: 0,
      bottom: bottom,
      flexibleSpace: ClipRect(
        child: BackdropFilter(
          filter: ImageFilter.blur(sigmaX: blur, sigmaY: blur),
          child: DecoratedBox(
            decoration: BoxDecoration(
              gradient: TastyGlass.fillGradient(brightness),
              border: Border(
                bottom: BorderSide(color: TastyGlass.borderColor(brightness), width: 1),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Shows a modal bottom sheet with a frosted-glass background instead of the
/// opaque theme surface. The barrier is kept dim so the sheet's blur has
/// something to work against.
///
/// Signature mirrors [showModalBottomSheet] for the params that matter.
Future<T?> showGlassModalBottomSheet<T>({
  required BuildContext context,
  required WidgetBuilder builder,
  bool isScrollControlled = true,
  bool isDismissible = true,
  bool useSafeArea = true,
  double blur = TastyGlass.blurThick,
  BorderRadius borderRadius =
      const BorderRadius.vertical(top: Radius.circular(TastyRadii.xl)),
}) {
  return showModalBottomSheet<T>(
    context: context,
    isScrollControlled: isScrollControlled,
    isDismissible: isDismissible,
    useSafeArea: useSafeArea,
    backgroundColor: Colors.transparent,
    elevation: 0,
    builder: (context) => ClipRRect(
      borderRadius: borderRadius,
      child: BackdropFilter(
        filter: ImageFilter.blur(sigmaX: blur, sigmaY: blur),
        child: DecoratedBox(
          decoration: BoxDecoration(
            gradient: TastyGlass.fillGradient(Theme.of(context).brightness),
            borderRadius: borderRadius,
            border: Border.all(
              color: TastyGlass.borderColor(Theme.of(context).brightness),
              width: 1,
            ),
          ),
          child: Builder(builder: builder),
        ),
      ),
    ),
  );
}
