import 'dart:io' show Platform;
import 'dart:math' as math;

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';

/// Where a payment is, as the sheet after Confirm shows it (design benchmark,
/// Dec 2026, as HungerStation's "Processing your payment" then "Payment
/// successful"): one sheet that changes in place, never a stack of them.
enum PaymentProgressStage { processing, success, failed }

@immutable
class PaymentProgressState {
  const PaymentProgressState.processing({this.detail})
      : stage = PaymentProgressStage.processing,
        title = null;

  const PaymentProgressState.success({required String this.title, this.detail})
      : stage = PaymentProgressStage.success;

  const PaymentProgressState.failed({this.title, this.detail}) : stage = PaymentProgressStage.failed;

  final PaymentProgressStage stage;
  final String? title;
  final String? detail;
}

/// Opens, changes and closes the payment sheet. The sheet can be hidden
/// while a mobile-money approval is still waited for (the pay step under it
/// keeps its own controls); [show] opens it again with the latest state.
class PaymentProgress {
  PaymentProgress(this._context);

  /// Off in widget tests unless a test turns it on: the art loops.
  static bool animate = !Platform.environment.containsKey('FLUTTER_TEST');

  final BuildContext _context;
  final ValueNotifier<PaymentProgressState> state =
      ValueNotifier(const PaymentProgressState.processing());
  bool _open = false;
  VoidCallback? onTryAgain;

  bool get isOpen => _open;

  void set(PaymentProgressState next) {
    state.value = next;
    if (!_open) show();
  }

  void show() {
    if (_open || !_context.mounted) return;
    _open = true;
    showModalBottomSheet<void>(
      context: _context,
      isDismissible: false,
      enableDrag: false,
      showDragHandle: false,
      builder: (_) => PaymentProgressSheet(
        state: state,
        onTryAgain: () {
          close();
          onTryAgain?.call();
        },
        onClose: close,
      ),
    ).whenComplete(() => _open = false);
  }

  void close() {
    if (!_open || !_context.mounted) return;
    _open = false;
    Navigator.of(_context).pop();
  }

  void dispose() => state.dispose();
}

class PaymentProgressSheet extends StatelessWidget {
  const PaymentProgressSheet({
    super.key,
    required this.state,
    required this.onTryAgain,
    required this.onClose,
  });

  final ValueListenable<PaymentProgressState> state;
  final VoidCallback onTryAgain;
  final VoidCallback onClose;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    return PopScope(
      canPop: false,
      child: SafeArea(
        top: false,
        child: ValueListenableBuilder<PaymentProgressState>(
          valueListenable: state,
          builder: (context, s, _) {
            final title = switch (s.stage) {
              PaymentProgressStage.processing => tr('Processing your payment'),
              PaymentProgressStage.success => s.title ?? tr('Payment successful'),
              PaymentProgressStage.failed => s.title ?? tr("Payment didn't go through"),
            };
            final detail = s.detail ??
                switch (s.stage) {
                  PaymentProgressStage.processing => tr('Processing payment may take a couple of seconds'),
                  PaymentProgressStage.success => tr('Taking you to your order...'),
                  PaymentProgressStage.failed => tr('Nothing was charged. You can try again.'),
                };
            return Padding(
              key: Key('payment-progress-${s.stage.name}'),
              padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 32, TastySpacing.marginPage, 24),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  SizedBox(
                    height: 72,
                    child: Center(
                      child: AnimatedSwitcher(
                        duration: const Duration(milliseconds: 250),
                        child: switch (s.stage) {
                          PaymentProgressStage.processing => const ProcessingArt(key: ValueKey('art')),
                          PaymentProgressStage.success => const _ResultMark(key: ValueKey('ok'), success: true),
                          PaymentProgressStage.failed => const _ResultMark(key: ValueKey('ko'), success: false),
                        },
                      ),
                    ),
                  ),
                  const SizedBox(height: 16),
                  Text(title, textAlign: TextAlign.center, style: text.titleMedium),
                  const SizedBox(height: 6),
                  Text(
                    detail,
                    textAlign: TextAlign.center,
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                  if (s.stage == PaymentProgressStage.success) ...[
                    const SizedBox(height: 16),
                    Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 48),
                      child: ClipRRect(
                        borderRadius: TastyRadii.fullRadius,
                        child: LinearProgressIndicator(
                          minHeight: 3,
                          color: _green(Theme.of(context).brightness),
                          backgroundColor: scheme.surfaceContainerHigh,
                          value: PaymentProgress.animate ? null : 1,
                        ),
                      ),
                    ),
                  ],
                  if (s.stage == PaymentProgressStage.failed) ...[
                    const SizedBox(height: 20),
                    FilledButton(
                      key: const Key('payment-progress-try-again'),
                      onPressed: onTryAgain,
                      child: Text(tr('Try again')),
                    ),
                    const SizedBox(height: 8),
                    TextButton(
                      key: const Key('payment-progress-close'),
                      onPressed: onClose,
                      child: Text(tr('Close')),
                    ),
                  ],
                  if (s.stage == PaymentProgressStage.processing) ...[
                    const SizedBox(height: 12),
                    TextButton(
                      key: const Key('payment-progress-hide'),
                      onPressed: onClose,
                      child: Text(tr('Hide')),
                    ),
                  ],
                ],
              ),
            );
          },
        ),
      ),
    );
  }
}

