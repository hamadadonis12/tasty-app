import 'dart:math' as math;

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/delivery_models.dart';
import '../../domain/models/driver_models.dart';
import '../../ui/driver_ui.dart';
import '../payout/payout_account_screen.dart';
import '../session/driver_session.dart';
import '../../l10n/app_localizations.dart';

/// Earnings and delivery history, laid out like the leading rider apps:
/// period tabs, the total with a small chart by day, what the total is made
/// of, the cash to hand in on a card of its own, how pay reaches the driver,
/// then every delivery with its time and amount.
///
/// Everything reads from the backend ledger. Nothing is totalled here except
/// the chart's bars, which add up the deliveries the server listed for each
/// day: the figure a driver is shown is the one recorded against their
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
      backgroundColor: DriverColors.page,
      appBar: AppBar(
        backgroundColor: DriverColors.page,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        title: Text(l.earnings, style: const TextStyle(fontWeight: FontWeight.w900)),
      ),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: _load,
          child: ListView(
            padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 4, DriverMetrics.pagePadding, 28),
            children: [
              _PeriodTabs(
                selected: session.earningsPeriod,
                onSelected: (period) => session.refreshEarnings(period: period),
              ),
              const SizedBox(height: 16),

              if (session.earningsFailed)
                DriverCard(
                  child: DriverPlaceholder(
                    key: const Key('earnings-failed'),
                    icon: Icons.cloud_off_outlined,
                    title: l.earningsLoadFailed,
                    body: l.pullToRetry,
                  ),
                )
              else if (earnings == null)
                const DriverCard(
                  key: Key('earnings-loading'),
                  child: Padding(
                    padding: EdgeInsets.symmetric(vertical: 48),
                    child: Center(child: CircularProgressIndicator(color: TastyColors.brandOrange)),
                  ),
                )
              else ...[
                _TotalCard(key: const Key('earnings-total'), earnings: earnings),
                if (!earnings.isEmpty) ...[
                  const SizedBox(height: 12),
                  _Breakdown(earnings: earnings),
                ],
                if (earnings.cashHeld.isNotEmpty) ...[
                  const SizedBox(height: 12),
                  _CashToHandIn(cashHeld: earnings.cashHeld),
                ],
                const SizedBox(height: 12),
                const _HowYouArePaid(),
                const SizedBox(height: 24),
                DriverSectionTitle(l.earningsInPeriod),
                if (earnings.isEmpty)
                  DriverCard(
                    child: DriverPlaceholder(
                      key: const Key('earnings-empty'),
                      icon: Icons.payments_outlined,
                      title: l.earningsNothingInPeriod,
                      body: l.earningsNothingInPeriodBody,
                    ),
                  )
                else ...[
                  for (final entry in earnings.entries) _EarningTile(entry: entry),
                  if (earnings.adjustments.isNotEmpty) ...[
                    const SizedBox(height: 8),
                    DriverSectionTitle(l.earningsAdjustmentsTitle),
                    for (final adjustment in earnings.adjustments) _AdjustmentTile(adjustment: adjustment),
                  ],
                ],
              ],

              const SizedBox(height: 24),
              DriverSectionTitle(l.recentDeliveries),

              if (!_loaded)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 32),
                  child: Center(child: CircularProgressIndicator(color: TastyColors.brandOrange)),
                )
              else if (session.historyFailed)
                DriverCard(
                  child: DriverPlaceholder(
                    key: const Key('history-failed'),
                    icon: Icons.cloud_off_outlined,
                    title: l.historyLoadFailed,
                    body: l.pullToRetry,
                  ),
                )
              else if (session.history.isEmpty)
                DriverCard(
                  child: DriverPlaceholder(
                    icon: Icons.inbox_outlined,
                    title: l.noDeliveriesYet,
                    body: l.completedDeliveriesAppear,
                  ),
                )
              else ...[
                for (final entry in session.history) _HistoryTile(entry: entry),
                if (session.historyHasMore)
                  Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: OutlinedButton(
                      key: const Key('history-load-more'),
                      onPressed: session.loadingMoreHistory ? null : session.loadMoreHistory,
                      style: OutlinedButton.styleFrom(
                        minimumSize: const Size.fromHeight(DriverMetrics.minTouchTarget),
                        foregroundColor: TastyColors.brandInk,
                        shape: const StadiumBorder(),
                      ),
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

/// Today, this week, this month: three tabs in one rounded bar.
class _PeriodTabs extends StatelessWidget {
  const _PeriodTabs({required this.selected, required this.onSelected});

  final String selected;
  final ValueChanged<String> onSelected;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final periods = [('today', l.today), ('week', l.thisWeek), ('month', l.thisMonth)];

    return Container(
      padding: const EdgeInsets.all(4),
      decoration: BoxDecoration(color: TastyColors.surfaceContainerHigh, borderRadius: TastyRadii.pillRadius),
      child: Row(
        children: [
          for (final (value, label) in periods)
            Expanded(
              child: Semantics(
                button: true,
                selected: value == selected,
                label: label,
                excludeSemantics: true,
                child: Material(
                  key: Key('period-$value'),
                  color: value == selected ? TastyColors.brandInk : Colors.transparent,
                  shape: const StadiumBorder(),
                  child: InkWell(
                    customBorder: const StadiumBorder(),
                    onTap: value == selected ? null : () => onSelected(value),
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(minHeight: 44),
                      child: Center(
                        child: Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 8),
                          child: Text(
                            label,
                            textAlign: TextAlign.center,
                            style: TextStyle(
                              fontWeight: FontWeight.w800,
                              color: value == selected ? Colors.white : TastyColors.brandInk,
                            ),
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}

/// The period's total, the number of deliveries, any other currency's total,
/// and the chart by day.
class _TotalCard extends StatelessWidget {
  const _TotalCard({super.key, required this.earnings});

  final EarningsSummary earnings;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final headline = earnings.headline;
    final days = _byDay(earnings);

    return DriverCard(
      padding: const EdgeInsets.fromLTRB(20, 18, 20, 18),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(l.totalEarned, style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant)),
          const SizedBox(height: 4),
          Text(
            formatMoney(headline.totalCentimes, headline.currency),
            key: const Key('earnings-total-amount'),
            style: const TextStyle(fontSize: 34, fontWeight: FontWeight.w900, color: TastyColors.brandInk, height: 1.1),
          ),
          const SizedBox(height: 6),
          Row(
            children: [
              const Icon(Icons.delivery_dining_outlined, size: 18, color: TastyColors.brandOrangeDeep),
              const SizedBox(width: 6),
              Flexible(
                child: Text(
                  // In the driver's language (audit NF-115).
                  earnings.deliveryCount == 1 ? l.oneDelivery : l.manyDeliveries(earnings.deliveryCount),
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
            ],
          ),
          for (final other in earnings.otherTotals) ...[
            const SizedBox(height: 6),
            Text(
              l.earningsAlsoEarned(formatMoney(other.totalCentimes, other.currency)),
              style: const TextStyle(fontWeight: FontWeight.w800),
            ),
          ],
          if (days.length > 1) ...[
            const SizedBox(height: 18),
            _DayChart(days: days, currency: headline.currency),
          ],
        ],
      ),
    );
  }
}

/// One day of the chart: its date and what the deliveries that day paid.
typedef _Day = ({DateTime date, int centimes});

/// The deliveries in the headline currency, added up per day from the start
/// of the period. Nothing for "today" (one bar says nothing), or when the
/// server did not say when the period began.
List<_Day> _byDay(EarningsSummary earnings) {
  final since = earnings.since?.toLocal();
  if (since == null || earnings.period == 'today') return const [];

  final start = DateTime(since.year, since.month, since.day);
  final count = earnings.period == 'week' ? 7 : DateTime(start.year, start.month + 1, 0).day;
  final totals = List<int>.filled(count, 0);
  final currency = earnings.headline.currency;

  for (final entry in earnings.entries) {
    final at = entry.earnedAt?.toLocal();
    if (at == null || entry.currency != currency) continue;
    final day = DateTime(at.year, at.month, at.day).difference(start).inDays;
    // A tip in the same currency belongs to the same trip, and to the total.
    final tip = (entry.tipCurrency ?? entry.currency) == currency ? entry.tipCentimes : 0;
    if (day >= 0 && day < count) totals[day] += entry.amountCentimes + tip;
  }

  return [for (var i = 0; i < count; i++) (date: DateTime(start.year, start.month, start.day + i), centimes: totals[i])];
}

/// A small bar per day. Today's bar is the brand orange, the others a
/// lighter orange; days with nothing still show a thin line, so the week
/// reads as a week.
class _DayChart extends StatelessWidget {
  const _DayChart({required this.days, required this.currency});

  final List<_Day> days;
  final String currency;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final highest = days.map((d) => d.centimes).fold<int>(0, math.max);
    final now = DateTime.now();
    final many = days.length > 10;
    final spoken = days
        .where((d) => d.centimes > 0)
        .map((d) => '${d.date.day}/${d.date.month}: ${formatMoney(d.centimes, currency)}')
        .join(', ');

    return Semantics(
      label: spoken.isEmpty ? l.earningsByDay : '${l.earningsByDay}. $spoken',
      excludeSemantics: true,
      child: SizedBox(
        key: const Key('earnings-chart'),
        height: 96,
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            for (final day in days)
              Expanded(
                child: Padding(
                  padding: EdgeInsets.symmetric(horizontal: many ? 1 : 4),
                  child: Column(
                    mainAxisAlignment: MainAxisAlignment.end,
                    children: [
                      Flexible(
                        child: FractionallySizedBox(
                          heightFactor: highest == 0 ? 0.04 : math.max(day.centimes / highest, 0.04),
                          child: Container(
                            decoration: BoxDecoration(
                              color: _sameDay(day.date, now) ? TastyColors.brandOrange : TastyColors.primaryFixedDim,
                              borderRadius: const BorderRadius.vertical(top: Radius.circular(4)),
                            ),
                          ),
                        ),
                      ),
                      const SizedBox(height: 4),
                      // Every day of a week; every fifth of a month.
                      SizedBox(
                        height: 14,
                        child: !many || day.date.day == 1 || day.date.day % 5 == 0
                            ? FittedBox(
                                child: Text(
                                  '${day.date.day}',
                                  style: TextStyle(
                                    fontSize: 11,
                                    fontWeight: _sameDay(day.date, now) ? FontWeight.w900 : FontWeight.w600,
                                    color: TastyColors.onSurfaceVariant,
                                  ),
                                ),
                              )
                            : null,
                      ),
                    ],
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }

  static bool _sameDay(DateTime a, DateTime b) => a.year == b.year && a.month == b.month && a.day == b.day;
}

/// What the total is made of: delivery fees, customers' tips, bonuses and
/// deductions, in the headline currency.
class _Breakdown extends StatelessWidget {
  const _Breakdown({required this.earnings});

  final EarningsSummary earnings;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final headline = earnings.headline;
    final currency = headline.currency;
    final mine = earnings.adjustments.where((a) => a.currency == currency).toList();

    // Bonuses add, penalties and equipment take away. An older server sent
    // only the net figure; its sign then says which line it belongs on.
    var bonuses = mine.where((a) => a.amountCentimes > 0).fold<int>(0, (sum, a) => sum + a.amountCentimes);
    var deductions = mine.where((a) => a.amountCentimes < 0).fold<int>(0, (sum, a) => sum + a.amountCentimes);
    if (mine.isEmpty && headline.adjustmentsCentimes != 0) {
      if (headline.adjustmentsCentimes > 0) {
        bonuses = headline.adjustmentsCentimes;
      } else {
        deductions = headline.adjustmentsCentimes;
      }
    }

    return DriverCard(
      key: const Key('earnings-breakdown'),
      padding: const EdgeInsets.fromLTRB(18, 8, 18, 8),
      child: Column(
        children: [
          _BreakdownRow(
            key: const Key('breakdown-fees'),
            icon: Icons.delivery_dining_outlined,
            label: l.breakdownDeliveryFees,
            amount: formatMoney(headline.fromDeliveries, currency),
          ),
          _BreakdownRow(
            key: const Key('breakdown-tips'),
            icon: Icons.volunteer_activism_outlined,
            label: l.earningsTips,
            amount: formatMoney(headline.tipsCentimes, currency),
          ),
          _BreakdownRow(
            key: const Key('breakdown-bonuses'),
            icon: Icons.star_outline,
            label: l.breakdownBonuses,
            amount: formatMoney(bonuses, currency, signed: true),
          ),
          _BreakdownRow(
            key: const Key('breakdown-deductions'),
            icon: Icons.remove_circle_outline,
            label: l.breakdownDeductions,
            amount: formatMoney(deductions, currency),
            negative: deductions < 0,
            last: true,
          ),
        ],
      ),
    );
  }
}

class _BreakdownRow extends StatelessWidget {
  const _BreakdownRow({
    super.key,
    required this.icon,
    required this.label,
    required this.amount,
    this.negative = false,
    this.last = false,
  });

  final IconData icon;
  final String label;
  final String amount;
  final bool negative;
  final bool last;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: '$label: $amount',
      excludeSemantics: true,
      child: Container(
        padding: const EdgeInsets.symmetric(vertical: 12),
        decoration: BoxDecoration(
          border: last ? null : const Border(bottom: BorderSide(color: TastyColors.brandLineSoft)),
        ),
        child: Row(
          children: [
            Icon(icon, size: 20, color: TastyColors.brandMute),
            const SizedBox(width: 12),
            Expanded(child: Text(label, style: const TextStyle(fontSize: 15))),
            const SizedBox(width: 8),
            Text(
              amount,
              style: TextStyle(
                fontWeight: FontWeight.w800,
                fontSize: 15,
                color: negative ? TastyColors.error : TastyColors.brandInk,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Cash from customers the driver still holds for TastyLife (review F4), on
/// its own card so it is never read as part of what was earned, with what
/// to do about it.
class _CashToHandIn extends StatelessWidget {
  const _CashToHandIn({required this.cashHeld});

  final Map<String, int> cashHeld;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final amounts = cashHeld.entries.map((e) => formatMoney(e.value, e.key)).join(' · ');

    return Semantics(
      container: true,
      child: Container(
        key: const Key('earnings-cash-held'),
        width: double.infinity,
        padding: const EdgeInsets.all(18),
        decoration: BoxDecoration(
          color: TastyColors.warningContainer,
          borderRadius: TastyRadii.cardRadius,
          border: Border.all(color: TastyColors.warning.withValues(alpha: 0.35)),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                const Icon(Icons.account_balance_wallet, color: TastyColors.onWarningContainer),
                const SizedBox(width: 10),
                Expanded(
                  child: Text(
                    l.cashToHandIn,
                    style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 16, color: TastyColors.onWarningContainer),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Text(
              amounts,
              key: const Key('earnings-cash-amount'),
              style: const TextStyle(fontSize: 26, fontWeight: FontWeight.w900, color: TastyColors.onWarningContainer),
            ),
            const SizedBox(height: 4),
            Text(l.cashToHandInNotEarnings, style: const TextStyle(fontSize: 13, color: TastyColors.onWarningContainer)),
            const SizedBox(height: 10),
            Text(
              l.earningsCashYouHoldBody,
              style: const TextStyle(color: TastyColors.onWarningContainer, height: 1.4, fontWeight: FontWeight.w600),
            ),
          ],
        ),
      ),
    );
  }
}

/// Where pay goes and when. With `next_payout` from the server (enterprise
/// gaps B2): the date of the next weekly statement and the week it covers,
/// when the money usually follows, and a statement still waiting to be paid.
/// Without it (an older server), only what is always true: pay goes with
/// each statement, to the account shown. The row opens the account screen.
class _HowYouArePaid extends StatelessWidget {
  const _HowYouArePaid();

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final account = session.profile?.payoutAccount;
    final next = session.earnings?.nextPayout;
    final waiting = next?.waiting;

    return DriverCard(
      key: const Key('earnings-payout'),
      padding: const EdgeInsets.fromLTRB(18, 16, 12, 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(l.howYouArePaid, style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 16)),
          const SizedBox(height: 4),
          Padding(
            padding: const EdgeInsets.only(right: 6),
            child: Text(l.payoutScheduleNote, style: const TextStyle(color: TastyColors.onSurfaceVariant, height: 1.4)),
          ),
          if (next != null) ...[
            const SizedBox(height: 10),
            Row(
              key: const Key('earnings-next-payout'),
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Icon(Icons.event_outlined, color: TastyColors.brandInk),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(l.payoutNextStatement(_day(next.nextStatementAt)), style: const TextStyle(fontWeight: FontWeight.w800)),
                      if (next.coversFrom != null && next.coversTo != null)
                        Text(
                          // The week ends the day before the statement's Monday.
                          l.payoutCoversWeek(_day(next.coversFrom!), _day(next.coversTo!.subtract(const Duration(days: 1)))),
                          style: const TextStyle(color: TastyColors.onSurfaceVariant),
                        ),
                      const SizedBox(height: 2),
                      Text(
                        next.paidWithinDays == null ? l.payoutFollowsStatement : l.payoutWithinDays(next.paidWithinDays!),
                        style: const TextStyle(color: TastyColors.onSurfaceVariant, height: 1.35),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ],
          if (waiting != null) ...[
            const SizedBox(height: 8),
            Text(
              l.payoutWaiting(formatMoney(waiting.netCentimes, waiting.currency), waiting.number),
              key: const Key('earnings-payout-waiting'),
              style: const TextStyle(fontWeight: FontWeight.w700, color: TastyColors.brandOrangeDeep),
            ),
          ],
          const SizedBox(height: 6),
          // Its own surface: the card's colour would hide the tap ripple.
          Material(
            type: MaterialType.transparency,
            child: ListTile(
              key: const Key('earnings-payout-account'),
              contentPadding: EdgeInsets.zero,
              minTileHeight: DriverMetrics.minTouchTarget,
              leading: const Icon(Icons.account_balance_outlined, color: TastyColors.brandInk),
              title: Text(
                account == null ? l.payoutNone : '${l.payoutInUse} $account',
                style: const TextStyle(fontWeight: FontWeight.w700),
              ),
              trailing: const Icon(Icons.chevron_right, color: TastyColors.brandMute),
              onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const PayoutAccountScreen())),
            ),
          ),
        ],
      ),
    );
  }
}

/// "14/12", in the phone's time.
String _day(DateTime at) {
  final local = at.toLocal();
  String two(int n) => n.toString().padLeft(2, '0');
  return '${two(local.day)}/${two(local.month)}';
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
    final details = [_time(entry.earnedAt), entry.reference].whereType<String>().where((s) => s.isNotEmpty).join(' · ');

    return Semantics(
      label: [title, details, amount, breakdown].where((s) => s.isNotEmpty).join(', '),
      excludeSemantics: true,
      child: _Tile(
        key: Key('earning-${entry.id}'),
        icon: Icons.delivery_dining_outlined,
        title: title,
        lines: [details, breakdown],
        amount: amount,
      ),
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
    final negative = adjustment.amountCentimes < 0;

    return Semantics(
      label: [title, when, amount].where((s) => s.isNotEmpty).join(', '),
      excludeSemantics: true,
      child: _Tile(
        key: Key('adjustment-${adjustment.id}'),
        icon: negative ? Icons.remove_circle_outline : Icons.star_outline,
        title: title,
        lines: [when],
        amount: amount,
        amountColor: negative ? TastyColors.error : null,
      ),
    );
  }
}

class _Tile extends StatelessWidget {
  const _Tile({
    super.key,
    required this.icon,
    required this.title,
    required this.lines,
    required this.amount,
    this.amountColor,
  });

  final IconData icon;
  final String title;
  final List<String> lines;
  final String amount;
  final Color? amountColor;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.only(bottom: 10),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.lgRadius,
        border: Border.all(color: TastyColors.brandLine),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Container(
            width: 40,
            height: 40,
            decoration: const BoxDecoration(color: TastyColors.brandOrangeTint, shape: BoxShape.circle),
            child: Icon(icon, size: 21, color: TastyColors.brandOrangeDeep),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: const TextStyle(fontWeight: FontWeight.w800, height: 1.3)),
                for (final line in lines.where((s) => s.isNotEmpty)) ...[
                  const SizedBox(height: 2),
                  Text(line, style: const TextStyle(fontSize: 12, color: TastyColors.onSurfaceVariant)),
                ],
              ],
            ),
          ),
          const SizedBox(width: 12),
          Text(amount, style: TextStyle(fontWeight: FontWeight.w900, fontSize: 15, color: amountColor)),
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
    final when = _time(entry.deliveredAt);

    return Semantics(
      label: [entry.restaurant, entry.stageLabel, when, ?payout].where((s) => s.isNotEmpty).join(', '),
      excludeSemantics: true,
      child: _Tile(
        icon: entry.stage == DeliveryStage.delivered ? Icons.check_circle_outline : Icons.cancel_outlined,
        title: entry.restaurant,
        lines: [
          [entry.branch, entry.reference].whereType<String>().join(' · '),
          [entry.stageLabel, when].where((s) => s.isNotEmpty).join(' · '),
        ],
        amount: payout ?? '',
      ),
    );
  }
}
