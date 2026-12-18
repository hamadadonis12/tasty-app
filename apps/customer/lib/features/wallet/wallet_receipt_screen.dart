import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'package:design_tokens/design_tokens.dart';

import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import 'wallet_models.dart';
import 'wallet_ui.dart';

/// One line of the wallet's activity, opened from the list (design board
/// Receipt): who or what, the amount, and the details a customer may need
/// to quote to support - the order, the time, the balance after and the
/// reference.
class WalletReceiptScreen extends StatelessWidget {
  const WalletReceiptScreen({super.key, required this.line, required this.title, required this.mark, required this.markColors});

  final WalletLine line;

  /// The line's title as the list shows it ("Order at Burger Lab").
  final String title;
  final String mark;
  final (Color, Color) markColors;

  String _when(DateTime at) {
    final now = DateTime.now();
    final time = '${at.hour.toString().padLeft(2, '0')}:${at.minute.toString().padLeft(2, '0')}';
    if (at.year == now.year && at.month == now.month && at.day == now.day) return tr('Today, {time}', {'time': time});
    return '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')}/${at.year}, $time';
  }

  String get _badge => switch (line.kind) {
        'payment' => tr('Paid from your wallet'),
        'topup' => tr('Added to your wallet'),
        'refund' || 'reversal' => tr('Back in your wallet'),
        'sent' => tr('Sent from your wallet'),
        'received' => tr('Added to your wallet'),
        _ => tr('Corrected by TastyLife'),
      };

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final dark = Theme.of(context).brightness == Brightness.dark;
    final incoming = line.amountCentimes > 0;
    final at = line.createdAt?.toLocal();
    final green = dark ? const Color(0xFF7BD497) : const Color(0xFF1B6B34);

    final rows = <(String, String)>[
      if (line.orderReference != null) (tr('Order'), line.orderReference!),
      if (line.otherPerson != null) (line.kind == 'sent' ? tr('To') : tr('From'), line.otherPerson!),
      if (at != null) (tr('When'), _when(at)),
      if (line.note != null && line.note!.isNotEmpty) (tr('Note'), line.note!),
      if (line.reason != null && line.reason!.isNotEmpty) (tr('Reason'), line.reason!),
      (tr('Balance after'), formatMoney(line.balanceAfterCentimes, line.currency)),
      (tr('Reference'), line.id),
    ];

    return WalletPage(
      title: tr('Payment'),
      bottom: Row(
        children: [
          Expanded(
            child: SizedBox(
              height: 52,
              child: OutlinedButton(
                key: const Key('receipt-copy'),
                onPressed: () {
                  Clipboard.setData(ClipboardData(text: line.id));
                  ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(tr('Reference copied.'))));
                },
                style: OutlinedButton.styleFrom(
                  foregroundColor: scheme.onSurface,
                  side: BorderSide(color: scheme.surfaceContainerHighest),
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
                  textStyle: const TextStyle(fontSize: 15, fontWeight: FontWeight.w600),
                ),
                child: Text(tr('Copy reference')),
              ),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: SizedBox(
              height: 52,
              child: FilledButton(
                key: const Key('receipt-done'),
                onPressed: () => Navigator.of(context).pop(),
                style: FilledButton.styleFrom(
                  backgroundColor: scheme.onSurface,
                  foregroundColor: scheme.surface,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
                  textStyle: const TextStyle(fontSize: 15, fontWeight: FontWeight.w600),
                ),
                child: Text(tr('Done')),
              ),
            ),
          ),
        ],
      ),
      children: [
        const SizedBox(height: 16),
        Center(
          child: Container(
            width: 64,
            height: 64,
            alignment: Alignment.center,
            decoration: BoxDecoration(color: markColors.$1, shape: BoxShape.circle),
            child: Text(mark, style: TextStyle(fontSize: 20, fontWeight: FontWeight.w700, color: markColors.$2)),
          ),
        ),
        const SizedBox(height: 10),
        Text(title, key: const Key('receipt-title'), textAlign: TextAlign.center, style: TextStyle(fontSize: 15, fontWeight: FontWeight.w600, color: scheme.onSurface)),
        const SizedBox(height: 6),
        Text(
          (incoming ? '+' : '−') + formatMoney(line.amountCentimes.abs(), line.currency),
          key: const Key('receipt-amount'),
          textAlign: TextAlign.center,
          style: TextStyle(
            fontFamily: TastyTypography.displayFontFamily,
            fontSize: 40,
            fontWeight: FontWeight.w600,
            letterSpacing: -0.8,
            color: incoming ? green : scheme.onSurface,
            fontFeatures: const [FontFeature.tabularFigures()],
          ),
        ),
        const SizedBox(height: 10),
        Center(
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
            decoration: BoxDecoration(color: dark ? const Color(0xFF173222) : const Color(0xFFE3F4E8), borderRadius: BorderRadius.circular(8)),
            child: Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.check_rounded, size: 14, color: green),
                const SizedBox(width: 6),
                Text(_badge, style: TextStyle(fontSize: 12.5, fontWeight: FontWeight.w600, color: green)),
              ],
            ),
          ),
        ),
        const SizedBox(height: 24),
        Container(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
          decoration: BoxDecoration(
            color: scheme.surfaceContainerLowest,
            borderRadius: BorderRadius.circular(20),
            border: Border.all(color: scheme.surfaceContainerHigh),
          ),
          child: Column(
            children: [
              for (final (i, row) in rows.indexed)
                Container(
                  padding: const EdgeInsets.symmetric(vertical: 14),
                  decoration: BoxDecoration(
                    border: i == rows.length - 1 ? null : Border(bottom: BorderSide(color: scheme.surfaceContainer)),
                  ),
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(row.$1, style: TextStyle(fontSize: 14, color: scheme.onSurfaceVariant)),
                      const SizedBox(width: 16),
                      Expanded(
                        child: Text(
                          row.$2,
                          textAlign: TextAlign.right,
                          style: TextStyle(fontSize: 14, fontWeight: FontWeight.w600, color: scheme.onSurface, fontFeatures: const [FontFeature.tabularFigures()]),
                        ),
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
        const SizedBox(height: 18),
        if (line.kind == 'payment')
          Text(
            tr('If the order is cancelled or an item is missing, the refund comes back to your wallet straight away.'),
            style: TextStyle(fontSize: 13, height: 1.55, color: scheme.onSurfaceVariant),
          ),
      ],
    );
  }
}
