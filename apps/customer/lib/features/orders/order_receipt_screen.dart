import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../config/company_details.dart';
import '../../domain/models/checkout_models.dart';
import '../../domain/models/order_models.dart';
import '../../features/checkout/idempotency_key.dart';
import '../../services/receipt_pdf.dart';
import '../../widgets/help_sheet.dart';
import '../../widgets/order_timeline.dart';
import '../rewards/points_earned_line.dart';
import '../support/refund_words.dart';
import '../session/customer_services.dart';
import 'order_rating_card.dart';
import 'order_words.dart';
import 'pay_now.dart';
import 'reorder.dart';
import 'tip_payment.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../catalogue/city_clock.dart';

/// "UTC+01:00", the zone a time on a receipt is in (QA TL-041), from the
/// phone's own clock at that moment.
String timeZoneLabel(DateTime local) {
  final offset = local.timeZoneOffset;
  final sign = offset.isNegative ? '-' : '+';
  final minutes = offset.inMinutes.abs();
  final hours = (minutes ~/ 60).toString().padLeft(2, '0');
  final rest = (minutes % 60).toString().padLeft(2, '0');
  return 'UTC$sign$hours:$rest';
}

/// When an order happened, on the city's clock as the restaurant and admin
/// see it, with the city named: "11 Dec 2026 09:25 (Kinshasa time)"
/// (staging QA P10, R10). It used to be the phone's clock with "UTC+02:00",
/// while the booking beside it was in Kinshasa time. A zone the app does not
/// know keeps the phone's clock and its UTC offset (QA TL-041).
String orderTimeLabel(MaterialLocalizations l, DateTime at, {String? timezone}) {
  final known = CityClock.knows(timezone);
  final wall = CityClock.wall(at, timezone: timezone);
  final when = '${l.formatMediumDate(wall)} ${l.formatTimeOfDay(TimeOfDay.fromDateTime(wall))}';
  return known
      ? '$when (${tr('{city} time', {'city': CityClock.cityOf(timezone)})})'
      : '$when (${timeZoneLabel(at.toLocal())})';
}

/// One order, as the server recorded it.
///
/// Every line is the snapshot taken when the order was placed: the restaurant
/// and branch names, the address, the item names, their unit prices, the fee,
/// the discount and the total. Nothing is joined back to the live menu, which
/// is what makes a receipt from last month still true after the restaurant
/// renames a dish or puts its prices up.
///
/// Absent by design: the handover code. It is a credential, it rotates, and a
/// receipt is exactly the wrong place to keep one.
class OrderReceiptScreen extends StatefulWidget {
  const OrderReceiptScreen({super.key, required this.orderId});

  final String orderId;

  @override
  State<OrderReceiptScreen> createState() => _OrderReceiptScreenState();
}

class _OrderReceiptScreenState extends State<OrderReceiptScreen> {
  CustomerOrder? _order;
  bool _loading = true;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final order = await CustomerServices.instance.orders.receipt(widget.orderId);

    if (!mounted) return;

