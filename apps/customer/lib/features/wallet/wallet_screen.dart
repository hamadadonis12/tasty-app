import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../../widgets/tasty_brand_logos.dart';
import '../session/customer_services.dart';
import 'send_money_screen.dart';
import 'top_up_screen.dart';
import 'wallet_controller.dart';
import 'wallet_models.dart';
import 'wallet_receipt_screen.dart';

/// The customer's wallet (docs/ops/wallet.md), in the approved 2027 design
/// (design "TastyLife Wallet: customer app", board Wallet):
///
/// - a dark balance card with the TastyLife mark, the balance (which can be
///   hidden) and the customer's name;
/// - three actions: Add money, Send, Cards (each only while it is on);
/// - the cards saved for top-ups;
/// - the activity, filtered, grouped by day.
///
/// Opened from the Wallet row on Profile, shown only to a signed-in customer
/// while the wallet is switched on. Works in light and dark.
class WalletScreen extends StatefulWidget {
  const WalletScreen({super.key, this.controller});

  /// For tests; the app uses CustomerServices.instance.wallet.
  final WalletController? controller;

  @override
  State<WalletScreen> createState() => _WalletScreenState();
}

class _WalletScreenState extends State<WalletScreen> {
  WalletController? get _wallet => widget.controller ?? CustomerServices.instance.wallet;

  static const _filters = <String?>[null, 'payment', 'topup', 'refund', 'sent', 'received'];

  final _cardsKey = GlobalKey();
  bool _hidden = false;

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

  void _showCards() {
    final target = _cardsKey.currentContext;
    if (target != null) {
      Scrollable.ensureVisible(target, duration: const Duration(milliseconds: 350), curve: Curves.easeOutCubic);
    }
  }

