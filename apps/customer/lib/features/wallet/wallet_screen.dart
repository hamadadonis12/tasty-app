import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../session/customer_services.dart';
import 'send_money_screen.dart';
import 'top_up_screen.dart';
import 'wallet_controller.dart';
import 'wallet_models.dart';

/// The customer's wallet (docs/ops/wallet.md): the balance, Top up and Send,
/// the history with filters, and saved cards.
///
/// Opened from the Wallet row on Profile, which is shown only to a
/// signed-in customer while the wallet is switched on.
class WalletScreen extends StatefulWidget {
  const WalletScreen({super.key, this.controller});

  /// For tests; the app uses CustomerServices.instance.wallet.
  final WalletController? controller;

  @override
  State<WalletScreen> createState() => _WalletScreenState();
}

class _WalletScreenState extends State<WalletScreen> {
  WalletController? get _wallet => widget.controller ?? CustomerServices.instance.wallet;

  static const _filters = <String?>[null, 'topup', 'payment', 'refund', 'sent', 'received'];

  @override
  void initState() {
    super.initState();
    _wallet?.load();
  }

  String _filterLabel(String? filter) => switch (filter) {
        'topup' => tr('Top-ups'),
        'payment' => tr('Orders'),
        'refund' => tr('Refunds'),
        'sent' => tr('Sent @wallet'),
        'received' => tr('Received'),
        _ => tr('All'),
      };

  Future<void> _open(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));
    if (mounted) await _wallet?.load(filter: _wallet?.filter);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final wallet = _wallet;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(title: Text(tr('Wallet'))),
      body: wallet == null
          ? Center(child: Text(tr('The wallet is not available right now.')))
          : ListenableBuilder(
              listenable: wallet,
              builder: (context, _) {
                final summary = wallet.summary;

                if (summary == null && wallet.isLoading) {
                  return const Center(child: CircularProgressIndicator());
                }

                if (summary == null || !summary.enabled) {
                  return Center(
                    child: Padding(
                      padding: const EdgeInsets.all(TastySpacing.marginPage),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(
                            summary == null ? tr('We could not load your wallet') : tr('The wallet is not available right now.'),
                            key: const Key('wallet-unavailable'),
                            style: text.titleMedium,
                            textAlign: TextAlign.center,
                          ),
                          if (summary == null) ...[
                            const SizedBox(height: TastySpacing.stackMd),
                            FilledButton(onPressed: () => wallet.load(), child: Text(tr('Try again'))),
                          ],
                        ],
                      ),
                    ),
                  );
                }

                return RefreshIndicator(
                  onRefresh: () => wallet.load(filter: wallet.filter),
                  child: ListView(
                    key: const Key('wallet-list'),
                    padding: const EdgeInsets.all(TastySpacing.marginPage),
                    children: [
                      _BalanceCard(
                        summary: summary,
                        onTopUp: summary.canTopUp ? () => _open(TopUpScreen(controller: wallet)) : null,
                        onSend: summary.canSend ? () => _open(SendMoneyScreen(controller: wallet)) : null,
                      ),
                      if (summary.simulated) ...[
                        const SizedBox(height: TastySpacing.stackSm),
                        Text(
                          tr('Test build: no real money moves.'),
                          key: const Key('wallet-simulated'),
                          style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      ],
                      if (summary.cards.isNotEmpty) ...[
                        const SizedBox(height: TastySpacing.sectionGap),
                        Text(tr('Saved cards'), style: text.titleMedium),
                        const SizedBox(height: TastySpacing.stackSm),
                        for (final card in summary.cards) _CardRow(card: card, onRemove: () => _removeCard(wallet, card)),
                      ],
                      const SizedBox(height: TastySpacing.sectionGap),
                      Text(tr('History'), style: text.titleMedium),
                      const SizedBox(height: TastySpacing.stackSm),
                      SingleChildScrollView(
                        scrollDirection: Axis.horizontal,
                        child: Row(
                          children: [
                            for (final filter in _filters)
                              Padding(
                                padding: const EdgeInsets.only(right: 8),
                                child: ChoiceChip(
                                  key: Key('wallet-filter-${filter ?? 'all'}'),
                                  label: Text(_filterLabel(filter)),
                                  selected: wallet.filter == filter,
                                  onSelected: (_) => wallet.choose(filter),
                                ),
                              ),
                          ],
                        ),
                      ),
                      const SizedBox(height: TastySpacing.stackSm),
                      if (wallet.lines.isEmpty && !wallet.isLoading)
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: TastySpacing.stackLg),
                          child: Text(
                            tr('Nothing here yet.'),
                            key: const Key('wallet-empty'),
                            textAlign: TextAlign.center,
                            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                          ),
                        ),
                      for (final line in wallet.lines) _LineRow(line: line),
                      if (wallet.hasMore)
                        TextButton(onPressed: wallet.loadMore, child: Text(tr('Show more'))),
                    ],
                  ),
                );
              },
            ),
    );
  }

  Future<void> _removeCard(WalletController wallet, WalletCard card) async {
    final sure = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(tr('Remove this card?')),
        content: Text(tr('{brand} ending in {last4}', {'brand': card.brand, 'last4': card.last4})),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Cancel'))),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: Text(tr('Remove'))),
        ],
      ),
    );
    if (sure != true) return;
    final result = await wallet.removeCard(card.id);
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(
      content: Text(result.isSuccess ? tr('Card removed.') : (result.failureOrNull?.message ?? tr('Something went wrong. Please try again.'))),
    ));
  }
}

