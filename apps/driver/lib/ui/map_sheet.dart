import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../l10n/app_localizations.dart';
import 'driver_ui.dart';

/// The panel over the bottom of the map (map-first layout).
///
/// Three parts, top to bottom: [summary], always shown; [details], shown when
/// the sheet is open; and [action], pinned at the bottom so the one thing to
/// do next is always under the driver's thumb, whatever the text size.
/// Summary and details scroll together when they do not fit, so nothing is
/// ever cut off on a small phone with large text; an action too tall for the
/// sheet scrolls in its own place rather than pushing the summary out.
///
/// The handle opens and closes it: a tap, or a swipe up or down. Closed, the
/// map has most of the screen.
class DriverMapSheet extends StatelessWidget {
  const DriverMapSheet({
    super.key,
    required this.summary,
    required this.expanded,
    required this.onExpandedChanged,
    this.details = const [],
    this.action,
    this.maxHeightFraction = DriverMapSheet.openFraction,
    this.onRefresh,
  });

  /// How much of the screen the open sheet may cover at most.
  static const double openFraction = 0.62;

  /// About how much a closed sheet covers, for fitting the map above it.
  static const double closedFraction = 0.34;

  /// The least room the summary keeps beside a very tall action: enough to
  /// see the current step and drag the rest into view.
  static const double _minSummaryHeight = DriverMetrics.largeTouchTarget;

  final List<Widget> summary;
  final List<Widget> details;
  final Widget? action;
  final bool expanded;
  final ValueChanged<bool>? onExpandedChanged;
  final double maxHeightFraction;

  /// Pull the sheet down to ask the server again, where a screen had that.
  final RefreshCallback? onRefresh;

  Widget _refreshable(Widget scroll) {
    final refresh = onRefresh;
    return refresh == null ? scroll : RefreshIndicator(onRefresh: refresh, child: scroll);
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final height = MediaQuery.sizeOf(context).height;
    final maxHeight = height * maxHeightFraction;
    final showDetails = expanded && details.isNotEmpty;
    final hasHandle = details.isNotEmpty && onExpandedChanged != null;

    // The largest system text on a small phone can make the action alone
    // taller than the sheet. It keeps its place at the bottom but scrolls
    // within what the handle and the summary leave it.
    final actionRoom = maxHeight - (hasHandle ? DriverMetrics.minTouchTarget : 16) - _minSummaryHeight;
    final actionMaxHeight = actionRoom < 0 ? 0.0 : actionRoom;

    return ConstrainedBox(
      constraints: BoxConstraints(maxHeight: maxHeight),
      child: Material(
        color: TastyColors.surfaceContainerLowest,
        elevation: 16,
        shadowColor: Colors.black54,
        shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(28))),
        clipBehavior: Clip.antiAlias,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (hasHandle)
              _Handle(
                expanded: expanded,
                label: expanded ? l.hideDetails : l.showDetails,
                onChanged: onExpandedChanged!,
              )
            else
              const SizedBox(height: 16),
            Flexible(
              child: _refreshable(
                SingleChildScrollView(
                key: const Key('map-sheet-scroll'),
                physics: onRefresh == null ? null : const AlwaysScrollableScrollPhysics(),
                padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 0, DriverMetrics.pagePadding, 12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    ...summary,
                    if (showDetails) ...[
                      const SizedBox(height: 12),
                      KeyedSubtree(
                        key: const Key('map-sheet-details'),
                        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: details),
                      ),
                    ],
                  ],
                ),
              ),
              ),
            ),
            if (action != null)
              Container(
                constraints: BoxConstraints(maxHeight: actionMaxHeight),
                padding: EdgeInsets.only(bottom: MediaQuery.paddingOf(context).bottom),
                decoration: const BoxDecoration(
                  border: Border(top: BorderSide(color: TastyColors.brandLine)),
                ),
                // Scrolls only when it is taller than its room; otherwise it
                // is laid out as it is.
                child: SingleChildScrollView(
                  key: const Key('map-sheet-action'),
                  primary: false,
                  padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 10, DriverMetrics.pagePadding, 12),
                  child: action,
                ),
              )
            else
              SizedBox(height: MediaQuery.paddingOf(context).bottom),
          ],
        ),
      ),
    );
  }
}