Color _green(Brightness b) => b == Brightness.dark ? const Color(0xFF81C784) : const Color(0xFF2E7D32);

/// A switch whose knob slides, then a card: the two take turns, as the
/// processing art in HungerStation's sheet.
class ProcessingArt extends StatefulWidget {
  const ProcessingArt({super.key});

  @override
  State<ProcessingArt> createState() => _ProcessingArtState();
}

class _ProcessingArtState extends State<ProcessingArt> with SingleTickerProviderStateMixin {
  late final AnimationController _loop = AnimationController(vsync: this, duration: const Duration(milliseconds: 3200));

  @override
  void initState() {
    super.initState();
    if (PaymentProgress.animate) _loop.repeat();
  }

  @override
  void dispose() {
    _loop.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final deep = dark ? const Color(0xFF8F87E8) : const Color(0xFF3C3489);
    final soft = dark ? const Color(0xFF534AB7) : const Color(0xFF7F77DD);
    return AnimatedBuilder(
      animation: _loop,
      builder: (context, _) {
        final t = _loop.value;
        final showCard = t >= 0.5;
        // Within each half: the knob slides across and back.
        final half = (t % 0.5) / 0.5;
        final knob = Curves.easeInOut.transform(math.min(1.0, half < 0.5 ? half * 2 : (1 - half) * 2));
        return AnimatedSwitcher(
          duration: const Duration(milliseconds: 200),
          child: showCard
              ? Container(
                  key: const ValueKey('card'),
                  width: 72,
                  height: 48,
                  decoration: BoxDecoration(
                    color: soft,
                    border: Border.all(color: deep, width: 3),
                    borderRadius: BorderRadius.circular(8),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.end,
                    children: [
                      const SizedBox(height: 10),
                      Container(height: 7, color: TastyColors.primary),
                      const SizedBox(height: 8),
                      Padding(
                        padding: const EdgeInsets.only(right: 8),
                        child: Container(
                          width: 14,
                          height: 8,
                          decoration: BoxDecoration(color: TastyColors.primary, borderRadius: BorderRadius.circular(2)),
                        ),
                      ),
                    ],
                  ),
                )
              : Container(
                  key: const ValueKey('switch'),
                  width: 64,
                  height: 34,
                  padding: const EdgeInsets.all(5),
                  decoration: BoxDecoration(color: deep, borderRadius: BorderRadius.circular(17)),
                  child: Stack(
                    children: [
                      Align(
                        alignment: Alignment.centerRight,
                        child: Opacity(
                          opacity: 1 - knob,
                          child: Row(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              for (final o in [0.6, 1.0]) ...[
                                Container(
                                  width: 7,
                                  height: 7,
                                  decoration: BoxDecoration(color: soft.withValues(alpha: o), shape: BoxShape.circle),
                                ),
                                const SizedBox(width: 4),
                              ],
                            ],
                          ),
                        ),
                      ),
                      Align(
                        alignment: Alignment(-1 + 2 * knob, 0),
                        child: Container(
                          width: 24,
                          height: 24,
                          decoration: const BoxDecoration(color: Colors.white, shape: BoxShape.circle),
                        ),
                      ),
                    ],
                  ),
                ),
        );
      },
    );
  }
}

/// A green check that pops in, or a red cross.
class _ResultMark extends StatelessWidget {
  const _ResultMark({super.key, required this.success});

  final bool success;

  @override
  Widget build(BuildContext context) {
    final b = Theme.of(context).brightness;
    final color = success ? _green(b) : TastyColors.discountFor(b);
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: PaymentProgress.animate ? 0.3 : 1, end: 1),
      duration: const Duration(milliseconds: 450),
      curve: Curves.easeOutBack,
      builder: (context, scale, child) => Transform.scale(scale: scale, child: child),
      child: Container(
        width: 64,
        height: 64,
        decoration: BoxDecoration(color: color, shape: BoxShape.circle),
        child: Icon(
          success ? Icons.check_rounded : Icons.close_rounded,
          size: 38,
          color: b == Brightness.dark ? Colors.black : Colors.white,
        ),
      ),
    );
  }
}
