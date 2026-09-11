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
