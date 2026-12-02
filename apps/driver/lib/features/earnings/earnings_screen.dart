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
/// deliveries, so it cannot drift from what they are paid.
class EarningsScreen extends StatefulWidget {
  const EarningsScreen({super.key});

  @override
  State<EarningsScreen> createState() => _EarningsScreenState();
}

class _EarningsScreenState extends State<EarningsScreen> {
  String _period = 'today';
  bool _loaded = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final session = context.read<DriverSession>();
    await session.refreshEarnings(period: _period);
    await session.refreshHistory();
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
                selected: {_period},
                onSelectionChanged: (selection) {
                  setState(() => _period = selection.first);
                  _load();
                },
              ),
              const SizedBox(height: 20),

              if (session.earningsFailed)
                DriverPlaceholder(
                  key: const Key('earnings-failed'),
                  icon: Icons.cloud_off_outlined,
                  title: l.earningsLoadFailed,
                  body: l.pullToRetry,
                )
              else
              Container(
                width: double.infinity,
                padding: const EdgeInsets.all(20),
                decoration: BoxDecoration(
                  color: TastyColors.brandInk,
                  borderRadius: TastyRadii.cardRadius,
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      l.totalEarned,
                      style: TextStyle(fontSize: 12, color: TastyColors.brandMuteSoft),
                    ),
                    const SizedBox(height: 6),
                    Text(
                      formatCdf(earnings?.totalCentimes ?? 0),
                      style: const TextStyle(
                        fontSize: 32,
                        fontWeight: FontWeight.w800,
                        color: Colors.white,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      // In the driver's language (audit NF-115).
                      (earnings?.deliveryCount ?? 0) == 1
                          ? l.oneDelivery
                          : l.manyDeliveries(earnings?.deliveryCount ?? 0),
                      style: const TextStyle(color: TastyColors.brandMuteSoft),
                    ),
                  ],
                ),
              ),

              const SizedBox(height: 24),
              Semantics(
                header: true,
                child: Text(
                  l.recentDeliveries,
                  style: TextStyle(fontSize: 17, fontWeight: FontWeight.w700),
                ),
              ),
              const SizedBox(height: 12),

              if (!_loaded)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 40),
                  child: Center(child: CircularProgressIndicator()),
                )
              else if (session.history.isEmpty)
                DriverPlaceholder(
                  icon: Icons.inbox_outlined,
                  title: l.noDeliveriesYet,
                  body: l.completedDeliveriesAppear,
                )
              else
              ...[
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

class _HistoryTile extends StatelessWidget {
  const _HistoryTile({required this.entry});

  final DeliveryHistoryEntry entry;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label:
          '${entry.restaurant}, ${entry.stageLabel}${entry.payoutCentimes != null ? ', ${formatCdf(entry.payoutCentimes!)}' : ''}',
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
                  Text(
                    entry.restaurant,
                    style: const TextStyle(fontWeight: FontWeight.w700, height: 1.3),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    [entry.branch, entry.reference].whereType<String>().join(' · '),
                    style: const TextStyle(fontSize: 12, color: TastyColors.brandMute),
                  ),
                  const SizedBox(height: 6),
                  Text(
                    entry.stageLabel,
                    style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600),
                  ),
                ],
              ),
            ),
            const SizedBox(width: 12),
            if (entry.payoutCentimes != null)
              Text(
                formatCdf(entry.payoutCentimes!),
                style: const TextStyle(fontWeight: FontWeight.w800),
              ),
          ],
        ),
      ),
    );
  }
}