class _Handle extends StatelessWidget {
  const _Handle({required this.expanded, required this.label, required this.onChanged});

  final bool expanded;
  final String label;
  final ValueChanged<bool> onChanged;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      button: true,
      label: label,
      child: GestureDetector(
        key: const Key('map-sheet-handle'),
        behavior: HitTestBehavior.opaque,
        onTap: () => onChanged(!expanded),
        onVerticalDragEnd: (details) {
          final velocity = details.primaryVelocity ?? 0;
          if (velocity < -100) onChanged(true);
          if (velocity > 100) onChanged(false);
        },
        child: SizedBox(
          height: DriverMetrics.minTouchTarget,
          child: Center(
            child: ExcludeSemantics(
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Container(
                    width: 48,
                    height: 5,
                    decoration: BoxDecoration(color: TastyColors.brandMuteSoft, borderRadius: TastyRadii.pillRadius),
                  ),
                  const SizedBox(width: 8),
                  Icon(expanded ? Icons.expand_more : Icons.expand_less, size: 22, color: TastyColors.brandMute),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// A round button floating on the map (the menu, for instance).
class MapFloatingButton extends StatelessWidget {
  const MapFloatingButton({super.key, required this.icon, required this.tooltip, required this.onPressed});

  final IconData icon;
  final String tooltip;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: TastyColors.surfaceContainerLowest,
      shape: const CircleBorder(),
      elevation: 6,
      shadowColor: Colors.black54,
      child: IconButton(
        tooltip: tooltip,
        iconSize: 28,
        constraints: const BoxConstraints(minWidth: 56, minHeight: 56),
        color: TastyColors.brandInk,
        icon: Icon(icon),
        onPressed: onPressed,
      ),
    );
  }
}

/// One of the big buttons in a row under the current step: Navigate, Call,
/// Help. Short words on the button, the full sentence for screen readers and
/// on a long press.
class DriverQuickAction extends StatelessWidget {
  const DriverQuickAction({
    super.key,
    required this.icon,
    required this.label,
    required this.tooltip,
    required this.onPressed,
    this.badge = 0,
  });

  /// A count on the icon (unread messages); none at 0.
  final int badge;

  final IconData icon;
  final String label;
  final String tooltip;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    final enabled = onPressed != null;

    return Semantics(
      container: true,
      button: true,
      enabled: enabled,
      label: tooltip,
      excludeSemantics: true,
      child: Tooltip(
        message: tooltip,
        excludeFromSemantics: true,
        child: Material(
          color: enabled ? TastyColors.surfaceContainerLowest : TastyColors.surfaceContainerLow,
          shape: RoundedRectangleBorder(
            borderRadius: TastyRadii.lgRadius,
            side: BorderSide(color: enabled ? TastyColors.brandLine : TastyColors.brandLineSoft, width: 1.5),
          ),
          child: InkWell(
            borderRadius: TastyRadii.lgRadius,
            onTap: onPressed,
            child: ConstrainedBox(
              constraints: const BoxConstraints(minHeight: 72),
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 8),
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Container(
                      width: 36,
                      height: 36,
                      decoration: BoxDecoration(
                        color: enabled ? TastyColors.brandOrangeSoft : TastyColors.surfaceContainerHigh,
                        shape: BoxShape.circle,
                      ),
                      child: Badge(
                        isLabelVisible: badge > 0,
                        label: Text(badge > 9 ? '9+' : '$badge'),
                        child: Icon(icon, size: 21, color: enabled ? TastyColors.brandInk : TastyColors.brandMute),
                      ),
                    ),
                    const SizedBox(height: 6),
                    Text(
                      label,
                      textAlign: TextAlign.center,
                      style: TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 14,
                        color: enabled ? TastyColors.brandInk : TastyColors.brandMute,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Slide the knob to the end to confirm: for steps that cannot be taken back
/// (collecting the order, leaving it at the door). A tap does nothing, so a
/// phone bumping against a pocket or a handlebar cannot confirm them.
///
/// Screen readers get it as a button: a double tap confirms, because a
/// swipe is the gesture they use to move between items.
class SwipeToConfirm extends StatefulWidget {
  const SwipeToConfirm({
    super.key,
    required this.label,
    required this.onConfirmed,
    this.busy = false,
    this.brand = false,
    this.icon = Icons.arrow_forward,
  });

  final String label;

  /// The brand orange track with a white knob (going online, accepting an
  /// offer), instead of the black track used for delivery steps.
  final bool brand;

  /// On the knob.
  final IconData icon;

  /// Null disables it.
  final VoidCallback? onConfirmed;
  final bool busy;

  @override
  State<SwipeToConfirm> createState() => _SwipeToConfirmState();
}

class _SwipeToConfirmState extends State<SwipeToConfirm> {
  static const double _knob = 56;
  static const double _inset = 4;

  /// How far the knob has been pulled, in pixels.
  double _pulled = 0;
  bool _dragging = false;

  bool get _enabled => widget.onConfirmed != null && !widget.busy;

  void _release(double travel) {
    final confirmed = _pulled >= travel * 0.85;
    setState(() {
      _dragging = false;
      _pulled = 0;
    });
    if (confirmed && _enabled) widget.onConfirmed!();
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final track = widget.brand ? TastyColors.brandOrange : TastyColors.brandInk;
    final trail = widget.brand ? TastyColors.brandOrangeDeep : TastyColors.brandInkSoft;
    final knob = widget.brand ? TastyColors.surfaceContainerLowest : TastyColors.brandOrange;
    final ink = widget.brand ? TastyColors.brandInk : Colors.white;

    return Semantics(
      container: true,
      button: true,
      enabled: _enabled,
      label: widget.label,
      hint: l.swipeToConfirm,
      onTap: _enabled ? widget.onConfirmed : null,
      excludeSemantics: true,
      child: LayoutBuilder(
        builder: (context, constraints) {
          final travel = (constraints.maxWidth - _knob - _inset * 2).clamp(0.0, double.infinity);

          return GestureDetector(
            behavior: HitTestBehavior.opaque,
            onHorizontalDragStart: _enabled ? (_) => setState(() => _dragging = true) : null,
            onHorizontalDragUpdate: _enabled
                ? (d) => setState(() => _pulled = (_pulled + d.delta.dx).clamp(0.0, travel))
                : null,
            onHorizontalDragEnd: _enabled ? (_) => _release(travel) : null,
            onHorizontalDragCancel: _enabled ? () => setState(() => _pulled = 0) : null,
            child: ConstrainedBox(
              constraints: const BoxConstraints(minHeight: _knob + _inset * 2),
              child: Container(
                decoration: BoxDecoration(
                  color: !_enabled ? TastyColors.brandMuteSoft : track,
                  borderRadius: TastyRadii.pillRadius,
                  boxShadow: widget.brand && _enabled ? DriverShadows.card : null,
                ),
                child: Stack(
                  alignment: Alignment.centerLeft,
                  children: [
                    // The part already slid over, a shade darker.
                    if (_pulled > 0)
                      Positioned(
                        left: 0,
                        top: 0,
                        bottom: 0,
                        width: _pulled + _knob + _inset * 2,
                        child: DecoratedBox(
                          decoration: BoxDecoration(color: trail, borderRadius: TastyRadii.pillRadius),
                        ),
                      ),
                    Padding(
                      padding: const EdgeInsets.fromLTRB(_knob + _inset * 2 + 4, 10, 16, 10),
                      child: Row(
                        children: [
                          Expanded(
                            child: Text(
                              widget.label,
                              textAlign: TextAlign.center,
                              style: TextStyle(color: ink, fontWeight: FontWeight.w900, fontSize: 17),
                            ),
                          ),
                          Icon(Icons.keyboard_double_arrow_right, color: ink.withValues(alpha: 0.6)),
                        ],
                      ),
                    ),
                    AnimatedPositioned(
                      duration: _dragging ? Duration.zero : const Duration(milliseconds: 180),
                      left: _inset + _pulled,
                      top: _inset,
                      bottom: _inset,
                      child: Container(
                        width: _knob,
                        decoration: BoxDecoration(
                          color: knob,
                          shape: BoxShape.circle,
                          boxShadow: DriverShadows.card,
                        ),
                        child: widget.busy
                            ? const Padding(
                                padding: EdgeInsets.all(16),
                                child: CircularProgressIndicator(strokeWidth: 2.5, color: TastyColors.brandInk),
                              )
                            : Icon(widget.icon, color: TastyColors.brandInk, size: 28),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          );
        },
      ),
    );
  }
}
