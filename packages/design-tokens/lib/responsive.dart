import 'package:flutter/material.dart';

import 'spacing.dart';

/// A page body that scrolls only when it has to.
///
/// Most TastyLife screens were written as `SafeArea > Padding > Column`, which
/// renders correctly on a tall phone and overflows on a short one — the QA
/// sweep found this single pattern behind most of the layout failures at
/// 320x568, and it is what stranded customers on the order confirmation
/// screen. A `Column` cannot scroll, so anything past the fold is simply
/// unreachable.
///
/// This gives a screen one scroll owner and keeps the layout honest at every
/// height and text scale:
///
/// * when the content is shorter than the viewport it stays put, positioned by
///   [mainAxisAlignment] (so vertically-centred hero layouts still centre);
/// * when the content is taller — a small screen, large text, a long
///   translation — it scrolls instead of overflowing;
/// * [footer] stays pinned below the scroll area and inside the safe area, so
///   a primary CTA is always reachable.
///
/// ```dart
/// body: ScrollSafeColumn(
///   mainAxisAlignment: MainAxisAlignment.center,
///   footer: FilledButton(onPressed: ..., child: Text('Continue')),
///   children: [...],
/// )
/// ```
class ScrollSafeColumn extends StatelessWidget {
  const ScrollSafeColumn({
    super.key,
    required this.children,
    this.padding = const EdgeInsets.all(TastySpacing.marginPage),
    this.crossAxisAlignment = CrossAxisAlignment.stretch,
    this.mainAxisAlignment = MainAxisAlignment.start,
    this.footer,
    this.footerPadding,
    this.safeArea = true,
  });

  final List<Widget> children;

  /// Padding around the scrolling content. Also supplies the footer's
  /// horizontal padding unless [footerPadding] overrides it.
  final EdgeInsetsGeometry padding;

  final CrossAxisAlignment crossAxisAlignment;

  /// How the content sits when it is shorter than the viewport.
  final MainAxisAlignment mainAxisAlignment;

  /// Optional sticky footer — typically the screen's primary CTA.
  final Widget? footer;
  final EdgeInsetsGeometry? footerPadding;

  /// Wrap in a [SafeArea]. Turn off when the caller already provides one.
  final bool safeArea;

  @override
  Widget build(BuildContext context) {
    final resolvedFooterPadding = footerPadding ??
        const EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          0,
          TastySpacing.marginPage,
          TastySpacing.marginPage,
        );

    Widget content = Column(
      children: [
        Expanded(
          child: LayoutBuilder(
            builder: (context, constraints) => SingleChildScrollView(
              child: ConstrainedBox(
                // Fill the viewport when short so mainAxisAlignment still has
                // room to work, but let the child grow past it and scroll.
                constraints: BoxConstraints(minHeight: constraints.maxHeight),
                child: Padding(
                  padding: padding,
                  child: Column(
                    crossAxisAlignment: crossAxisAlignment,
                    mainAxisAlignment: mainAxisAlignment,
                    children: children,
                  ),
                ),
              ),
            ),
          ),
        ),
        if (footer != null)
          Padding(padding: resolvedFooterPadding, child: footer),
      ],
    );

    return safeArea ? SafeArea(child: content) : content;
  }
}

/// Opt-in button sizing.
class TastyButtonStyles {
  TastyButtonStyles._();

  /// Makes a button span its container, at the standard 52px CTA height.
  ///
  /// The global button themes size to content (see the note in
  /// `TastyTheme._buildTheme`), so a page's primary action asks for full width
  /// explicitly:
  ///
  /// ```dart
  /// FilledButton(
  ///   style: TastyButtonStyles.fullWidth,
  ///   onPressed: ...,
  ///   child: const Text('Continue'),
  /// )
  /// ```
  ///
  /// Only valid where the parent bounds the width — a Column, a page body, a
  /// sticky footer. Never use it on a button sitting directly in a `Row`,
  /// which supplies unbounded width; give those finite or flexible width
  /// instead.
  static const ButtonStyle fullWidth = ButtonStyle(
    minimumSize: WidgetStatePropertyAll<Size>(Size(double.infinity, 52)),
  );
}

/// Minimum viewport width for the operational surfaces (Tasty Admin portal and
/// Kitchen OS). Below this they show [SupportedViewportGate] instead of trying
/// to lay out a dense dashboard on a phone.
///
/// This is a deliberate v1 product decision, not a defect: those surfaces are
/// built for laptop, desktop or tablet-landscape use. It does **not** apply to
/// the customer app, the driver app, or the restaurant-owner management
/// screens (menu availability, orders, promotions, branches), which must stay
/// usable on a phone.
const double kMinOperationalWidth = 900.0;

/// Shown by an operational surface when the viewport is narrower than
/// [kMinOperationalWidth].
///
/// The gated content is passed as a [builder] and is never called below the
/// breakpoint, so the dashboard behind this screen is not built, mounted or
/// laid out — a narrow viewport costs nothing and reports no layout errors.
///
/// Tests can find this screen by [gateKey].
class SupportedViewportGate extends StatelessWidget {
  const SupportedViewportGate({
    super.key,
    required this.builder,
    required this.surfaceName,
    this.minWidth = kMinOperationalWidth,
    this.onSignOut,
  });

  /// Builds the real interface. Only called at or above [minWidth].
  final WidgetBuilder builder;

  /// Named in the message, e.g. "Tasty Admin" or "Kitchen OS".
  final String surfaceName;

  final double minWidth;

  /// Sign-out action. The button is shown **only** when this is non-null —
  /// a control that cannot actually sign the user out is worse than no
  /// control, so it stays hidden until authentication ships.
  final VoidCallback? onSignOut;

  static const Key gateKey = Key('supported-viewport-gate');

  @override
  Widget build(BuildContext context) {
    return LayoutBuilder(
      builder: (context, constraints) {
        if (constraints.maxWidth >= minWidth) return builder(context);
        return _SupportedDeviceScreen(
          surfaceName: surfaceName,
          onSignOut: onSignOut,
        );
      },
    );
  }
}

class _SupportedDeviceScreen extends StatelessWidget {
  const _SupportedDeviceScreen({
    required this.surfaceName,
    required this.onSignOut,
  });

  final String surfaceName;
  final VoidCallback? onSignOut;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Scaffold(
      key: SupportedViewportGate.gateKey,
      backgroundColor: scheme.surface,
      body: SafeArea(
        child: ScrollSafeColumn(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Center(
              child: Container(
                width: 72,
                height: 72,
                decoration: BoxDecoration(
                  color: scheme.primary.withValues(alpha: 0.15),
                  shape: BoxShape.circle,
                ),
                child: Icon(Icons.screen_rotation_outlined,
                    color: scheme.primary, size: 32),
              ),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            Text(
              '$surfaceName needs a bigger screen',
              textAlign: TextAlign.center,
              style: text.titleLarge?.copyWith(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              'Rotate your tablet or use a laptop to open $surfaceName. '
              'It shows live orders, fleet and finance side by side, which '
              'needs a wider screen than a phone.',
              textAlign: TextAlign.center,
              style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
            ),
            if (onSignOut != null) ...[
              const SizedBox(height: TastySpacing.stackMd),
              Center(
                child: TextButton.icon(
                  icon: const Icon(Icons.logout, size: 18),
                  label: const Text('Sign out'),
                  onPressed: onSignOut,
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