    setState(() {
      _order = order;
      _loading = false;
    });
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final order = _order;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        title: Text(order?.reference ?? tr('Receipt')),
        // Help on this order, from the order itself (plan S1).
        actions: [
          if (order != null)
            TextButton(
              key: const Key('receipt-help'),
              onPressed: () => _help(order),
              child: Text(tr('Help')),
            ),
        ],
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : order == null
              ? Center(
                  child: Padding(
                    padding: const EdgeInsets.all(TastySpacing.marginPage),
                    child: Text(
                      tr('We could not load this receipt.'),
                      key: const Key('receipt-failed'),
                      style: text.bodyLarge,
                    ),
                  ),
                )
              : ListView(
                  padding: const EdgeInsets.all(TastySpacing.marginPage),
                  children: [
                    Text(order.restaurant ?? tr('Your order'), style: text.headlineSmall),
                    if (order.branch != null)
                      Text(
                        order.branch!,
                        style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                    // When and how it ended (audit CA-29): the receipt had
                    // neither a date nor a status.
                    const SizedBox(height: TastySpacing.stackSm),
                    Text(
                      '${_dateLabel(context, order)} · ${order.canPayNow ? tr('Waiting for payment') : _statusLabel(order.status)}',
                      key: const Key('receipt-date-status'),
                      style: text.bodyMedium,
                    ),
                    // Each step and, when the server says, its time (plan
                    // §2.12).
                    const SizedBox(height: TastySpacing.gutterCard),
                    KeyedSubtree(key: const Key('receipt-timeline'), child: OrderTimeline(order: order)),
                    // The points this order earned (plan A1).
                    if (order.status == 'delivered') PointsEarnedLine(order: order),
                    // The same dishes again, from today's menu (plan RO2,
                    // QA TL-041).
                    // Cancelled ones too (staging QA R13).
                    if (canOrderAgain(order)) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: FilledButton.icon(
                          key: const Key('receipt-order-again'),
                          icon: const Icon(Icons.replay),
                          label: Text(tr('Order again')),
                          onPressed: () => reorderOrder(context, order),
                        ),
                      ),
                    ],
                    // Not paid yet: pay from here (customer app audit P0
                    // item 6).
                    if (order.canPayNow) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(
                        tr('The restaurant gets your order once it is paid.'),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                      Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: PayNowButton(order: order, onDone: _load),
                      ),
                    ],
                    // Ordered for later (tracker G-124): the time chosen, and
                    // a free cancellation until it goes to the restaurant.
                    if (order.scheduledFor != null) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(
                        tr('For {time}', {'time': OrderWords.scheduledWhen(order)}),
                        key: const Key('receipt-scheduled-for'),
                        style: text.titleSmall,
                      ),
                    ],
                    if (order.isScheduled && order.canCancel != false) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(
                        tr('You can cancel at no cost until it goes to the restaurant.'),
                        style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                      Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: TextButton.icon(
                          key: const Key('receipt-cancel-scheduled'),
                          icon: const Icon(Icons.event_busy),
                          label: Text(tr('Cancel this order')),
                          onPressed: _cancelling ? null : () => _cancelScheduled(order),
                        ),
                      ),
                    ],
                    // Left at the door, with the driver's photo (feature #41).
                    if (order.leftAtDoor) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(tr('Left at your door'), key: const Key('receipt-left-at-door'), style: text.titleSmall),
                      if (order.proofPhotoUrl != null) ...[
                        const SizedBox(height: TastySpacing.stackSm),
                        ClipRRect(
                          borderRadius: TastyRadii.cardRadius,
                          child: Image.network(
                            order.proofPhotoUrl!,
                            key: const Key('receipt-proof-photo'),
                            height: 220,
                            fit: BoxFit.cover,
                            // A private link that expires within minutes:
                            // reopening the order gives a new one.
                            errorBuilder: (_, _, _) => Text(
                              tr('Open the order again to see the photo.'),
                              style: text.bodySmall,
                            ),
                          ),
                        ),
                      ],
                    ],
                    // The driver could not hand it over (audit G-131).
                    if (order.deliveryFailureMessage != null) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(
                        order.deliveryFailureMessage!,
                        key: const Key('receipt-delivery-failed'),
                        style: text.bodyMedium?.copyWith(color: scheme.error),
                      ),
                    ],
                    if (order.isPickup) ...[
                      const SizedBox(height: TastySpacing.stackSm),
                      Text(tr('Collected at the restaurant'), key: const Key('receipt-pickup'), style: text.bodyMedium),
                    ],
                    const SizedBox(height: TastySpacing.gutterCard),
                    if (order.addressLine != null && !order.isPickup) ...[
                      Text(OrderWords.addressHeading(order), key: const Key('receipt-address-heading'), style: text.labelMedium),
                      Text(order.addressLine!, style: text.bodyMedium),
                      if (order.address?['instructions'] != null)
                        Text(
                          order.address!['instructions'] as String,
                          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      const SizedBox(height: TastySpacing.gutterCard),
                    ],
                    Text(tr('Items'), style: text.labelMedium),
                    const SizedBox(height: TastySpacing.stackSm),
                    for (final line in order.items) ...[
                      Row(
                        children: [
                          Expanded(
                            child: Text('${line.quantity}× ${line.name}', style: text.bodyMedium),
                          ),
                          Text(_money(line.lineTotalCentimes), style: text.bodyMedium),
                        ],
                      ),
                      for (final modifier in line.modifiers)
                        Padding(
                          padding: const EdgeInsets.only(left: 16),
                          child: Text(
                            modifier.name,
                            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                          ),
                        ),
                      if (line.notes != null)
                        Padding(
                          padding: const EdgeInsets.only(left: 16),
                          child: Text(
                            line.notes!,
                            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                          ),
                        ),
                      const SizedBox(height: 6),
                    ],
                    if (order.totals != null) ...[
                      const Divider(height: TastySpacing.stackLg),
                      _row(context, tr('Subtotal'), _money(order.totals!.subtotalCentimes)),
                      // A pickup has no delivery (audit G-131).
                      if (!order.isPickup)
                        _row(context, tr('Delivery'), _money(order.totals!.deliveryFeeCentimes)),
                      // Busy-time delivery fee (tracker G-124).
                      if (order.totals!.busyFeeCentimes > 0)
                        _row(context, tr('Busy-time delivery fee'), _money(order.totals!.busyFeeCentimes)),
                      // Fee rules and tax (audit G-115).
                      if (order.totals!.smallOrderFeeCentimes > 0)
                        _row(context, tr('Small order fee'), _money(order.totals!.smallOrderFeeCentimes)),
                      if (order.totals!.taxCentimes > 0)
                        _row(
                          context,
                          order.totals!.taxInclusive
                              ? tr('{label} included', {'label': order.totals!.taxLabel ?? tr('Tax')})
                              : (order.totals!.taxLabel ?? tr('Tax')),
                          _money(order.totals!.taxCentimes),
                        ),
                      // Taken off because the restaurant ran out (audit G-131).
                      for (final adjustment in order.adjustments)
                        _row(
                          context,
                          adjustment.refundDue
                              ? tr('Taken off: {quantity}× {item} (refund due)', {'quantity': adjustment.quantity, 'item': adjustment.item})
                              : tr('Taken off: {quantity}× {item}', {'quantity': adjustment.quantity, 'item': adjustment.item}),
                          '−${_money(adjustment.amountCentimes)}',
                        ),
                      if (order.totals!.loyaltyPointsRedeemed > 0)
                        _row(
                          context,
                          tr('{loyaltyPointsRedeemed} points', {'loyaltyPointsRedeemed': order.totals!.loyaltyPointsRedeemed}),
                          '−${_money(order.totals!.discountCentimes)}',
                        ),
                      // A tip chosen at checkout is paid with the order:
                      // above the total, and in it, so this page says the
                      // same amount checkout did (QA TL-058). All of it is
                      // the driver's.
                      if (order.tipCentimes > 0 && order.amountDue > order.totalCentimes)
                        _row(context, tr('Tip for your driver'), formatMoney(order.tipCentimes, order.currency)),
                      const SizedBox(height: TastySpacing.stackSm),
                      _row(context, tr('Total'), _money(order.amountDue), emphasis: true),
                      // How it is paid (TL-041).
                      if (order.paymentMethod != null)
                        _row(context, tr('Payment'), OrderWords.paymentMethod(order.paymentMethod)),
                      // A tip given after delivery was paid on its own.
                      if (order.tipCentimes > 0 && order.amountDue <= order.totalCentimes)
                        _row(context, tr('Tip for your driver'), formatMoney(order.tipCentimes, order.currency)),
                      // Money agreed back on a problem they reported: how
                      // much, how and by when (QA D8). The total above is
                      // what was paid; this is what comes back.
                      for (final (i, refund) in order.refunds.indexed) ...[
                        const SizedBox(height: TastySpacing.stackSm),
                        _row(
                          context,
                          refund.route == 'points' ? tr('Given back in points') : tr('Refund agreed'),
                          '−${formatMoney(refund.amountMinor, refund.currency)}',
                        ),
                        Text(
                          disputeRefundSentence(refund),
                          key: Key('receipt-refund-$i'),
                          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      ],
                      // Not on a pick-up: there is no delivery (staging QA R10).
                      if (order.totals!.deliveryFeeIsPlaceholder && !order.isPickup) ...[
                        const SizedBox(height: TastySpacing.stackSm),
                        Text(
                          tr('The delivery fee depends on how far you are from the restaurant.'),
                          key: const Key('receipt-fee-basis'),
                          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      ],
                    ],
                    const SizedBox(height: TastySpacing.gutterCard),
                    OutlinedButton.icon(
                      key: const Key('receipt-share-pdf'),
                      icon: const Icon(Icons.picture_as_pdf_outlined),
                      label: Text(tr('Share receipt (PDF)')),
                      onPressed: () => shareOrderReceiptPdf(
                        order,
                        title: tr('Your order'),
                        dateLabel: _dateLabel(context, order),
                        statusLabel: _statusLabel(order.status),
                        labels: {
                          'restaurant': tr('Restaurant'),
                          'date': tr('Date'),
                          'status': tr('Status'),
                          'deliveredTo': OrderWords.addressHeading(order),
                          'payment': tr('Payment'),
                          'paymentMethod': OrderWords.paymentMethod(order.paymentMethod),
                          'subtotal': tr('Subtotal'),
                          'delivery': tr('Delivery'),
                          'discount': tr('Points discount'),
                          'total': tr('Total'),
                          'tip': tr('Tip for your driver'),
                          'soldBy': tr('Sold by'),
                          'orderedThrough': tr('Ordered through'),
                        },
                      ),
                    ),
                    // Who sold it and how to reach them (QA TL-041).
                    const SizedBox(height: TastySpacing.gutterCard),
                    _BusinessDetails(order: order),
                    const SizedBox(height: TastySpacing.gutterCard),
                    OutlinedButton.icon(
                      key: const Key('receipt-get-help'),
                      icon: const Icon(Icons.support_agent_outlined),
                      label: Text(tr('Get help with this order')),
                      onPressed: () => _help(order),
                    ),
                    // Thank the driver within a day of delivery (tracker #54).
                    if (order.canTipAt(DateTime.now())) ...[
                      const SizedBox(height: TastySpacing.gutterCard),
                      FilledButton.tonalIcon(
                        key: const Key('receipt-add-tip'),
                        icon: const Icon(Icons.volunteer_activism),
                        label: Text(tr('Tip your driver')),
                        onPressed: () => _addTip(order),
                      ),
                    ],
                    // Rate it once it has arrived (audit G-111).
                    if (order.status == 'delivered') OrderRatingCard(orderId: order.id),
                    // Why, in plain words from the reason's code, and what
                    // happens to the money (customer app audit P0 item 7).
                    if (OrderWords.cancellationReason(order) != null) ...[
                      const SizedBox(height: TastySpacing.gutterCard),
                      Text(
                        tr('Cancelled: {cancellationReason}', {'cancellationReason': OrderWords.cancellationReason(order)}),
                        key: const Key('receipt-cancel-reason'),
                        style: text.bodyMedium?.copyWith(color: scheme.error),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        OrderWords.moneyAfterCancel(order),
                        key: const Key('receipt-cancel-money'),
                        style: text.bodyMedium,
                      ),
                    ],
                  ],
                ),
    );
  }

  bool _cancelling = false;

  /// Cancel an order for later before it goes to the restaurant (G-124).
  Future<void> _cancelScheduled(CustomerOrder order) async {
    final sure = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(tr('Cancel this order?')),
        // A refund is mentioned only when something was paid (TL-041).
        content: Text(
          order.paidAt != null
              ? tr('It has not gone to the restaurant yet, so nothing is charged. A payment already made is refunded.')
              : tr('It has not gone to the restaurant yet, so nothing is charged.'),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.of(dialogContext).pop(false), child: Text(tr('Keep it'))),
          FilledButton(
            key: const Key('receipt-cancel-confirm'),
            onPressed: () => Navigator.of(dialogContext).pop(true),
            child: Text(tr('Cancel this order')),
          ),
        ],
      ),
    );

    if (sure != true || !mounted) return;
    setState(() => _cancelling = true);

    final result = await CustomerServices.instance.session.ordering
        .cancelOrder(order.id, idempotencyKey: newIdempotencyKey());

    if (!mounted) return;
    final failure = result.failureOrNull;
    setState(() {
      _cancelling = false;
      _order = result.valueOrNull ?? _order;
    });
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text(failure?.message ?? tr('Your order was cancelled.'))),
    );
  }

  /// Help with this order (plan S1): the choices that fit it.
  Future<void> _help(CustomerOrder order) => showOrderHelpSheet(context, order, onChanged: _load);

  /// Tip the driver after delivery: an amount, a network and a number.
  Future<void> _addTip(CustomerOrder order) async {
    final paid = await showDriverTipSheet(context, order);

    if (!paid || !mounted) return;
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text(tr('Thank you. All of your tip goes to your driver.'))),
    );
    await _load();
  }

  static String _dateLabel(BuildContext context, CustomerOrder order) {
    final at = order.deliveredAt ?? order.placedAt;
    if (at == null) return '';
    return orderTimeLabel(MaterialLocalizations.of(context), at, timezone: order.scheduledTimezone);
  }

  static String _statusLabel(String status) => switch (status) {
        'scheduled' => tr('For later'),
        'placed' => tr('Sent to the restaurant'),
        'accepted' => tr('Accepted'),
        'preparing' => tr('Being prepared'),
        'ready' => tr('Ready'),
        'dispatched' => tr('Driver assigned'),
        'picked_up' => tr('On the way'),
        'delivered' => tr('Delivered'),
        'cancelled' => tr('Cancelled'),
        _ => status,
      };

  Widget _row(BuildContext context, String label, String value, {bool emphasis = false}) {
    final style = emphasis
        ? Theme.of(context).textTheme.titleMedium
        : Theme.of(context).textTheme.bodyMedium;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 2),
      child: Row(
        children: [
          Expanded(child: Text(label, style: style)),
          Text(value, style: style),
        ],
      ),
    );
  }
}