  void _showHelp() {
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (ctx) {
        final text = Theme.of(ctx).textTheme;
        return SafeArea(
          child: Padding(
            padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.marginPage),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(tr('About the wallet'), style: text.titleLarge?.copyWith(fontWeight: FontWeight.w600)),
                const SizedBox(height: TastySpacing.stackSm),
                Text(tr('Pay for orders with your balance. Refunds come back here, and you can add money from mobile money or a card.'), style: text.bodyMedium),
              ],
            ),
          ),
        );
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final wallet = _wallet;

    return Scaffold(
      backgroundColor: scheme.surface,
      body: SafeArea(
        bottom: false,
        child: Column(
          children: [
            _Header(onBack: () => Navigator.of(context).maybePop(), onHelp: _showHelp),
            Expanded(
              child: wallet == null
                  ? _Unavailable(message: tr('The wallet is not available right now.'))
                  : ListenableBuilder(
                      listenable: wallet,
                      builder: (context, _) {
                        final summary = wallet.summary;

                        if (summary == null && wallet.isLoading) {
                          return const Center(child: CircularProgressIndicator());
                        }

                        if (summary == null || !summary.enabled) {
                          return _Unavailable(
                            message: summary == null ? tr('We could not load your wallet') : tr('The wallet is not available right now.'),
                            onRetry: summary == null ? () => wallet.load() : null,
                          );
                        }

                        final onTopUp = summary.canTopUp ? () => _open(TopUpScreen(controller: wallet)) : null;
                        final onSend = summary.canSend ? () => _open(SendMoneyScreen(controller: wallet)) : null;
                        final groups = _groupByDay(wallet.lines);

                        return RefreshIndicator(
                          onRefresh: () => wallet.load(filter: wallet.filter),
                          child: ListView(
                            key: const Key('wallet-list'),
                            padding: const EdgeInsets.fromLTRB(20, 4, 20, 32),
                            children: [
                              _BalanceCard(
                                summary: summary,
                                hidden: _hidden,
                                name: AppState.instance.isAuthenticated ? AppState.instance.firstName : '',
                                onToggle: () => setState(() => _hidden = !_hidden),
                              ),
                              if (summary.simulated) ...[
                                const SizedBox(height: 10),
                                Text(
                                  tr('Test build: no real money moves.'),
                                  key: const Key('wallet-simulated'),
                                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                                ),
                              ],
                              if (onTopUp != null || onSend != null || summary.cards.isNotEmpty) ...[
                                const SizedBox(height: 22),
                                _Actions(
                                  onTopUp: onTopUp,
                                  onSend: onSend,
                                  onCards: summary.cards.isNotEmpty || summary.cardTopUp ? _showCards : null,
                                ),
                              ],
                              if (summary.cards.isNotEmpty || (summary.cardTopUp && onTopUp != null)) ...[
                                const SizedBox(height: 26),
                                _SavedCards(
                                  key: _cardsKey,
                                  cards: summary.cards,
                                  onAdd: onTopUp,
                                  onRemove: (card) => _removeCard(wallet, card),
                                ),
                              ],
                              const SizedBox(height: 26),
                              Text(tr('Activity'), style: _sectionTitle(context)),
                              const SizedBox(height: 12),
                              SingleChildScrollView(
                                scrollDirection: Axis.horizontal,
                                child: Row(
                                  children: [
                                    for (final filter in _filters)
                                      Padding(
                                        padding: const EdgeInsets.only(right: 8),
                                        child: _FilterPill(
                                          key: Key('wallet-filter-${filter ?? 'all'}'),
                                          label: _filterLabel(filter),
                                          selected: wallet.filter == filter,
                                          onTap: () => wallet.choose(filter),
                                        ),
                                      ),
                                  ],
                                ),
                              ),
                              const SizedBox(height: 6),
                              if (wallet.lines.isEmpty && !wallet.isLoading)
                                const _EmptyActivity(key: Key('wallet-empty')),
                              for (final group in groups) ...[
                                Padding(
                                  padding: const EdgeInsets.only(top: 12, bottom: 2),
                                  child: Text(
                                    group.label,
                                    style: text.labelLarge?.copyWith(color: scheme.onSurfaceVariant, fontWeight: FontWeight.w600),
                                  ),
                                ),
                                for (final line in group.lines) _LineRow(line: line),
                              ],
                              if (wallet.hasMore)
                                Padding(
                                  padding: const EdgeInsets.only(top: 8),
                                  child: TextButton(onPressed: wallet.loadMore, child: Text(tr('Show more'))),
                                ),
                            ],
                          ),
                        );
                      },
                    ),
            ),
          ],
        ),
      ),
    );
  }

  List<_DayGroup> _groupByDay(List<WalletLine> lines) {
    final now = DateTime.now();
    final today = DateTime(now.year, now.month, now.day);
    final groups = <_DayGroup>[];

    for (final line in lines) {
      final at = line.createdAt?.toLocal();
      final day = at == null ? null : DateTime(at.year, at.month, at.day);
      final label = switch (day) {
        null => tr('Earlier'),
        _ when day == today => tr('Today'),
        _ when day == today.subtract(const Duration(days: 1)) => tr('Yesterday'),
        _ => '${day.day.toString().padLeft(2, '0')}/${day.month.toString().padLeft(2, '0')}/${day.year}',
      };

      if (groups.isEmpty || groups.last.label != label) {
        groups.add(_DayGroup(label, [line]));
      } else {
        groups.last.lines.add(line);
      }
    }

    return groups;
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

TextStyle? _sectionTitle(BuildContext context) => Theme.of(context).textTheme.titleMedium?.copyWith(
      fontFamily: TastyTypography.displayFontFamily,
      fontWeight: FontWeight.w600,
      fontSize: 16,
    );

class _DayGroup {
  _DayGroup(this.label, this.lines);

  final String label;
  final List<WalletLine> lines;
}

class _Header extends StatelessWidget {
  const _Header({required this.onBack, required this.onHelp});

  final VoidCallback onBack;
  final VoidCallback onHelp;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.fromLTRB(20, 8, 20, 12),
      child: Row(
        children: [
          _RoundButton(icon: Icons.chevron_left_rounded, tooltip: MaterialLocalizations.of(context).backButtonTooltip, onTap: onBack),
          const SizedBox(width: 12),
          Expanded(
            child: Text(
              tr('Wallet'),
              style: Theme.of(context).textTheme.titleLarge?.copyWith(
                    fontFamily: TastyTypography.displayFontFamily,
                    fontWeight: FontWeight.w600,
                    fontSize: 20,
                    letterSpacing: -0.2,
                  ),
            ),
          ),
          _RoundButton(icon: Icons.help_outline_rounded, tooltip: tr('About the wallet'), onTap: onHelp),
        ],
      ),
    );
  }
}

class _RoundButton extends StatelessWidget {
  const _RoundButton({required this.icon, required this.tooltip, required this.onTap});

