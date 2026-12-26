import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/driver_ops_models.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';

/// "Hand in cash" on the home sheet (enterprise gaps B2).
///
/// Shown when the driver holds more cash for TastyLife than the warning
/// amount of their city (`GET /driver/cash`). It says how much they hold
/// against the limit, with a bar; what to hand in to be back at the warning
/// amount; whether cash orders are paused (over the limit) - orders paid by
/// mobile money still come; and where and how to hand it in, as the city's
/// administrators wrote it. Nothing here is worked out on the phone: every
/// figure is the server's.
class HandInCashBanner extends StatelessWidget {
  const HandInCashBanner({super.key, required this.status});

  final CashStatus status;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final over = status.level == CashLevel.over;
    final (background, foreground, accent) = over
        ? (TastyColors.errorContainer, TastyColors.onErrorContainer, TastyColors.error)
        : (TastyColors.warningContainer, TastyColors.onWarningContainer, TastyColors.warning);
    final limit = status.limitCentimes;
    final used = (status.usedPercent ?? 0).clamp(0, 100).toInt();

    return Semantics(
      container: true,
      liveRegion: over,
      child: Container(
        key: const Key('hand-in-cash'),
        width: double.infinity,
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: background,
          borderRadius: TastyRadii.cardRadius,
          border: Border.all(color: accent.withValues(alpha: 0.4)),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(Icons.account_balance_wallet, color: foreground),
                const SizedBox(width: 10),
                Expanded(
                  child: Text(
                    l.cashHandInTitle,
                    style: TextStyle(fontWeight: FontWeight.w900, fontSize: 17, color: foreground),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              limit == null
                  ? formatMoney(status.heldCentimes, status.currency)
                  : l.cashHeldOfLimit(formatMoney(status.heldCentimes, status.currency), formatMoney(limit, status.currency)),
              key: const Key('hand-in-cash-held'),
              style: TextStyle(fontSize: 20, fontWeight: FontWeight.w900, color: foreground),
            ),
            if (limit != null) ...[
              const SizedBox(height: 8),
              Semantics(
                label: l.cashUsedPercent(used),
                excludeSemantics: true,
                child: ClipRRect(
                  borderRadius: TastyRadii.pillRadius,
                  child: LinearProgressIndicator(
                    key: const Key('hand-in-cash-progress'),
                    value: used / 100,
                    minHeight: 10,
                    backgroundColor: TastyColors.surfaceContainerLowest,
                    color: accent,
                  ),
                ),
              ),
            ],
            const SizedBox(height: 10),
            Text(
              over ? l.cashOrdersPaused : l.cashCloseToLimit,
              key: const Key('hand-in-cash-state'),
              style: TextStyle(color: foreground, fontWeight: FontWeight.w700, height: 1.35),
            ),
            if (status.toHandInCentimes > 0) ...[
              const SizedBox(height: 6),
              Text(
                l.cashToHandInAmount(formatMoney(status.toHandInCentimes, status.currency)),
                key: const Key('hand-in-cash-amount'),
                style: TextStyle(color: foreground, height: 1.35),
              ),
            ],
            if (status.handInNote != null) ...[
              const SizedBox(height: 10),
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(Icons.place_outlined, color: foreground, size: 20),
                  const SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      status.handInNote!,
                      key: const Key('hand-in-cash-where'),
                      style: TextStyle(color: foreground, fontWeight: FontWeight.w700, height: 1.35),
                    ),
                  ),
                ],
              ),
            ],
            if (status.handInHow != null) ...[
              const SizedBox(height: 6),
              Text(status.handInHow!, style: TextStyle(color: foreground, fontSize: 13, height: 1.35)),
            ],
            if (status.recentHandIns.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(
                l.cashLastHandIn(formatMoney(status.recentHandIns.first.amountCentimes, status.recentHandIns.first.currency)),
                key: const Key('cash-last-hand-in'),
                style: TextStyle(color: foreground, fontSize: 13, fontWeight: FontWeight.w700),
              ),
            ],
            if (status.supportPhone != null) ...[
              const SizedBox(height: 6),
              Text(
                l.cashQuestions(status.supportPhone!),
                style: TextStyle(color: foreground, fontSize: 13),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
