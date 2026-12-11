import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../widgets/demo_mode.dart';
import 'order_payment.dart';

/// Paying a mobile-money order that is waiting for its payment: at checkout,
/// and from the order later with "Pay now" (customer app audit P0 items 5
/// and 6).
///
/// While the phone is asked to approve, a countdown shows how long is left
/// and the customer can stop waiting or cancel at any time. When the time
/// runs out they can send the request again, pay another way, or cancel.
class PayStep extends StatelessWidget {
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
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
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
            'amount': amount,
            'method': payment.methodLabel,
          }),
          style: text.titleSmall,
        ),
        const SizedBox(height: 4),
        Text(
          tr('Your order is kept for {minutes} minutes while you pay.', {
            'minutes': payment.timeout.inMinutes,
          }),
          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
        ),
        const SizedBox(height: TastySpacing.stackSm),
        TextField(
          key: const Key('checkout-pay-phone'),
          controller: phoneController,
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
              child: Row(
                key: const Key('checkout-payment-waiting'),
                children: [
                  const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2)),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      left == null
                          ? tr('Approve the payment on your phone.')
                          : tr('Approve the payment on your phone · {time} left', {'time': clock(left)}),
                      key: const Key('checkout-payment-countdown'),
                      style: text.bodySmall,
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
            onPressed: onPay,
            style: FilledButton.styleFrom(
              backgroundColor: scheme.primaryContainer,
              foregroundColor: scheme.onPrimaryContainer,
              padding: const EdgeInsets.symmetric(vertical: 16),
            ),
            child: Text(
              failure == null
                  ? tr('Pay {amount}', {'amount': amount})
                  : payment.timedOut
                      ? tr('Check again')
                      : tr('Try again'),
              style: text.titleSmall?.copyWith(color: scheme.onPrimaryContainer),
            ),
          ),
        if (!waiting && failure != null && onPayAnotherWay != null)
          TextButton(
            key: const Key('checkout-pay-another-way'),
            onPressed: onPayAnotherWay,
            child: Text(tr('Pay another way')),
          ),
        // Always there: a customer can give up at any moment (P0 item 5).
        TextButton(
          key: const Key('checkout-cancel-unpaid'),
          onPressed: onCancel,
          child: Text(tr('Cancel order')),
        ),
      ],
    );
  }
}
