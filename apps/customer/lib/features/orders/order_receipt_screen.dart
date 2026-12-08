import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/order_models.dart';
import '../../services/receipt_pdf.dart';
import '../session/customer_services.dart';
import 'order_rating_card.dart';
import '../../l10n/tr.dart';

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
      appBar: AppBar(title: Text(order?.reference ?? tr('Receipt'))),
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
                      '${_dateLabel(context, order)} · ${_statusLabel(order.status)}',
                      key: const Key('receipt-date-status'),
                      style: text.bodyMedium,
                    ),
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
                    if (order.addressLine != null) ...[
                      Text(tr('Delivered to'), style: text.labelMedium),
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
                      const SizedBox(height: TastySpacing.stackSm),
                      _row(context, tr('Total'), _money(order.totals!.totalCentimes), emphasis: true),
                      if (order.totals!.deliveryFeeIsPlaceholder) ...[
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
                          'deliveredTo': tr('Delivered to'),
                          'subtotal': tr('Subtotal'),
                          'delivery': tr('Delivery'),
                          'discount': tr('Points discount'),
                          'total': tr('Total'),
                        },
                      ),
                    ),
                    // Rate it once it has arrived (audit G-111).
                    if (order.status == 'delivered') OrderRatingCard(orderId: order.id),
                    if (order.cancellationReason != null) ...[
                      const SizedBox(height: TastySpacing.gutterCard),
                      Text(
                        tr('Cancelled: {cancellationReason}', {'cancellationReason': order.cancellationReason}),
                        style: text.bodyMedium?.copyWith(color: scheme.error),
                      ),
                    ],
                  ],
                ),
    );
  }

  static String _dateLabel(BuildContext context, CustomerOrder order) {
    final at = order.deliveredAt ?? order.placedAt;
    if (at == null) return '';
    final local = at.toLocal();
    final l = MaterialLocalizations.of(context);
    return '${l.formatMediumDate(local)} ${l.formatTimeOfDay(TimeOfDay.fromDateTime(local))}';
  }

  static String _statusLabel(String status) => switch (status) {
        'placed' => tr('Sent to the restaurant'),
        'accepted' => tr('Accepted'),
        'preparing' => tr('Being prepared'),
        'ready' => tr('Ready'),
        'dispatched' => tr('With a driver'),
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
