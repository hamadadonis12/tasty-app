import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;
import 'package:printing/printing.dart';

import '../config/company_details.dart';
import '../domain/models/order_models.dart';

pw.Widget _metaRow(String label, String value) => pw.Padding(
      padding: const pw.EdgeInsets.symmetric(vertical: 2),
      child: pw.Row(
        children: [
          pw.SizedBox(
            width: 110,
            child: pw.Text(label,
                style: const pw.TextStyle(fontSize: 10, color: PdfColor.fromInt(0xFF6B6B6B))),
          ),
          pw.Expanded(
            child: pw.Text(value,
                style: pw.TextStyle(fontSize: 10, fontWeight: pw.FontWeight.bold)),
          ),
        ],
      ),
    );

String _fmtFc(int fc) {
  final digits = fc.toString();
  final buf = StringBuffer();
  for (var i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) buf.write(' ');
    buf.write(digits[i]);
  }
  return '$buf FC';
}

/// The receipt of a real order, as a PDF to share, save or print
/// (audit CA-29). Built from what the server recorded - lines, options and
/// totals - never from what the phone remembers.
Future<void> shareOrderReceiptPdf(
  CustomerOrder order, {
  required String title,
  required String dateLabel,
  required String statusLabel,
  required Map<String, String> labels,
}) async {
  const orange = PdfColor.fromInt(0xFF895100);
  const muted = PdfColor.fromInt(0xFF6B6B6B);
  final totals = order.totals;
  final seller = [order.restaurant, order.branch].whereType<String>().join(' · ');

  String fc(int centimes) => _fmtFc((centimes / 100).round());

  final doc = pw.Document();
  doc.addPage(
    pw.Page(
      pageFormat: PdfPageFormat.a5,
      margin: const pw.EdgeInsets.all(28),
      build: (context) => pw.Column(
        crossAxisAlignment: pw.CrossAxisAlignment.start,
        children: [
          pw.Row(
            mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
            children: [
              pw.Text('TastyLife', style: pw.TextStyle(fontSize: 24, fontWeight: pw.FontWeight.bold, color: orange)),
              pw.Text(order.reference, style: const pw.TextStyle(fontSize: 11, color: muted)),
            ],
          ),
          pw.Divider(color: PdfColors.grey300),
          _metaRow(labels['restaurant']!, order.restaurant ?? title),
          _metaRow(labels['date']!, dateLabel),
          _metaRow(labels['status']!, statusLabel),
          if (order.addressLine != null && !order.isPickup) _metaRow(labels['deliveredTo']!, order.addressLine!),
          if (order.paymentMethod != null && labels['payment'] != null)
            _metaRow(labels['payment']!, labels['paymentMethod'] ?? order.paymentMethod!),
          pw.SizedBox(height: 12),
          for (final line in order.items) ...[
            pw.Row(
              children: [
                pw.Expanded(child: pw.Text('${line.quantity}x ${line.name}', style: const pw.TextStyle(fontSize: 11))),
                pw.Text(fc(line.lineTotalCentimes), style: const pw.TextStyle(fontSize: 11)),
              ],
            ),
            for (final modifier in line.modifiers)
              pw.Padding(
                padding: const pw.EdgeInsets.only(left: 12),
                child: pw.Text(modifier.name, style: const pw.TextStyle(fontSize: 9, color: muted)),
              ),
          ],
          if (totals != null) ...[
            pw.Divider(color: PdfColors.grey300),
            _metaRow(labels['subtotal']!, fc(totals.subtotalCentimes)),
            if (!order.isPickup) _metaRow(labels['delivery']!, fc(totals.deliveryFeeCentimes)),
            if (totals.discountCentimes > 0) _metaRow(labels['discount']!, '-${fc(totals.discountCentimes)}'),
            // The tip chosen at checkout is in the amount paid (QA TL-058).
            if (order.amountDue > order.totalCentimes && labels['tip'] != null)
              _metaRow(labels['tip']!, fc(order.amountDue - order.totalCentimes)),
            _metaRow(labels['total']!, fc(order.amountDue)),
          ],
          // Who sold it and how to reach them, as on the receipt screen
          // (QA TL-041).
          pw.Divider(color: PdfColors.grey300),
          if (seller.isNotEmpty && labels['soldBy'] != null) _metaRow(labels['soldBy']!, seller),
          if (labels['orderedThrough'] != null)
            _metaRow(
              labels['orderedThrough']!,
              CompanyDetails.legalDetailsComplete
                  ? '${CompanyDetails.legalEntityName}, ${CompanyDetails.registeredAddress}'
                  : 'TastyLife',
            ),
          pw.Text(
            '${CompanyDetails.supportPhone} · ${CompanyDetails.supportEmail}',
            style: const pw.TextStyle(fontSize: 9, color: muted),
          ),
        ],
      ),
    ),
  );

  await Printing.sharePdf(bytes: await doc.save(), filename: 'TastyLife-${order.reference}.pdf');
}

