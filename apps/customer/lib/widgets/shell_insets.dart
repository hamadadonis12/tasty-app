import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';

import '../features/orders/active_order_card.dart';
import '../features/session/customer_services.dart';

/// How much of the bottom of a tab the floating parts of the tab shell cover:
/// the glass tab bar, and the live-order card above it when an order is on
/// its way (staging QA Q4, P11).
///
/// The shell asks its Scaffold to report that height (`extendBody`), but the
/// testers still saw the order card over the last Profile rows and the tab
/// bar over Home's category labels. So the shell also measures what it
/// really drew ([MeasureHeight]) and each tab pads by the largest of the
/// three: what the Scaffold reported, what was measured, and a plain
/// estimate from the card's own height.
class ShellBottomInset {
  ShellBottomInset._();

  /// The height of the shell's bottom area as last drawn, in logical pixels.
  static final ValueNotifier<double> measured = ValueNotifier<double>(0);

  /// A tab bar is never shorter than Material's.
  static const double _tabBar = kBottomNavigationBarHeight;

  /// The room the bottom of a tab needs to stay clear of the shell.
  static double of(BuildContext context) {
    final reported = MediaQuery.paddingOf(context).bottom;
    var estimate = 0.0;
    final orders = CustomerServices.instance.session.activeOrders;
    if (orders.isNotEmpty) {
      // The card, its 8 px gap, and the pager's dots when there are a few.
      estimate = MediaQuery.viewPaddingOf(context).bottom + _tabBar + ActiveOrdersPager.cardHeight(context) + 8 + (orders.length > 1 ? 24 : 0);
    }
    return math.max(reported, math.max(measured.value, estimate));
  }
}

/// Rebuilds [builder] whenever the shell's bottom area changes height, with
/// the room to leave ([ShellBottomInset.of]).
class ShellInsetBuilder extends StatelessWidget {
  const ShellInsetBuilder({super.key, required this.builder});

  final Widget Function(BuildContext context, double bottom) builder;

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<double>(
      valueListenable: ShellBottomInset.measured,
      builder: (context, _, _) => builder(context, ShellBottomInset.of(context)),
    );
  }
}

/// Reports its child's height after each layout that changes it.
class MeasureHeight extends SingleChildRenderObjectWidget {
  const MeasureHeight({super.key, required this.onChange, super.child});

  final ValueChanged<double> onChange;

  @override
  RenderObject createRenderObject(BuildContext context) => RenderMeasureHeight(onChange);

  @override
  void updateRenderObject(BuildContext context, RenderMeasureHeight renderObject) {
    renderObject.onChange = onChange;
  }
}

/// The render object behind [MeasureHeight].
class RenderMeasureHeight extends RenderProxyBox {
  RenderMeasureHeight(this.onChange);

  ValueChanged<double> onChange;
  double? _last;

  @override
  void performLayout() {
    super.performLayout();
    final height = size.height;
    if (_last == height) return;
    _last = height;
    // Not during layout: listeners rebuild widgets.
    WidgetsBinding.instance.addPostFrameCallback((_) => onChange(height));
  }
}