  final IconData icon;
  final String tooltip;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Tooltip(
      message: tooltip,
      child: Material(
        color: scheme.surfaceContainer,
        shape: const CircleBorder(),
        child: InkWell(
          customBorder: const CircleBorder(),
          onTap: onTap,
          child: SizedBox(width: 44, height: 44, child: Icon(icon, size: 22, color: scheme.onSurface)),
        ),
      ),
    );
  }
}

/// The balance: always dark and warm, in light and dark mode alike.
class _BalanceCard extends StatelessWidget {
  const _BalanceCard({required this.summary, required this.hidden, required this.name, required this.onToggle});

  final WalletSummary summary;
  final bool hidden;
  final String name;
  final VoidCallback onToggle;

  static const _ink = Color(0xFF1D1915);
  static const _muted = Color(0xFFC9BFB5);

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final amount = formatMoney(summary.balanceCentimes, summary.currency);

    return Container(
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: dark ? const Color(0xFF221D18) : _ink,
        borderRadius: BorderRadius.circular(28),
        border: dark ? Border.all(color: const Color(0xFF3A322A)) : null,
        boxShadow: dark ? null : const [BoxShadow(color: Color(0x381D1915), blurRadius: 40, offset: Offset(0, 18))],
      ),
      child: Stack(
        children: [
          const Positioned(right: -120, top: -40, child: CustomPaint(size: Size(390, 230), painter: _RingsPainter())),
          Padding(
            padding: const EdgeInsets.fromLTRB(22, 22, 22, 20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Image.asset(
                      TastyLogoAssets.tastyLife,
                      height: 52,
                      fit: BoxFit.contain,
                      errorBuilder: (_, _, _) => const SizedBox(height: 52),
                    ),
                    const Spacer(),
                    Tooltip(
                      message: hidden ? tr('Show balance') : tr('Hide balance'),
                      child: Material(
                        color: Colors.white.withValues(alpha: 0.1),
                        shape: const CircleBorder(),
                        child: InkWell(
                          key: const Key('wallet-hide-balance'),
                          customBorder: const CircleBorder(),
                          onTap: onToggle,
                          child: SizedBox(
                            width: 40,
                            height: 40,
                            child: Icon(hidden ? Icons.visibility_off_outlined : Icons.visibility_outlined, size: 19, color: Colors.white),
                          ),
                        ),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 22),
                Text(tr('Available balance'), style: const TextStyle(fontSize: 13, color: _muted)),
                const SizedBox(height: 4),
                Text(
                  hidden ? '••• ••• ${summary.currency == 'CDF' ? 'FC' : summary.currency}' : amount,
                  key: const Key('wallet-balance'),
                  semanticsLabel: hidden ? tr('Balance hidden') : amount,
                  style: const TextStyle(
                    fontFamily: TastyTypography.displayFontFamily,
                    fontSize: 40,
                    height: 1.1,
                    fontWeight: FontWeight.w600,
                    letterSpacing: -0.8,
                    color: Colors.white,
                    fontFeatures: [FontFeature.tabularFigures()],
                  ),
                ),
                if (name.isNotEmpty) ...[
                  const SizedBox(height: 18),
                  Text(name, style: const TextStyle(fontSize: 12.5, color: _muted)),
                ],
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _RingsPainter extends CustomPainter {
  const _RingsPainter();

  @override
  void paint(Canvas canvas, Size size) {
    const center = Offset(260, 110);
    const rings = [(70.0, 0.55), (100.0, 0.32), (130.0, 0.18), (160.0, 0.09)];
    for (final (radius, opacity) in rings) {
      canvas.drawCircle(
        center,
        radius,
        Paint()
          ..style = PaintingStyle.stroke
          ..strokeWidth = 1.2
          ..color = TastyColors.primary.withValues(alpha: opacity),
      );
    }
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}

class _Actions extends StatelessWidget {
  const _Actions({this.onTopUp, this.onSend, this.onCards});

  final VoidCallback? onTopUp;
  final VoidCallback? onSend;
  final VoidCallback? onCards;

  @override
  Widget build(BuildContext context) {
    final tiles = <Widget>[
      if (onTopUp != null)
        _ActionTile(key: const Key('wallet-top-up'), icon: Icons.add_rounded, label: tr('Add money'), onTap: onTopUp!, accent: true),
      if (onSend != null)
        _ActionTile(key: const Key('wallet-send'), icon: Icons.arrow_forward_rounded, label: tr('Send'), onTap: onSend!),
      if (onCards != null)
        _ActionTile(key: const Key('wallet-cards'), icon: Icons.credit_card_rounded, label: tr('Cards'), onTap: onCards!),
    ];

    return Row(
      children: [
        for (var i = 0; i < tiles.length; i++) ...[
          if (i > 0) const SizedBox(width: 10),
          Expanded(child: tiles[i]),
        ],
      ],
    );
  }
}

class _ActionTile extends StatelessWidget {
  const _ActionTile({super.key, required this.icon, required this.label, required this.onTap, this.accent = false});

  final IconData icon;
  final String label;
  final VoidCallback onTap;
  final bool accent;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final fg = accent ? TastyColors.onPrimary : scheme.onSurface;

    return Material(
      color: accent ? TastyColors.primary : scheme.surfaceContainerLowest,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(20),
        side: accent ? BorderSide.none : BorderSide(color: scheme.surfaceContainerHigh),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(20),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 14, horizontal: 6),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(icon, size: 24, color: fg),
              const SizedBox(height: 8),
              Text(
                label,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w600, color: fg),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _SavedCards extends StatelessWidget {
  const _SavedCards({super.key, required this.cards, required this.onRemove, this.onAdd});

  final List<WalletCard> cards;
  final VoidCallback? onAdd;
  final void Function(WalletCard card) onRemove;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Expanded(child: Text(tr('Saved for top-ups'), style: _sectionTitle(context))),
            if (onAdd != null)
              TextButton(
                onPressed: onAdd,
                style: TextButton.styleFrom(foregroundColor: Theme.of(context).brightness == Brightness.dark ? TastyColors.primaryDark : const Color(0xFF895100)),
                child: Text(tr('Add')),
              ),
          ],
        ),
        const SizedBox(height: 6),
        if (cards.isEmpty)
          Text(tr('Cards you add when topping up are kept here.'), style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant))
        else
          LayoutBuilder(
            builder: (context, box) {
              final width = (box.maxWidth - 10) / 2;
              return Wrap(
                spacing: 10,
                runSpacing: 10,
                children: [for (final card in cards) SizedBox(width: width, child: _CardTile(card: card, onRemove: () => onRemove(card)))],
              );
            },
          ),
      ],
    );
  }
}

class _CardTile extends StatelessWidget {
  const _CardTile({required this.card, required this.onRemove});

  final WalletCard card;
  final VoidCallback onRemove;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final brand = card.brand.toUpperCase();

    return Material(
      key: Key('wallet-card-${card.id}'),
      color: scheme.surfaceContainerLowest,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16), side: BorderSide(color: scheme.surfaceContainerHigh)),
      child: InkWell(
        borderRadius: BorderRadius.circular(16),
        onLongPress: onRemove,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 12, 4, 12),
          child: Row(
            children: [
              Container(
                width: 36,
                height: 36,
                alignment: Alignment.center,
                decoration: BoxDecoration(color: const Color(0xFF1C1B1B), borderRadius: BorderRadius.circular(10)),
                child: Text(
                  brand.length > 4 ? brand.substring(0, 4) : brand,
                  style: const TextStyle(fontSize: 10, fontWeight: FontWeight.w700, color: Colors.white),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('•••• ${card.last4}', style: const TextStyle(fontSize: 13.5, fontWeight: FontWeight.w600, fontFeatures: [FontFeature.tabularFigures()])),
                    Text(
                      card.expired ? tr('Expired') : tr('Expires {date}', {'date': card.expiry}),
                      style: TextStyle(fontSize: 12, color: card.expired ? scheme.error : scheme.onSurfaceVariant),
                    ),
                  ],
                ),
              ),
              IconButton(
                tooltip: tr('Remove'),
                visualDensity: VisualDensity.compact,
                icon: Icon(Icons.close_rounded, size: 18, color: scheme.onSurfaceVariant),
                onPressed: onRemove,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _FilterPill extends StatelessWidget {
  const _FilterPill({super.key, required this.label, required this.selected, required this.onTap});

  final String label;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final on = scheme.onSurface;

    return Semantics(
      selected: selected,
      button: true,
      child: Material(
        color: selected ? on : scheme.surfaceContainerLowest,
        shape: StadiumBorder(side: BorderSide(color: selected ? on : scheme.surfaceContainerHighest)),
        child: InkWell(
          customBorder: const StadiumBorder(),
          onTap: onTap,
          child: Container(
            height: 36,
            padding: const EdgeInsets.symmetric(horizontal: 14),
            alignment: Alignment.center,
            child: Text(
              label,
              style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: selected ? scheme.surface : on),
            ),
          ),
        ),
      ),
    );
  }
}

class _EmptyActivity extends StatelessWidget {
  const _EmptyActivity({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 36),
      child: Column(
        children: [
          Container(
            width: 56,
            height: 56,
            decoration: BoxDecoration(color: scheme.surfaceContainer, shape: BoxShape.circle),
            child: Icon(Icons.receipt_long_outlined, color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: 12),
          Text(tr('Nothing here yet.'), style: text.titleSmall?.copyWith(fontWeight: FontWeight.w600)),
          const SizedBox(height: 4),
          Text(
            tr('Money you add, spend or get back shows here.'),
            textAlign: TextAlign.center,
            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ],
      ),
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

  String get _mark {
    String initials(String? name, String fallback) {
      final parts = (name ?? '').trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty).toList();
      if (parts.isEmpty) return fallback;
      return (parts.first[0] + (parts.length > 1 ? parts[1][0] : '')).toUpperCase();
    }

    return switch (line.kind) {
      'topup' => '+',
      'refund' || 'reversal' => '↺',
      'payment' => initials(line.restaurantName, 'TL'),
      'sent' || 'received' => initials(line.otherPerson, '•'),
      _ => '•',
    };
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final dark = Theme.of(context).brightness == Brightness.dark;
    final incoming = line.amountCentimes > 0;
    final at = line.createdAt?.toLocal();
    final green = dark ? const Color(0xFF7BD497) : const Color(0xFF1B6B34);

    final (Color bg, Color fg) = switch (line.kind) {
      'payment' => dark ? (const Color(0xFF3A2A15), TastyColors.primary) : (const Color(0xFFFFF1E2), const Color(0xFF895100)),
      'topup' || 'received' => dark ? (const Color(0xFF173222), green) : (const Color(0xFFE3F4E8), green),
      'refund' || 'reversal' => dark ? (const Color(0xFF25292D), const Color(0xFFB9C4CE)) : (const Color(0xFFEEF0F2), const Color(0xFF3B4650)),
      _ => (scheme.surfaceContainer, scheme.onSurface),
    };

    final detail = [
      if (line.orderReference != null) line.orderReference!,
      if (line.note != null && line.note!.isNotEmpty) '“${line.note!}”',
      if (line.reason != null && line.reason!.isNotEmpty) line.reason!,
      if (at != null) '${at.hour.toString().padLeft(2, '0')}:${at.minute.toString().padLeft(2, '0')}',
    ].join(', ');

    return InkWell(
      onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => WalletReceiptScreen(line: line, title: _title, mark: _mark, markColors: (bg, fg)),
      )),
      child: Container(
      key: Key('wallet-line-${line.id}-${line.kind}'),
      padding: const EdgeInsets.symmetric(vertical: 10),
      decoration: BoxDecoration(border: Border(bottom: BorderSide(color: scheme.surfaceContainer))),
      child: Row(
        children: [
          Container(
            width: 42,
            height: 42,
            alignment: Alignment.center,
            decoration: BoxDecoration(color: bg, shape: BoxShape.circle),
            child: Text(_mark, style: TextStyle(fontSize: 13, fontWeight: FontWeight.w700, color: fg)),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(_title, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 14.5, fontWeight: FontWeight.w600)),
                if (detail.isNotEmpty)
                  Text(
                    detail,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(fontSize: 12.5, color: scheme.onSurfaceVariant),
                  ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          Text(
            (incoming ? '+' : '') + formatMoney(line.amountCentimes, line.currency),
            style: TextStyle(
              fontFamily: TastyTypography.displayFontFamily,
              fontSize: 14.5,
              fontWeight: FontWeight.w600,
              color: incoming ? green : scheme.onSurface,
              fontFeatures: const [FontFeature.tabularFigures()],
            ),
          ),
        ],
      ),
    ),
    );
  }
}

class _Unavailable extends StatelessWidget {
  const _Unavailable({required this.message, this.onRetry});

  final String message;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(message, key: const Key('wallet-unavailable'), style: Theme.of(context).textTheme.titleMedium, textAlign: TextAlign.center),
            if (onRetry != null) ...[
              const SizedBox(height: TastySpacing.stackMd),
              FilledButton(onPressed: onRetry, child: Text(tr('Try again'))),
            ],
          ],
        ),
      ),
    );
  }
}
