import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../checkout/order_payment.dart';
import '../checkout/pay_step.dart';
import '../session/customer_services.dart';
import 'order_words.dart';

/// "Pay now" for a mobile-money order still waiting for its payment, from
/// the order list, the tracker or the receipt (customer app audit P0 item
/// 6). Leaving checkout used to strand such an order: it said "Sent to the
/// restaurant" and could not be paid any more.
///
/// Resolves to true when the order was paid, false when it was cancelled,
/// and null when the sheet was simply closed.
Future<bool?> showPayNowSheet(BuildContext context, CustomerOrder order) {
  return showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    showDragHandle: true,
    builder: (_) => _PayNowSheet(order: order),
  );
}

/// The "Pay now" button, shown only for an order that can still be paid.
class PayNowButton extends StatelessWidget {
  const PayNowButton({super.key, required this.order, this.onDone});

  final CustomerOrder order;

  /// Called after the sheet closes with a payment or a cancellation.
  final Future<void> Function()? onDone;

  @override
  Widget build(BuildContext context) {
    if (!order.canPayNow) return const SizedBox.shrink();

    return FilledButton.icon(
      key: Key('pay-now-${order.id}'),
      icon: const Icon(Icons.phone_android),
      label: Text(tr('Pay now')),
      onPressed: () async {
        final result = await showPayNowSheet(context, order);
        if (result != null) await onDone?.call();
      },
    );
  }
}

class _PayNowSheet extends StatefulWidget {
  const _PayNowSheet({required this.order});

  final CustomerOrder order;

  @override
  State<_PayNowSheet> createState() => _PayNowSheetState();
}

class _PayNowSheetState extends State<_PayNowSheet> {
  late final TextEditingController _phone = TextEditingController(
    text: CustomerServices.instance.session.profile?.phone ?? '',
  );

  late final OrderPayment _payment = OrderPayment(
    session: CustomerServices.instance.session,
    order: widget.order,
    methodLabel: OrderWords.paymentMethod(widget.order.paymentMethod),
    timeout: _timeLeft(widget.order),
  );

  /// What is left of the time the order waits for its payment.
  static Duration _timeLeft(CustomerOrder order) {
    final due = order.paymentDueAt;
    if (due == null) return const Duration(minutes: 15);
    final left = due.difference(DateTime.now());
    return left < const Duration(minutes: 1) ? const Duration(minutes: 1) : left;
  }

  @override
  void dispose() {
    _phone.dispose();
    _payment.dispose();
    super.dispose();
  }

  Future<void> _pay() async {
    final paid = await _payment.pay(_phone.text);
    if (!mounted || !paid) return;
    Navigator.of(context).pop(true);
  }

  Future<void> _cancel() async {
    final cancelled = await _payment.cancel();
    if (!mounted || !cancelled) return;
    final messenger = ScaffoldMessenger.maybeOf(context);
    Navigator.of(context).pop(false);
    messenger?.showSnackBar(SnackBar(content: Text(tr('Your order was cancelled. Nothing was charged.'))));
  }

  @override
  Widget build(BuildContext context) {
    return SafeArea(
      child: Padding(
        padding: EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          0,
          TastySpacing.marginPage,
          TastySpacing.marginPage + MediaQuery.viewInsetsOf(context).bottom,
        ),
        child: ListenableBuilder(
          listenable: _payment,
          builder: (context, _) => PayStep(
            key: const Key('pay-now-sheet'),
            payment: _payment,
            phoneController: _phone,
            amount: formatMoney(widget.order.leftToPay, widget.order.currency),
            onPay: _pay,
            onCancel: _cancel,
          ),
        ),
      ),
    );
  }
}
