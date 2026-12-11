import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../widgets/demo_mode.dart';
import 'order_payment.dart';

/// Paying a mobile-money order that is waiting for its payment: at checkout,
/// and from the order later with "Pay now" (customer app audit P0 items 5
/// and 6).
///
/// While the phone is asked to approve, the steps are said plainly (check
/// your phone, enter your PIN, we carry on by ourselves), a countdown shows
/// how long the order is kept, and the customer can stop waiting or cancel
/// at any time. After a minute without an answer the request can be sent
/// again (plan P2). When the time runs out they can send the request again,
/// pay another way, or cancel.
class PayStep extends StatefulWidget {
  const PayStep({
    super.key,
    required this.payment,
    required this.phoneController,
    required this.amount,
    required this.onPay,
    required this.onCancel,
    this.onPayAnotherWay,
  });

  final OrderPayment payment;
  final TextEditingController phoneController;
  final String amount;
  final VoidCallback onPay;
  final VoidCallback onCancel;

  /// Cancel this order and choose another way to pay; null where that is
  /// not offered.
  final VoidCallback? onPayAnotherWay;

  /// "1:45".
  static String clock(int seconds) {
    final s = seconds < 0 ? 0 : seconds;
    return '${s ~/ 60}:${(s % 60).toString().padLeft(2, '0')}';
  }

  @override
  State<PayStep> createState() => _PayStepState();
}

class _PayStepState extends State<PayStep> {
  /// The time left to pay counts down by the second, waiting or not.
  Timer? _tick;

  @override
  void initState() {
    super.initState();
    _tick = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted) setState(() {});
    });
  }

  @override
  void dispose() {
    _tick?.cancel();
    super.dispose();
  }

  /// "Didn't get the prompt? Send again": the wait stops and the request is
  /// sent once more.
  Future<void> _sendAgain() async {
    await widget.payment.stopAndWait();
    if (!mounted) return;
    widget.onPay();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final payment = widget.payment;
    final failure = payment.failure;
    final waiting = payment.isPaying;
    final left = payment.secondsLeft;
    // Said only when the API says nothing is charged (tracker CA-14).
    final simulated = payment.attempt?.simulated ?? payment.simulated;

    return Column(
      key: const Key('checkout-pay-step'),
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (simulated) ...[
          DemoMode.banner(
            context,
            DemoMode.paymentNotice,
            icon: Icons.credit_card_off,
            key: const Key('demo-payment-notice'),
          ),
          const SizedBox(height: TastySpacing.stackSm),
        ],
        Text(
          tr('Pay {amount} with {method} to send your order to the restaurant.', {
            'amount': widget.amount,
            'method': payment.methodLabel,
          }),
          style: text.titleSmall,
        ),
        const SizedBox(height: 4),
        // Counted down to the API's deadline for the payment (plan P2).
        Text(
          tr('Your order is kept for {time} while you pay.', {'time': PayStep.clock(payment.secondsToPay)}),
          key: const Key('checkout-pay-deadline'),
          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
        ),
        const SizedBox(height: TastySpacing.stackSm),
        TextField(
          key: const Key('checkout-pay-phone'),
          controller: widget.phoneController,
          enabled: !waiting,
          keyboardType: TextInputType.phone,
          decoration: InputDecoration(
            labelText: tr('Mobile-money number'),
            isDense: true,
          ),
        ),
        const SizedBox(height: TastySpacing.stackSm),
        if (waiting)
          Padding(
            padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
            child: Semantics(
              liveRegion: true,
              child: Column(
                key: const Key('checkout-payment-waiting'),
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)),
                      const SizedBox(width: 8),
                      Expanded(
                        child: Text(
                          left == null
                              ? tr('Approve the payment on your phone.')
                              : tr('Approve the payment on your phone · {time} left', {'time': PayStep.clock(left)}),
                          key: const Key('checkout-payment-countdown'),
                          style: text.bodySmall,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: TastySpacing.stackSm),
                  // What to do, in order (plan P2).
                  for (final (i, step) in [
                    tr('Check your phone.'),
                    tr('Enter your PIN.'),
                    tr('We will carry on by ourselves.'),
                  ].indexed)
                    Text(
                      '${i + 1}. $step',
                      key: Key('checkout-pay-step-${i + 1}'),
                      style: text.bodyMedium,
                    ),
                  if (payment.offersResend)
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: TextButton(
                        key: const Key('checkout-pay-resend'),
                        onPressed: _sendAgain,
                        style: TextButton.styleFrom(padding: EdgeInsets.zero, minimumSize: const Size(48, 44)),
                        child: Text(tr('Didn\'t get the prompt? Send again')),
                      ),
                    ),
                ],
              ),
            ),
          )
        else if (failure != null)
          Padding(
            padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
            child: Text(
              failure.message,
              key: const Key('checkout-payment-error'),
              style: text.bodySmall?.copyWith(color: scheme.error),
            ),
          ),
        if (waiting)
          OutlinedButton(
            key: const Key('checkout-stop-waiting'),
            // Only once a request is on the phone; the first second or two
            // is the request itself.
            onPressed: left == null ? null : payment.stopWaiting,
            style: OutlinedButton.styleFrom(padding: const EdgeInsets.symmetric(vertical: 14)),
            child: Text(tr('Stop waiting')),
          )
        else
          FilledButton(
            key: const Key('checkout-pay'),
            onPressed: widget.onPay,
            style: FilledButton.styleFrom(
              backgroundColor: scheme.primaryContainer,
              foregroundColor: scheme.onPrimaryContainer,
              padding: const EdgeInsets.symmetric(vertical: 16),
            ),
            child: Text(
              failure == null
                  ? tr('Pay {amount}', {'amount': widget.amount})
                  : payment.timedOut
                      ? tr('Check again')
                      : tr('Try again'),
              style: text.titleSmall?.copyWith(color: scheme.onPrimaryContainer),
            ),
          ),
        if (!waiting && failure != null && widget.onPayAnotherWay != null)
          TextButton(
            key: const Key('checkout-pay-another-way'),
            onPressed: widget.onPayAnotherWay,
            child: Text(tr('Pay another way')),
          ),
        // Always there: a customer can give up at any moment (P0 item 5).
        TextButton(
          key: const Key('checkout-cancel-unpaid'),
          onPressed: widget.onCancel,
          child: Text(tr('Cancel order')),
        ),
      ],
    );
  }
}
