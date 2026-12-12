import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../l10n/tr.dart';

/// Grey shapes where content is about to appear (customer app "Browse &
/// menu", plan F8): the page keeps its layout while it loads, so nothing
/// jumps when the data arrives, and a lone spinner never stands in for a
/// whole screen.
///
/// The shapes breathe gently for a few seconds and then hold still: a
/// pulse that never ends is noise on a slow connection, and the phone's
/// "reduce motion" setting turns it off altogether.
class Skeleton extends StatefulWidget {
  const Skeleton({super.key, required this.child});

  /// Shapes built from [SkeletonBox]es.
  final Widget child;

  @override
  State<Skeleton> createState() => _SkeletonState();
}

class _SkeletonState extends State<Skeleton> with SingleTickerProviderStateMixin {
  late final AnimationController _pulse = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 900),
    lowerBound: 0.55,
    upperBound: 1,
    value: 1,
  );

  /// How many times it breathes before holding still.
  static const _breaths = 4;

  bool _started = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_started) return;
    _started = true;
    if (MediaQuery.maybeDisableAnimationsOf(context) ?? false) return;
    _breathe();
  }

  Future<void> _breathe() async {
    for (var i = 0; i < _breaths; i++) {
      if (!mounted) return;
      try {
        await _pulse.reverse().orCancel;
        if (!mounted) return;
        await _pulse.forward().orCancel;
      } on TickerCanceled {
        return;
      }
    }
  }

  @override
  void dispose() {
    _pulse.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Semantics(
      // One announcement for the whole placeholder, not one per shape.
      label: tr('Loading…'),
      excludeSemantics: true,
      child: FadeTransition(opacity: _pulse, child: widget.child),
    );
  }
}

/// One grey shape.
class SkeletonBox extends StatelessWidget {
  const SkeletonBox({super.key, this.width, this.height = 14, this.radius = TastyRadii.sm, this.circle = false});

  final double? width;
  final double height;
  final double radius;
  final bool circle;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      width: circle ? height : width,
      height: height,
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHighest,
        borderRadius: circle ? null : BorderRadius.circular(radius),
        shape: circle ? BoxShape.circle : BoxShape.rectangle,
      ),
    );
  }
}

/// A restaurant row as it will be: logo, name, cuisine, facts.
class SkeletonRestaurantRow extends StatelessWidget {
  const SkeletonRestaurantRow({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.all(10),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
      ),
      child: const Row(
        children: [
          SkeletonBox(width: 64, height: 64, radius: TastyRadii.lg),
          SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                SkeletonBox(width: 140, height: 16),
                SizedBox(height: 8),
                SkeletonBox(width: 180, height: 12),
                SizedBox(height: 10),
                SkeletonBox(width: 120, height: 12),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// [count] restaurant rows, page margins included.
class SkeletonRestaurantList extends StatelessWidget {
  const SkeletonRestaurantList({super.key, this.count = 4, this.padding = const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage)});

  final int count;
  final EdgeInsetsGeometry padding;

  @override
  Widget build(BuildContext context) {
    return Skeleton(
      child: Padding(
        padding: padding,
        child: Column(
          children: [
            for (var i = 0; i < count; i++) ...[
              const SkeletonRestaurantRow(),
              const SizedBox(height: TastySpacing.gutterCard),
            ],
          ],
        ),
      ),
    );
  }
}

/// A side-scrolling rail of [count] cards [width] wide and [height] tall.
class SkeletonRail extends StatelessWidget {
  const SkeletonRail({super.key, this.count = 3, this.width = 260, this.height = 200});

  final int count;
  final double width;
  final double height;

  @override
  Widget build(BuildContext context) {
    return Skeleton(
      child: SizedBox(
        height: height,
        child: ListView.separated(
          scrollDirection: Axis.horizontal,
          physics: const NeverScrollableScrollPhysics(),
          padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
          itemCount: count,
          separatorBuilder: (_, _) => const SizedBox(width: TastySpacing.gutterCard),
          itemBuilder: (_, _) => SkeletonBox(width: width, height: height, radius: TastyRadii.xl),
        ),
      ),
    );
  }
}

/// A dish row on a menu: name, description, price, photo.
class SkeletonMenuRow extends StatelessWidget {
  const SkeletonMenuRow({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      height: 130,
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
      ),
      child: const Row(
        children: [
          Expanded(
            child: Padding(
              padding: EdgeInsets.all(TastySpacing.stackMd),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  SkeletonBox(width: 150, height: 16),
                  SizedBox(height: 8),
                  SkeletonBox(height: 12),
                  SizedBox(height: 6),
                  SkeletonBox(width: 120, height: 12),
                  SizedBox(height: 14),
                  SkeletonBox(width: 70, height: 14),
                ],
              ),
            ),
          ),
          SkeletonBox(width: 120, height: 130, radius: TastyRadii.xl),
        ],
      ),
    );
  }
}

/// A menu being read for the first time: a section title and dish rows.
class SkeletonMenu extends StatelessWidget {
  const SkeletonMenu({super.key, this.rows = 4});

  final int rows;

  @override
  Widget build(BuildContext context) {
    return Skeleton(
      child: Padding(
        key: const Key('menu-skeleton'),
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackLg, TastySpacing.marginPage, 0),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const SkeletonBox(width: 120, height: 18),
            const SizedBox(height: TastySpacing.stackMd),
            for (var i = 0; i < rows; i++) ...[
              const SkeletonMenuRow(),
              const SizedBox(height: TastySpacing.gutterCard),
            ],
          ],
        ),
      ),
    );
  }
}

/// An order card in the Orders tab.
class SkeletonOrderCard extends StatelessWidget {
  const SkeletonOrderCard({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      margin: const EdgeInsets.only(bottom: TastySpacing.stackMd),
      padding: const EdgeInsets.all(TastySpacing.stackMd),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.lgRadius,
      ),
      child: const Row(
        children: [
          SkeletonBox(height: 44, circle: true),
          SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                SkeletonBox(width: 160, height: 15),
                SizedBox(height: 8),
                SkeletonBox(width: 110, height: 12),
              ],
            ),
          ),
          SizedBox(width: 12),
          SkeletonBox(width: 60, height: 15),
        ],
      ),
    );
  }
}
