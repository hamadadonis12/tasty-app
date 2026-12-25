import 'dart:io' show Platform;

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
                        duration: TastyMotion.durationMd,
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
                  const SizedBox(height: 8),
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
                    const SizedBox(height: 24),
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

/// The waiting mark: an orange progress ring, the same as "Placing your
/// order" (UI audit: the old art was a sliding switch, which read as a
/// setting). Still while [PaymentProgress.animate] is off, so tests settle.
class ProcessingArt extends StatelessWidget {
  const ProcessingArt({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return SizedBox(
      width: 48,
      height: 48,
      child: CircularProgressIndicator(
        strokeWidth: 4,
        value: PaymentProgress.animate ? null : 0.25,
        color: scheme.primary,
        backgroundColor: scheme.primary.withValues(alpha: 0.15),
      ),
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
      duration: TastyMotion.durationLg,
      curve: TastyMotion.emphasizedDecelerate,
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
