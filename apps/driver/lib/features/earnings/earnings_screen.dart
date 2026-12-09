import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/delivery_models.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';
import '../../l10n/app_localizations.dart';

/// Earnings and delivery history.
///
/// Both read from the backend ledger. Nothing is totalled locally: the figure
/// a driver is shown is the one that was actually recorded against their
/// deliveries, so it cannot drift from what they are paid. Every amount is
/// shown in the currency the API gives it in (RM-49).
class EarningsScreen extends StatefulWidget {
  const EarningsScreen({super.key});

  @override
  State<EarningsScreen> createState() => _EarningsScreenState();
}

class _EarningsScreenState extends State<EarningsScreen> {
  bool _loaded = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final session = context.read<DriverSession>();
    await Future.wait([session.refreshEarnings(), session.refreshHistory()]);
    if (mounted) setState(() => _loaded = true);
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final earnings = session.earnings;

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(
        backgroundColor: TastyColors.paper,
        elevation: 0,
        title: Text(l.earnings, style: TextStyle(fontWeight: FontWeight.w700)),
      ),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: _load,
          child: ListView(
            padding: const EdgeInsets.all(DriverMetrics.pagePadding),
            children: [
              SegmentedButton<String>(
                segments: [
                  ButtonSegment(value: 'today', label: Text(l.today)),
                  ButtonSegment(value: 'week', label: Text(l.thisWeek)),
                  ButtonSegment(value: 'month', label: Text(l.thisMonth)),
                ],
                selected: {session.earningsPeriod},
                onSelectionChanged: (selection) => session.refreshEarnings(period: selection.first),
              ),
              const SizedBox(height: 20),

              if (session.earningsFailed)
                DriverPlaceholder(
                  key: const Key('earnings-failed'),
                  icon: Icons.cloud_off_outlined,
                  title: l.earningsLoadFailed,
                  body: l.pullToRetry,
                )
              else if (earnings == null)
                const _TotalCard(key: Key('earnings-loading'), child: _Loading(onDark: true))
              else ...[
                _TotalCard(
                  key: const Key('earnings-total'),
                  child: _Totals(earnings: earnings),
                ),
                if (earnings.cashHeld.isNotEmpty) ...[
                  const SizedBox(height: 12),
                  _CashHeld(cashHeld: earnings.cashHeld),
                ],
                const SizedBox(height: 24),
                _SectionTitle(l.earningsInPeriod),
                const SizedBox(height: 12),
                if (earnings.isEmpty)
                  DriverPlaceholder(
                    key: const Key('earnings-empty'),
                    icon: Icons.payments_outlined,
                    title: l.earningsNothingInPeriod,
                    body: l.earningsNothingInPeriodBody,
                  )
                else ...[
                  for (final entry in earnings.entries) _EarningTile(entry: entry),
                  if (earnings.adjustments.isNotEmpty) ...[
                    const SizedBox(height: 8),
                    Text(l.earningsAdjustmentsTitle, style: const TextStyle(fontWeight: FontWeight.w700)),
                    const SizedBox(height: 8),
                    for (final adjustment in earnings.adjustments) _AdjustmentTile(adjustment: adjustment),
                  ],
                ],
              ],

              const SizedBox(height: 24),
              _SectionTitle(l.recentDeliveries),
              const SizedBox(height: 12),

              if (!_loaded)
                const _Loading()
              else if (session.historyFailed)
                DriverPlaceholder(
                  key: const Key('history-failed'),
                  icon: Icons.cloud_off_outlined,
                  title: l.historyLoadFailed,
                  body: l.pullToRetry,
                )
              else if (session.history.isEmpty)
                DriverPlaceholder(
                  icon: Icons.inbox_outlined,
                  title: l.noDeliveriesYet,
                  body: l.completedDeliveriesAppear,
                )
              else ...[
                for (final entry in session.history) _HistoryTile(entry: entry),
                if (session.historyHasMore)
                  Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: OutlinedButton(
                      key: const Key('history-load-more'),
                      onPressed: session.loadingMoreHistory ? null : session.loadMoreHistory,
                      child: Text(l.loadMore),
                    ),
                  ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

class _SectionTitle extends StatelessWidget {
  const _SectionTitle(this.text);

  final String text;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      header: true,
      child: Text(text, style: TextStyle(fontSize: 17, fontWeight: FontWeight.w700)),
    );
  }
}

class _Loading extends StatelessWidget {
  const _Loading({this.onDark = false});

  final bool onDark;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 40),
      child: Center(child: CircularProgressIndicator(color: onDark ? Colors.white : null)),
    );
  }
}

