import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../screens/customer/checkout_payment_screen.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import '../orders/order_words.dart';
import '../session/customer_services.dart';
import '../tracking/live_tracking_screen.dart';
import 'order_payment.dart';
import 'pay_step.dart';
import 'payment_resume.dart';

/// The payment of an order that waits for it, on a page of its own: where
/// the app opens again when it was left during a payment (plan P3).
///
/// When the phone had already been asked, the app goes straight back to
/// waiting for its answer; nothing is asked of the phone again unless the
/// customer taps to. Paid, it goes on to the order; cancelled, home.
class PaymentWaitingScreen extends StatefulWidget {
  const PaymentWaitingScreen({super.key, required this.order, required this.pending, this.resume});

  final CustomerOrder order;
  final PendingPayment pending;

  /// Where the waiting order is kept; the app's when null.
  final PaymentResume? resume;

  @override
  State<PaymentWaitingScreen> createState() => _PaymentWaitingScreenState();
}

class _PaymentWaitingScreenState extends State<PaymentWaitingScreen> {
  PaymentResume get _resume => widget.resume ?? PaymentResume.instance;

  late final TextEditingController _phone = TextEditingController(
    text: CustomerServices.instance.session.profile?.phone ?? '',
  );

  late final OrderPayment _payment = OrderPayment(
    session: CustomerServices.instance.session,
    order: widget.order,
    methodLabel: widget.pending.methodLabel.isNotEmpty
        ? widget.pending.methodLabel
        : OrderWords.paymentMethod(widget.order.paymentMethod),
    timeout: _timeLeft(widget.order),
  );

  static Duration _timeLeft(CustomerOrder order) {
    final due = order.paymentDueAt;
    if (due == null) return const Duration(minutes: 15);
    final left = due.difference(DateTime.now());
    return left < const Duration(minutes: 1) ? const Duration(minutes: 1) : left;
  }

  @override
  void initState() {
    super.initState();
    // The phone was asked before the app closed: the server hands back that
    // same payment, and the app waits for its answer again.
    if (widget.pending.started && _phone.text.trim().isNotEmpty) {
      WidgetsBinding.instance.addPostFrameCallback((_) => _pay());
    }
  }

  @override
  void dispose() {
    _phone.dispose();
    _payment.dispose();
    super.dispose();
  }

  Future<void> _pay() async {
    unawaited(_resume.remember(widget.pending.copyWith(started: true)));
    final paid = await _payment.pay(_phone.text);
    if (!mounted || !paid) return;
    await _resume.forget();
    if (!mounted) return;
    await Navigator.of(context).pushReplacement(
      MaterialPageRoute(builder: (_) => LiveTrackingScreen(orderId: widget.order.id, justPlaced: true)),
    );
  }

  Future<void> _cancel() async {
    final cancelled = await _payment.cancel();
    if (!mounted || !cancelled) return;
    await _resume.forget();
    if (!mounted) return;
    final messenger = ScaffoldMessenger.maybeOf(context);
    Navigator.of(context).maybePop();
    messenger?.showSnackBar(SnackBar(content: Text(tr('Your order was cancelled. Nothing was charged.'))));
  }

  /// Cancel this order and check out the same bag again, to pay another way.
  Future<void> _payAnotherWay() async {
    final cancelled = await _payment.cancel();
    if (!mounted || !cancelled) return;
    await _resume.forget();
    final basket = widget.pending.basket;
    if (basket != null) CartController.instance.restoreBasket(basket);
    if (!mounted) return;
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text(tr('That order was cancelled and nothing was charged. Choose another way to pay.'))),
    );
    await Navigator.of(context).pushReplacement(
      MaterialPageRoute(builder: (_) => const CheckoutPaymentScreen()),
    );
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final order = widget.order;
    final restaurant = (order.restaurant ?? '').trim();
    return Scaffold(
      key: const Key('payment-waiting-screen'),
      appBar: AppBar(title: Text(tr('Pay for your order'))),
      body: SafeArea(
        child: ListView(
          padding: EdgeInsets.fromLTRB(
            TastySpacing.marginPage,
            TastySpacing.stackSm,
            TastySpacing.marginPage,
            TastySpacing.marginPage + MediaQuery.viewInsetsOf(context).bottom,
          ),
          children: [
            Text(
              restaurant.isEmpty
                  ? tr('Order {reference}', {'reference': order.reference})
                  : '$restaurant · ${tr('Order {reference}', {'reference': order.reference})}',
              style: text.titleMedium,
            ),
            const SizedBox(height: TastySpacing.stackMd),
            ListenableBuilder(
              listenable: _payment,
              builder: (context, _) => PayStep(
                payment: _payment,
                phoneController: _phone,
                amount: formatMoney(order.leftToPay, order.currency),
                onPay: _pay,
                onCancel: _cancel,
                onPayAnotherWay: widget.pending.basket == null ? null : _payAnotherWay,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