/// Who sold the order and how to reach them (QA TL-041): the restaurant and
/// branch, then TastyLife's own details once the owner has filled them in,
/// and the support lines.
class _BusinessDetails extends StatelessWidget {
  const _BusinessDetails({required this.order});

  final CustomerOrder order;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final muted = text.bodySmall?.copyWith(color: Theme.of(context).colorScheme.onSurfaceVariant);
    final seller = [order.restaurant, order.branch].whereType<String>().join(' · ');

    return Column(
      key: const Key('receipt-business'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (seller.isNotEmpty) ...[
          Text(tr('Sold by'), style: text.labelMedium),
          Text(seller, style: text.bodyMedium),
          const SizedBox(height: TastySpacing.stackSm),
        ],
        Text(tr('Ordered through'), style: text.labelMedium),
        if (CompanyDetails.legalDetailsComplete) ...[
          Text(CompanyDetails.legalEntityName, style: text.bodyMedium),
          Text(CompanyDetails.registeredAddress, style: muted),
        ] else
          Text('TastyLife', style: text.bodyMedium),
        Text(
          '${CompanyDetails.supportPhone} · ${CompanyDetails.supportEmail}',
          key: const Key('receipt-support-contact'),
          style: muted,
        ),
      ],
    );
  }
}

/// Tip the driver after delivery (tracker #54): true once paid. From the
/// receipt and the delivered tracking screen (plan T5).
Future<bool> showDriverTipSheet(BuildContext context, CustomerOrder order) async {
  final paid = await showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    showDragHandle: true,
    builder: (_) => _TipSheet(order: order),
  );
  return paid == true;
}