class _TotalCard extends StatelessWidget {
  const _TotalCard({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(color: TastyColors.brandInk, borderRadius: TastyRadii.cardRadius),
      child: child,
    );
  }
}

/// The period's total, what it is made of, and any other currency's total.
class _Totals extends StatelessWidget {
  const _Totals({required this.earnings});

  final EarningsSummary earnings;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final headline = earnings.headline;
    const muted = TextStyle(color: TastyColors.brandMuteSoft);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(l.totalEarned, style: TextStyle(fontSize: 12, color: TastyColors.brandMuteSoft)),
        const SizedBox(height: 6),
        Text(
          formatMoney(headline.totalCentimes, headline.currency),
          key: const Key('earnings-total-amount'),
          style: const TextStyle(fontSize: 32, fontWeight: FontWeight.w800, color: Colors.white),
        ),
        const SizedBox(height: 4),
        Text(
          // In the driver's language (audit NF-115).
          earnings.deliveryCount == 1 ? l.oneDelivery : l.manyDeliveries(earnings.deliveryCount),
          style: muted,
        ),
        // Customers' tips (tracker #54), all the driver's, in the total.
        if (headline.tipsCentimes > 0) ...[
          const SizedBox(height: 8),
          Text(
            '${l.earningsTips}: ${formatMoney(headline.tipsCentimes, headline.currency)}',
            key: const Key('earnings-tips'),
            style: muted,
          ),
        ],
        if (headline.adjustmentsCentimes != 0) ...[
          const SizedBox(height: 8),
          Text(l.earningsFromDeliveries(formatMoney(headline.fromDeliveries, headline.currency)), style: muted),
          Text(
            l.earningsFromAdjustments(formatMoney(headline.adjustmentsCentimes, headline.currency, signed: true)),
            style: muted,
          ),
        ],
        for (final other in earnings.otherTotals) ...[
          const SizedBox(height: 8),
          Text(
            l.earningsAlsoEarned(formatMoney(other.totalCentimes, other.currency)),
            style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w700),
          ),
        ],
      ],
    );
  }
}

/// Cash from customers the driver still holds for TastyLife (review F4).
class _CashHeld extends StatelessWidget {
  const _CashHeld({required this.cashHeld});

  final Map<String, int> cashHeld;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final amounts = cashHeld.entries.map((e) => formatMoney(e.value, e.key)).join(' · ');

    return Container(
      key: const Key('earnings-cash-held'),
      width: double.infinity,
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.brandLine),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(l.earningsCashYouHold(amounts), style: const TextStyle(fontWeight: FontWeight.w700)),
          const SizedBox(height: 4),
          Text(l.earningsCashYouHoldBody, style: const TextStyle(fontSize: 12, color: TastyColors.brandMute)),
        ],
      ),
    );
  }
}

String _time(DateTime? at) {
  if (at == null) return '';
  final local = at.toLocal();
  String two(int n) => n.toString().padLeft(2, '0');
  return '${two(local.day)}/${two(local.month)} ${two(local.hour)}:${two(local.minute)}';
}

/// One delivery in the period, with its fee split as dispatch priced it.
class _EarningTile extends StatelessWidget {
  const _EarningTile({required this.entry});

