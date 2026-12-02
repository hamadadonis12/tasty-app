import 'package:flutter/widgets.dart';

/// Rebuilds only when the part of [listenable] it reads changes (audit CA-39).
///
/// [AppState] and the cart notify on every change - a session answer, a
/// discovery result, one more of a dish. A [ListenableBuilder] around the
/// whole app, or around each restaurant's heart, rebuilt all of it each time.
/// This reads one value with [select], compares it with `==`, and rebuilds
/// only when it differs. Records compare by value, so several fields can be
/// selected at once: `select: () => (s.themeMode, s.language)`.
class ListenableSelector<T> extends StatefulWidget {
  const ListenableSelector({
    super.key,
    required this.listenable,
    required this.select,
    required this.builder,
    this.child,
  });

  final Listenable listenable;
  final T Function() select;
  final Widget Function(BuildContext context, T value, Widget? child) builder;

  /// Built once and handed to [builder], for the part that never changes.
  final Widget? child;

  @override
  State<ListenableSelector<T>> createState() => _ListenableSelectorState<T>();
}

class _ListenableSelectorState<T> extends State<ListenableSelector<T>> {
  late T _value = widget.select();

  @override
  void initState() {
    super.initState();
    widget.listenable.addListener(_changed);
  }

  @override
  void didUpdateWidget(ListenableSelector<T> oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.listenable, widget.listenable)) {
      oldWidget.listenable.removeListener(_changed);
      widget.listenable.addListener(_changed);
    }
    _value = widget.select();
  }

  @override
  void dispose() {
    widget.listenable.removeListener(_changed);
    super.dispose();
  }

  void _changed() {
    final next = widget.select();
    if (next == _value) return;
    setState(() => _value = next);
  }

  @override
  Widget build(BuildContext context) => widget.builder(context, _value, widget.child);
}
