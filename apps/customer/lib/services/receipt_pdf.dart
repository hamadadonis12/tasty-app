import 'package:pdf/pdf.dart';
import 'package:pdf/widgets.dart' as pw;
import 'package:printing/printing.dart';

import '../domain/models/order_models.dart';
import '../state/cart_controller.dart';

/// Builds a real, branded PDF receipt for a past order and opens the system
/// share / save / print sheet via the `printing` plugin. This is what powers
/// the "Download Receipt" action on the order-history screen.
Future<void> shareReceiptPdf(OrderHistoryItem order) async {
  const orange = PdfColor.fromInt(0xFF895100);
  const ink = PdfColor.fromInt(0xFF1C1B1A);
  const muted = PdfColor.fromInt(0xFF6B6B6B);

  // Parse "2× Poulet Mayo, 1× Frites" into individual lines for the table.
  final lines = order.itemsDescription
      .split(',')
      .map((s) => s.trim())
      .where((s) => s.isNotEmpty)
      .toList();

  final totalFc = (order.total * kUsdToCdf).round();

  final doc = pw.Document();
  doc.addPage(
    pw.Page(
      pageFormat: PdfPageFormat.a5,
      margin: const pw.EdgeInsets.all(28),
      build: (context) => pw.Column(
        crossAxisAlignment: pw.CrossAxisAlignment.start,
        children: [
          // Header
          pw.Row(
            mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
            crossAxisAlignment: pw.CrossAxisAlignment.start,
            children: [
              pw.Column(
                crossAxisAlignment: pw.CrossAxisAlignment.start,
                children: [
                  pw.Text('TastyLife',
                      style: pw.TextStyle(
                          fontSize: 24, fontWeight: pw.FontWeight.bold, color: orange)),
                  pw.Text('Kinshasa · Brazzaville',
                      style: const pw.TextStyle(fontSize: 9, color: muted)),
                ],
              ),
              pw.Column(
                crossAxisAlignment: pw.CrossAxisAlignment.end,
                children: [
                  pw.Text('RECEIPT',
                      style: pw.TextStyle(
                          fontSize: 12, fontWeight: pw.FontWeight.bold, color: ink)),
                  pw.Text(order.orderId, style: const pw.TextStyle(fontSize: 10, color: muted)),
                ],
              ),
            ],
          ),
          pw.SizedBox(height: 6),
          pw.Divider(color: PdfColors.grey300),
          pw.SizedBox(height: 6),

          // Meta
          _metaRow('Restaurant', order.restaurantName),
          _metaRow('Date', order.date),
          // The handover code is deliberately absent: it is a credential, it
          // rotates, and a PDF is exactly the wrong place to keep one.
          pw.SizedBox(height: 14),

          pw.Text('Items',
              style: pw.TextStyle(fontSize: 11, fontWeight: pw.FontWeight.bold, color: ink)),
          pw.SizedBox(height: 6),
          ...lines.map((l) => pw.Padding(
                padding: const pw.EdgeInsets.symmetric(vertical: 3),
                child: pw.Row(
                  children: [
                    pw.Text('•  ', style: const pw.TextStyle(color: orange)),
                    pw.Expanded(child: pw.Text(l, style: const pw.TextStyle(fontSize: 11))),
                  ],
                ),
              )),

          pw.SizedBox(height: 14),
          pw.Container(
            padding: const pw.EdgeInsets.all(12),
            decoration: pw.BoxDecoration(
              color: const PdfColor.fromInt(0xFFF6EFE6),
              borderRadius: pw.BorderRadius.circular(10),
            ),
            child: pw.Row(
              mainAxisAlignment: pw.MainAxisAlignment.spaceBetween,
              children: [
                pw.Text('Total paid',
                    style: pw.TextStyle(fontSize: 13, fontWeight: pw.FontWeight.bold)),
                pw.Column(
                  crossAxisAlignment: pw.CrossAxisAlignment.end,
                  children: [
                    pw.Text(_fmtFc(totalFc),
                        style: pw.TextStyle(
                            fontSize: 16, fontWeight: pw.FontWeight.bold, color: orange)),
                  ],
                ),
              ],
            ),
          ),

          pw.Spacer(),
          pw.Center(
            child: pw.Text('Thank you for ordering with TastyLife',
                style: const pw.TextStyle(fontSize: 9, color: muted)),
          ),
        ],
      ),
    ),
  );

  await Printing.sharePdf(
    bytes: await doc.save(),
    filename: 'TastyLife-${order.orderId}.pdf',
  );
}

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
          if (order.addressLine != null) _metaRow(labels['deliveredTo']!, order.addressLine!),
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
            _metaRow(labels['delivery']!, fc(totals.deliveryFeeCentimes)),
            if (totals.discountCentimes > 0) _metaRow(labels['discount']!, '-${fc(totals.discountCentimes)}'),
            _metaRow(labels['total']!, fc(totals.totalCentimes)),
          ],
        ],
      ),
    ),
  );

  await Printing.sharePdf(bytes: await doc.save(), filename: 'TastyLife-${order.reference}.pdf');
}