class _BalanceCard extends StatelessWidget {
  const _BalanceCard({required this.summary, this.onTopUp, this.onSend});

  final WalletSummary summary;
  final VoidCallback? onTopUp;
  final VoidCallback? onSend;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(color: scheme.primaryContainer, borderRadius: TastyRadii.xxlRadius),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('Balance'), style: text.titleSmall?.copyWith(color: scheme.onPrimaryContainer)),
          const SizedBox(height: 4),
          Text(
            formatMoney(summary.balanceCentimes, summary.currency),
            key: const Key('wallet-balance'),
            style: text.displaySmall?.copyWith(color: scheme.onPrimaryContainer, fontWeight: FontWeight.w700),
          ),
          if (onTopUp != null || onSend != null) ...[
            const SizedBox(height: TastySpacing.stackMd),
            Row(
              children: [
                if (onTopUp != null)
                  Expanded(
                    child: FilledButton.icon(
                      key: const Key('wallet-top-up'),
                      onPressed: onTopUp,
                      icon: const Icon(Icons.add),
                      label: Text(tr('Top up')),
                    ),
                  ),
                if (onTopUp != null && onSend != null) const SizedBox(width: 12),
                if (onSend != null)
                  Expanded(
                    child: FilledButton.tonalIcon(
                      key: const Key('wallet-send'),
                      onPressed: onSend,
                      icon: const Icon(Icons.send_outlined),
                      label: Text(tr('Send')),
                    ),
                  ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}

class _CardRow extends StatelessWidget {
  const _CardRow({required this.card, required this.onRemove});

  final WalletCard card;
  final VoidCallback onRemove;

  @override
  Widget build(BuildContext context) {
    return ListTile(
      key: Key('wallet-card-${card.id}'),
      contentPadding: EdgeInsets.zero,
      leading: const Icon(Icons.credit_card),
      title: Text(tr('{brand} ending in {last4}', {'brand': card.brand, 'last4': card.last4})),
      subtitle: Text(card.expired ? tr('Expired') : tr('Expires {date}', {'date': card.expiry})),
      trailing: IconButton(tooltip: tr('Remove'), icon: const Icon(Icons.delete_outline), onPressed: onRemove),
    );
  }
}

class _LineRow extends StatelessWidget {
  const _LineRow({required this.line});

  final WalletLine line;

  String get _title => switch (line.kind) {
        'topup' => tr('Top-up'),
        'payment' => line.restaurantName == null ? tr('Order @wallet') : tr('Order at {restaurant}', {'restaurant': line.restaurantName}),
        'refund' => tr('Refund'),
        'sent' => line.otherPerson == null ? tr('Money sent') : tr('Sent to {name} @wallet', {'name': line.otherPerson}),
        'received' => line.otherPerson == null ? tr('Money received') : tr('Received from {name}', {'name': line.otherPerson}),
        'reversal' => tr('Transfer reversed by TastyLife'),
        _ => tr('Correction by TastyLife'),
      };

  String? get _detail => [
        if (line.orderReference != null) line.orderReference!,
        if (line.note != null && line.note!.isNotEmpty) line.note!,
        if (line.reason != null && line.reason!.isNotEmpty) line.reason!,
      ].join(' · ').ifEmptyNull;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final incoming = line.amountCentimes > 0;
    final at = line.createdAt;

    return ListTile(
      key: Key('wallet-line-${line.id}-${line.kind}'),
      contentPadding: EdgeInsets.zero,
      leading: CircleAvatar(
        backgroundColor: incoming ? scheme.secondaryContainer : scheme.surfaceContainerHighest,
        child: Icon(incoming ? Icons.south_west : Icons.north_east, color: incoming ? scheme.onSecondaryContainer : scheme.onSurfaceVariant),
      ),
      title: Text(_title),
      subtitle: Text(
        [
          if (at != null) '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')} ${at.hour.toString().padLeft(2, '0')}:${at.minute.toString().padLeft(2, '0')}',
          ?_detail,
        ].join(' · '),
        maxLines: 2,
        overflow: TextOverflow.ellipsis,
      ),
      trailing: Text(
        (incoming ? '+' : '') + formatMoney(line.amountCentimes, line.currency),
        style: text.titleSmall?.copyWith(color: incoming ? scheme.primary : scheme.onSurface, fontWeight: FontWeight.w600),
      ),
    );
  }
}

extension on String {
  String? get ifEmptyNull => isEmpty ? null : this;
}