/// Choose a tip, a mobile-money network and the number to pay from, and pay
/// (tracker #54). Pops true once the provider confirms it.
class _TipSheet extends StatefulWidget {
  const _TipSheet({required this.order});

  final CustomerOrder order;

  @override
  State<_TipSheet> createState() => _TipSheetState();
}

class _TipSheetState extends State<_TipSheet> {
  late final TipPayment _payment = TipPayment(session: CustomerServices.instance.session, order: widget.order);
  late final TextEditingController _phone = TextEditingController(
    text: CustomerServices.instance.session.profile?.phone ?? '',
  );
  List<PaymentMethodOption> _networks = const [];
  String? _network;
  int _amount = 0;

  @override
  void initState() {
    super.initState();
    final presets = widget.order.tipOptions?.presets ?? const <int>[];
    if (presets.isNotEmpty) _amount = presets.first;
    _loadNetworks();
  }

  Future<void> _loadNetworks() async {
    final result = await CustomerServices.instance.session.ordering.paymentOptions();
    if (!mounted) return;
    final options = result.valueOrNull ?? PaymentOptions.cashOnly;
    setState(() {
      _networks = options.available.where((m) => m.prepaid).toList(growable: false);
      _network = _networks.isEmpty ? null : _networks.first.id;
    });
  }