  final EarningEntry entry;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final amount = formatMoney(entry.amountCentimes, entry.currency);
    final breakdown = [
      if (entry.baseCentimes != null) l.earningsBaseFee(formatMoney(entry.baseCentimes!, entry.currency)),
      if (entry.distanceCentimes != null && entry.distanceCentimes! > 0)
        l.earningsDistanceFee(formatMoney(entry.distanceCentimes!, entry.currency)),
      // The customer's tip for this trip (tracker #54), in its own currency.
      if (entry.tipCentimes > 0)
        l.earningsTipEntry(formatMoney(entry.tipCentimes, entry.tipCurrency ?? entry.currency)),
    ].join(' · ');
    final title = entry.restaurant ?? l.delivery;
    final details = [entry.reference, _time(entry.earnedAt)].whereType<String>().where((s) => s.isNotEmpty).join(' · ');

    return Semantics(
      label: [title, details, amount, breakdown].where((s) => s.isNotEmpty).join(', '),
      excludeSemantics: true,
      child: _Tile(key: Key('earning-${entry.id}'), title: title, lines: [details, breakdown], amount: amount),
    );
  }
}

class _AdjustmentTile extends StatelessWidget {
  const _AdjustmentTile({required this.adjustment});

  final EarningAdjustment adjustment;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final amount = formatMoney(adjustment.amountCentimes, adjustment.currency, signed: true);
    final title = adjustment.label.isEmpty ? l.earningsAdjustmentsTitle : adjustment.label;
    final when = _time(adjustment.createdAt);

    return Semantics(
      label: [title, when, amount].where((s) => s.isNotEmpty).join(', '),
      excludeSemantics: true,
      child: _Tile(
        key: Key('adjustment-${adjustment.id}'),
        title: title,
        lines: [when],
        amount: amount,
        amountColor: adjustment.amountCentimes < 0 ? TastyColors.error : null,
      ),
    );
  }
}

class _Tile extends StatelessWidget {
  const _Tile({super.key, required this.title, required this.lines, required this.amount, this.amountColor});

  final String title;
  final List<String> lines;
  final String amount;
  final Color? amountColor;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.only(bottom: 10),
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.brandLine),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: const TextStyle(fontWeight: FontWeight.w700, height: 1.3)),
                for (final line in lines.where((s) => s.isNotEmpty)) ...[
                  const SizedBox(height: 2),
                  Text(line, style: const TextStyle(fontSize: 12, color: TastyColors.brandMute)),
                ],
              ],
            ),
          ),
          const SizedBox(width: 12),
          Text(
            amount,
            style: TextStyle(fontWeight: FontWeight.w800, color: amountColor),
          ),
        ],
      ),
    );
  }
}

class _HistoryTile extends StatelessWidget {
  const _HistoryTile({required this.entry});

  final DeliveryHistoryEntry entry;

  @override
  Widget build(BuildContext context) {
    final payout = entry.payoutCentimes == null ? null : formatMoney(entry.payoutCentimes!, entry.payoutCurrency);

    return Semantics(
      label: '${entry.restaurant}, ${entry.stageLabel}${payout != null ? ', $payout' : ''}',
      excludeSemantics: true,
      child: Container(
        margin: const EdgeInsets.only(bottom: 10),
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: TastyColors.surfaceContainerLowest,
          borderRadius: TastyRadii.cardRadius,
          border: Border.all(color: TastyColors.brandLine),
        ),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(entry.restaurant, style: const TextStyle(fontWeight: FontWeight.w700, height: 1.3)),
                  const SizedBox(height: 2),
                  Text(
                    [entry.branch, entry.reference].whereType<String>().join(' · '),
                    style: const TextStyle(fontSize: 12, color: TastyColors.brandMute),
                  ),
                  const SizedBox(height: 6),
                  Text(entry.stageLabel, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
                ],
              ),
            ),
            const SizedBox(width: 12),
            if (payout != null) Text(payout, style: const TextStyle(fontWeight: FontWeight.w800)),
          ],
        ),
      ),
    );
  }
}
