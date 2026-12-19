import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../l10n/tr.dart';

/// What a placeholder stands in for (HungerStation plan F8).
enum PlaceholderKind {
  /// A restaurant row: logo, two lines, the facts line.
  restaurantRow,

  /// A banner or side-scrolling card.
  rail,

  /// A dish row: two lines and a price beside the photo.
  menuRow,

  /// An order card.
  orderCard,
}

/// Grey shapes that hold the layout while the first answer is on its way,
/// so nothing jumps when the data arrives and the screen is never blank or a
/// lone spinner (plan F8, motion rule 4).
///
/// The soft sweep across them stops when the phone asks for less motion
/// (motion rule 7).
class PlaceholderList extends StatelessWidget {
  const PlaceholderList({
    super.key,
    this.kind = PlaceholderKind.restaurantRow,
    this.count = 4,
    this.gap = TastySpacing.gutterCard,
  });

  final PlaceholderKind kind;
  final int count;
  final double gap;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: tr('Loading…'),
      container: true,
      excludeSemantics: true,
      child: PlaceholderShimmer(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisSize: MainAxisSize.min,
          children: [
            for (var i = 0; i < count; i++) ...[
              if (i > 0) SizedBox(height: gap),
              switch (kind) {
                PlaceholderKind.restaurantRow => const _RestaurantRowShape(),
                PlaceholderKind.rail => const PlaceholderBox(height: 140, radius: TastyRadii.card),
                PlaceholderKind.menuRow => const _MenuRowShape(),
                PlaceholderKind.orderCard => const PlaceholderBox(height: 88, radius: TastyRadii.card),
              },
            ],
          ],
        ),
      ),
    );
  }
}

/// One grey shape, in the theme's quiet surface colour.
class PlaceholderBox extends StatelessWidget {
  const PlaceholderBox({super.key, this.width, this.height = 14, this.radius = TastyRadii.sm});

  final double? width;
  final double height;
  final double radius;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: width,
      height: height,
      decoration: BoxDecoration(
        color: Theme.of(context).colorScheme.surfaceContainerHighest,
        borderRadius: BorderRadius.circular(radius),
      ),
    );
  }
}

class _RestaurantRowShape extends StatelessWidget {
  const _RestaurantRowShape();

  @override
  Widget build(BuildContext context) {
    return Container(
      key: const Key('placeholder-restaurant-row'),
      padding: const EdgeInsets.all(10),
      decoration: BoxDecoration(
        color: Theme.of(context).colorScheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: const Row(
        children: [
          PlaceholderBox(width: 64, height: 64, radius: TastyRadii.lg),
          SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                FractionallySizedBox(widthFactor: 0.6, child: PlaceholderBox(height: 16)),
                SizedBox(height: 8),
                FractionallySizedBox(widthFactor: 0.8, child: PlaceholderBox(height: 12)),
                SizedBox(height: 10),
                FractionallySizedBox(widthFactor: 0.5, child: PlaceholderBox(height: 12)),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _MenuRowShape extends StatelessWidget {
  const _MenuRowShape();

  @override
  Widget build(BuildContext context) {
    return Container(
      key: const Key('placeholder-menu-row'),
      padding: const EdgeInsets.all(TastySpacing.stackMd),
      decoration: BoxDecoration(
        color: Theme.of(context).colorScheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: const Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                FractionallySizedBox(widthFactor: 0.7, child: PlaceholderBox(height: 16)),
                SizedBox(height: 8),
                FractionallySizedBox(widthFactor: 0.9, child: PlaceholderBox(height: 12)),
                SizedBox(height: 16),
                FractionallySizedBox(widthFactor: 0.3, child: PlaceholderBox(height: 14)),
              ],
            ),
          ),
          SizedBox(width: 12),
          PlaceholderBox(width: 96, height: 96, radius: TastyRadii.lg),
        ],
      ),
    );
  }
}

/// A slow light sweep over the placeholders. Still when the phone asks for
/// less motion.
class PlaceholderShimmer extends StatefulWidget {
  const PlaceholderShimmer({super.key, required this.child});

  final Widget child;

  @override
  State<PlaceholderShimmer> createState() => _PlaceholderShimmerState();
}

class _PlaceholderShimmerState extends State<PlaceholderShimmer> with SingleTickerProviderStateMixin {
  late final AnimationController _sweep = AnimationController(vsync: this, duration: const Duration(milliseconds: 1400));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (MediaQuery.disableAnimationsOf(context)) {
      _sweep.stop();
    } else if (!_sweep.isAnimating) {
      _sweep.repeat();
    }
  }

  @override
  void dispose() {
    _sweep.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (MediaQuery.disableAnimationsOf(context)) return widget.child;
    final dark = Theme.of(context).brightness == Brightness.dark;
    final shine = dark ? Colors.white.withValues(alpha: 0.10) : Colors.white.withValues(alpha: 0.55);
    return AnimatedBuilder(
      animation: _sweep,
      child: widget.child,
      builder: (context, child) {
        final x = -1.5 + 3 * _sweep.value;
        return ShaderMask(
          blendMode: BlendMode.srcATop,
          shaderCallback: (bounds) => LinearGradient(
            begin: Alignment(x - 0.6, 0),
            end: Alignment(x + 0.6, 0),
            colors: [Colors.transparent, shine, Colors.transparent],
          ).createShader(bounds),
          child: child,
        );
      },
    );
  }
}