  @override
  void dispose() {
    _payment.dispose();
    _phone.dispose();
    super.dispose();
  }

  Future<void> _pay() async {
    final network = _network;
    if (network == null) return;
    final paid = await _payment.pay(amountCentimes: _amount, method: network, phone: _phone.text);
    if (!mounted || !paid) return;
    Navigator.of(context).pop(true);
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final presets = widget.order.tipOptions?.presets ?? const <int>[];

    return Padding(
      padding: EdgeInsets.fromLTRB(
        TastySpacing.marginPage,
        0,
        TastySpacing.marginPage,
        TastySpacing.marginPage + MediaQuery.of(context).viewInsets.bottom,
      ),
      child: ListenableBuilder(
        listenable: _payment,
        builder: (context, _) => Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(tr('Tip your driver'), style: text.titleMedium),
            const SizedBox(height: 4),
            Text(tr('All of it goes to your driver.'), style: text.bodySmall),
            const SizedBox(height: TastySpacing.stackSm),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final preset in presets)
                  ChoiceChip(
                    key: Key('after-tip-$preset'),
                    label: Text(formatMoney(preset, widget.order.currency)),
                    selected: _amount == preset,
                    onSelected: _payment.isPaying ? null : (_) => setState(() => _amount = preset),
                  ),
              ],
            ),
            const SizedBox(height: TastySpacing.stackSm),
            if (_networks.isEmpty)
              Text(tr('Tipping after delivery needs mobile money, which is not available right now.'), style: text.bodySmall)
            else ...[
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final network in _networks)
                    ChoiceChip(
                      key: Key('after-tip-network-${network.id}'),
                      label: Text(network.label),
                      selected: _network == network.id,
                      onSelected: _payment.isPaying ? null : (_) => setState(() => _network = network.id),
                    ),
                ],
              ),
              const SizedBox(height: TastySpacing.stackSm),
              TextField(
                key: const Key('after-tip-phone'),
                controller: _phone,
                keyboardType: TextInputType.phone,
                decoration: InputDecoration(labelText: tr('Mobile-money number')),
              ),
            ],
            if (_payment.failure != null) ...[
              const SizedBox(height: TastySpacing.stackSm),
              Text(_payment.failure!.message, style: text.bodySmall?.copyWith(color: scheme.error)),
            ],
            const SizedBox(height: TastySpacing.stackSm),
            FilledButton(
              key: const Key('after-tip-pay'),
              onPressed: _payment.isPaying || _network == null || _amount <= 0 ? null : _pay,
              child: Text(
                _payment.isPaying
                    ? tr('Check your phone to approve the payment')
                    : tr('Pay {amount}', {'amount': formatMoney(_amount, widget.order.currency)}),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

String _money(int centimes) {
  final francs = centimes ~/ 100;
  final digits = francs.toString();
  final buffer = StringBuffer();

  for (var i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) buffer.write(' ');
    buffer.write(digits[i]);
  }

  return '$buffer FC';
}
