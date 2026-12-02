import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../state/cart_controller.dart';
import 'demo_mode.dart';

/// The one feedback surface in the customer app.
///
/// It replaces the old full-screen `rate_your_experience` page, which
/// interrupted the journey and could not be dismissed without a decision.
/// Feedback is optional: this sheet is opened deliberately — from delivered
/// tracking or from a completed order — and "Maybe later" closes it without
/// saving anything.
///
/// Both entry points call [showOrderFeedbackSheet]; there is deliberately no
/// second copy of the form.
Future<void> showOrderFeedbackSheet(
  BuildContext context, {
  required String orderId,
  required String restaurantName,
  String driverName = '',
}) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    showDragHandle: true,
    useSafeArea: true,
    builder: (sheetCtx) => _OrderFeedbackSheet(
      orderId: orderId,
      restaurantName: restaurantName,
      driverName: driverName,
    ),
  );
}

/// "Rate order" / "Rated" control for a completed order.
///
/// Used by order history and order details so both offer feedback the same
/// way and through the same sheet. Rating is never required to view or
/// reorder anything.
class OrderRatingAction extends StatelessWidget {
  const OrderRatingAction({
    super.key,
    required this.orderId,
    required this.restaurantName,
    this.driverName = '',
  });

  final String orderId;
  final String restaurantName;
  final String driverName;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return ListenableBuilder(
      listenable: CartController.instance,
      builder: (context, _) {
        if (CartController.instance.isRated(orderId)) {
          return Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(Icons.check_circle, size: 18, color: TastyColors.success),
              const SizedBox(width: 6),
              Text(
                'Rated',
                style: text.labelLarge?.copyWith(color: TastyColors.success),
              ),
            ],
          );
        }
        return TextButton.icon(
          onPressed: () => showOrderFeedbackSheet(
            context,
            orderId: orderId,
            restaurantName: restaurantName,
            driverName: driverName,
          ),
          icon: Icon(Icons.star_border_rounded, color: scheme.primary),
          // Ellipsizes rather than overflowing its row at a large text scale.
          label: const Text(
            'Rate order',
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
          ),
        );
      },
    );
  }
}

class _OrderFeedbackSheet extends StatefulWidget {
  const _OrderFeedbackSheet({
    required this.orderId,
    required this.restaurantName,
    required this.driverName,
  });

  final String orderId;
  final String restaurantName;
  final String driverName;

  @override
  State<_OrderFeedbackSheet> createState() => _OrderFeedbackSheetState();
}

class _OrderFeedbackSheetState extends State<_OrderFeedbackSheet> {
  // No pre-filled stars: a rating the customer did not choose is not feedback.
  int _food = 0;
  int _driver = 0;
  final TextEditingController _note = TextEditingController();

  bool get _canSubmit => _food > 0 && _driver > 0;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  void _submit() {
    HapticFeedback.mediumImpact();
    CartController.instance.submitRating(
      orderId: widget.orderId,
      foodStars: _food,
      driverStars: _driver,
      note: _note.text,
    );
    Navigator.of(context).pop();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final driver = widget.driverName.trim();
    return Padding(
      // Lift the sheet above the keyboard while the note is being typed.
      padding: EdgeInsets.only(
        left: TastySpacing.marginPage,
        right: TastySpacing.marginPage,
        bottom: MediaQuery.viewInsetsOf(context).bottom + TastySpacing.stackMd,
      ),
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text('Rate your order', style: text.titleLarge),
            const SizedBox(height: 2),
            Text(
              'Order #${widget.orderId} · ${widget.restaurantName}',
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            DemoMode.banner(
              context,
              'Demo mode — your rating is kept on this device only. Nothing '
              'is sent to the restaurant or the driver.',
              icon: Icons.sensors_off,
              key: const Key('demo-feedback-notice'),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            _StarRow(
              label: 'How was the food?',
              semanticPrefix: 'Food',
              value: _food,
              onChange: (v) => setState(() => _food = v),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            _StarRow(
              label: driver.isEmpty
                  ? 'How was the delivery?'
                  : 'How was the delivery by $driver?',
              semanticPrefix: 'Delivery',
              value: _driver,
              onChange: (v) => setState(() => _driver = v),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            TextField(
              controller: _note,
              maxLines: 3,
              decoration: const InputDecoration(
                labelText: 'Add a note (optional)',
                hintText: 'Anything you want the kitchen to know…',
              ),
            ),
            const SizedBox(height: TastySpacing.stackMd),
            SizedBox(
              width: double.infinity,
              child: FilledButton(
                // Stays disabled until both ratings are given, so a stray tap
                // cannot record a rating the customer never made.
                onPressed: _canSubmit ? _submit : null,
                child: const Text('Submit feedback'),
              ),
            ),
            SizedBox(
              width: double.infinity,
              child: TextButton(
                onPressed: () => Navigator.of(context).pop(),
                child: const Text('Maybe later'),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// A labelled 1–5 star row. Each star is its own 44×44 button so it stays
/// reachable at any text scale.
class _StarRow extends StatelessWidget {
  const _StarRow({
    required this.label,
    required this.semanticPrefix,
    required this.value,
    required this.onChange,
  });

  final String label;
  final String semanticPrefix;
  final int value;
  final ValueChanged<int> onChange;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: text.titleSmall),
        const SizedBox(height: 4),
        // Wraps rather than overflowing when the stars outgrow a 320px row.
        Wrap(
          children: [
            for (var i = 1; i <= 5; i++)
              IconButton(
                constraints: const BoxConstraints(minWidth: 44, minHeight: 44),
                tooltip: '$semanticPrefix: $i star${i == 1 ? '' : 's'}',
                onPressed: () {
                  HapticFeedback.selectionClick();
                  onChange(i);
                },
                icon: Icon(
                  i <= value ? Icons.star_rounded : Icons.star_border_rounded,
                  color: scheme.primary,
                  size: 28,
                ),
              ),
          ],
        ),
      ],
    );
  }
}
