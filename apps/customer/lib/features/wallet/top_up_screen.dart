import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../checkout/idempotency_key.dart';
import 'wallet_controller.dart';
import 'wallet_models.dart';
import 'wallet_ui.dart';

/// Adding money to the wallet (docs/ops/wallet.md): an amount (chips or
/// typed), then mobile money - the network and the number to charge - or a
/// saved card when a card provider is connected.
///
/// Mobile money is approved on the phone; the wallet is credited only when
/// the provider confirms, so this screen waits and asks the server, and says
/// plainly what is happening.
class TopUpScreen extends StatefulWidget {
  const TopUpScreen({super.key, required this.controller, this.pollEvery = const Duration(seconds: 3)});

  final WalletController controller;

  /// How often the server is asked while the phone approves; short in tests.
  final Duration pollEvery;

  @override
  State<TopUpScreen> createState() => _TopUpScreenState();
}

class _TopUpScreenState extends State<TopUpScreen> {
  static const _chips = [500000, 1000000, 2000000, 5000000];
  static const _networks = {'mpesa': 'M-Pesa', 'orange_money': 'Orange Money', 'airtel_money': 'Airtel Money'};

  final _amount = TextEditingController();
  late final TextEditingController _phone = TextEditingController(text: AppState.instance.phone);
  int? _chosen;
  String _source = 'mpesa';
  bool _busy = false;
  String? _error;
  String? _waitingFor;
  Timer? _poll;
  int _polls = 0;
  String _key = newIdempotencyKey();

  WalletSummary get _summary => widget.controller.summary ?? WalletSummary.off;

  @override
  void initState() {
    super.initState();
    if (!_summary.mobileMoneyTopUp && _summary.cardTopUp && _summary.cards.isNotEmpty) {
      _source = 'card:${_summary.cards.first.id}';
    }
  }

  @override
  void dispose() {
    _poll?.cancel();
    _amount.dispose();
    _phone.dispose();
    super.dispose();
  }

  int? get _amountCentimes {
    if (_chosen != null) return _chosen;
    final typed = int.tryParse(_amount.text.replaceAll(RegExp(r'[\s .,]'), ''));
    return typed == null ? null : typed * 100;
  }

  Future<void> _submit() async {
    final amount = _amountCentimes;
    final min = _summary.topUpMinCentimes;
    final max = _summary.topUpMaxCentimes;
    if (amount == null || amount <= 0) {
      setState(() => _error = tr('Choose or type an amount.'));
      return;
    }
    if ((min > 0 && amount < min) || (max > 0 && amount > max)) {
      setState(() => _error = tr('Top up between {min} and {max}.', {'min': formatMoney(min, _summary.currency), 'max': formatMoney(max, _summary.currency)}));
      return;
    }

    setState(() {
      _busy = true;
      _error = null;
    });

    final repository = widget.controller.repository;
    final result = _source.startsWith('card:')
        ? await repository.topUpCard(amountCentimes: amount, cardId: _source.substring(5), idempotencyKey: _key)
        : await repository.topUpMobileMoney(amountCentimes: amount, method: _source, phone: _phone.text.trim(), idempotencyKey: _key);

    if (!mounted) return;

    result.fold(
      (status) {
        if (status.credited) {
          _done(status);
        } else if (status.status == 'failed') {
          setState(() {
            _busy = false;
            _error = tr('The payment was refused. Check the number and your balance, then try again.');
            _key = newIdempotencyKey();
          });
        } else {
          setState(() => _waitingFor = status.paymentId);
          _poll = Timer.periodic(widget.pollEvery, (_) => _check());
        }
      },
      (failure) => setState(() {
        _busy = false;
        _error = failure.firstFieldError ?? failure.message;
      }),
    );
  }

  Future<void> _check() async {
    final id = _waitingFor;
    if (id == null) return;
    _polls++;
    final result = await widget.controller.repository.topUpStatus(id);
    if (!mounted) return;
    final status = result.valueOrNull;
    if (status == null) return;
    if (status.credited) {
      _poll?.cancel();
      _done(status);
    } else if (status.isOver || _polls > 60) {
      _poll?.cancel();
      setState(() {
        _busy = false;
        _waitingFor = null;
        _key = newIdempotencyKey();
        _error = status.isOver
            ? tr('The payment was not approved. Nothing was added.')
            : tr('No answer yet from your network. If you approved it, your wallet will update by itself.');
      });
    }
  }

  void _done(TopUpStatus status) {
    final balance = status.balanceCentimes;
    if (balance != null) widget.controller.balanceChanged(balance);
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(
      key: const Key('top-up-done'),
      content: Text(tr('{amount} added to your wallet.', {'amount': formatMoney(status.amountCentimes, _summary.currency)})),
    ));
    Navigator.of(context).pop(true);
  }

  static const _networkMarks = {
    'mpesa': ('MP', Color(0xFFE3F4E8), Color(0xFF1B6B34)),
    'orange_money': ('OM', Color(0xFFFFE8D6), Color(0xFF8A3B00)),
    'airtel_money': ('AM', Color(0xFFFDE2E2), Color(0xFF9B1C1C)),
  };

  /// The same marks on dark: deep tints with light ink, not pale chips.
  static const _networkMarksDark = {
    'mpesa': ('MP', Color(0xFF173222), Color(0xFF7BD497)),
    'orange_money': ('OM', Color(0xFF3A2A15), Color(0xFFF0A050)),
    'airtel_money': ('AM', Color(0xFF3A1A1A), Color(0xFFFF8A80)),
  };

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final summary = _summary;
    final amount = _amountCentimes;
    final shownAmount = amount == null ? '' : formatMoney(amount, summary.currency);
    final marks = Theme.of(context).brightness == Brightness.dark ? _networkMarksDark : _networkMarks;

    return WalletPage(
      title: tr('Add money'),
      bottom: WalletMainButton(
        key: const Key('top-up-submit'),
        label: _busy
            ? tr('Please wait…')
            : amount == null || amount <= 0
                ? tr('Top up')
                : tr('Add {amount}', {'amount': shownAmount}),
        onPressed: _busy ? null : _submit,
      ),
      children: [
        WalletBigAmount(
          label: tr('How much?'),
          caption: amount == null || amount <= 0
              ? Text(tr('Your balance: {amount}', {'amount': formatMoney(summary.balanceCentimes, summary.currency)}))
              : Text.rich(TextSpan(children: [
                  TextSpan(text: tr('Balance after: ')),
                  TextSpan(
                    text: formatMoney(summary.balanceCentimes + amount, summary.currency),
                    style: TextStyle(fontWeight: FontWeight.w700, color: scheme.onSurface),
                  ),
                ])),
          child: SizedBox(
            width: 230,
            child: TextField(
              key: const Key('top-up-amount'),
              controller: _amount,
              enabled: !_busy,
              keyboardType: TextInputType.number,
              textAlign: TextAlign.right,
              style: WalletBigAmount.numberStyle(context),
              decoration: InputDecoration(
                border: InputBorder.none,
                isCollapsed: true,
                hintText: _chosen == null ? '0' : (_chosen! ~/ 100).toString().replaceAllMapped(RegExp(r'\B(?=(\d{3})+(?!\d))'), (_) => ' '),
                hintStyle: WalletBigAmount.numberStyle(context).copyWith(color: _chosen == null ? scheme.outlineVariant : scheme.onSurface),
                semanticCounterText: tr('Other amount (FC)'),
              ),
              onChanged: (_) => setState(() => _chosen = null),
            ),
          ),
        ),
        const SizedBox(height: 18),
        Row(
          children: [
            for (final (i, chip) in _chips.indexed)
              if (summary.topUpMaxCentimes == 0 || chip <= summary.topUpMaxCentimes) ...[
                if (i > 0) const SizedBox(width: 8),
                Expanded(child: _Preset(
                  key: Key('top-up-chip-$chip'),
                  label: formatMoney(chip, summary.currency).replaceAll(RegExp(r'\s?FC$'), ''),
                  selected: _chosen == chip,
                  onTap: _busy
                      ? null
                      : () => setState(() {
                            _chosen = chip;
                            _amount.clear();
                          }),
                )),
              ],
          ],
        ),
        const SizedBox(height: 26),
        WalletSectionTitle(tr('Pay from')),
        if (summary.mobileMoneyTopUp)
          for (final network in _networks.entries)
            WalletChoiceRow(
              key: Key('top-up-${network.key}'),
              mark: marks[network.key]!.$1,
              markColors: (marks[network.key]!.$2, marks[network.key]!.$3),
              title: network.value,
              subtitle: _source == network.key ? tr('Approve on your phone with your PIN') : tr('Enter your number next'),
              selected: _source == network.key,
              onTap: _busy ? null : () => setState(() => _source = network.key),
            ),
        if (summary.cardTopUp)
          for (final card in summary.cards.where((c) => !c.expired))
            WalletChoiceRow(
              key: Key('top-up-card-${card.id}'),
              mark: card.brand.toUpperCase().length > 4 ? card.brand.toUpperCase().substring(0, 4) : card.brand.toUpperCase(),
              markColors: (const Color(0xFF1C1B1B), Colors.white),
              title: tr('{brand} ending in {last4}', {'brand': card.brand, 'last4': card.last4}),
              selected: _source == 'card:${card.id}',
              onTap: _busy ? null : () => setState(() => _source = 'card:${card.id}'),
            ),
        if (!_source.startsWith('card:')) ...[
          const SizedBox(height: 6),
          TextField(
            key: const Key('top-up-phone'),
            controller: _phone,
            enabled: !_busy,
            keyboardType: TextInputType.phone,
            decoration: walletInput(context, label: tr('Mobile money number'), prefixIcon: const Icon(Icons.phone_iphone_rounded)),
          ),
        ],
        if (_waitingFor != null) ...[
          const SizedBox(height: 18),
          Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(color: scheme.surfaceContainer, borderRadius: BorderRadius.circular(16)),
            child: Row(
              children: [
                const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2)),
                const SizedBox(width: 12),
                Expanded(child: Text(tr('Approve the payment on your phone. Your wallet updates as soon as your network confirms.'), key: const Key('top-up-waiting'))),
              ],
            ),
          ),
        ],
        if (_error != null) ...[
          const SizedBox(height: 14),
          Text(_error!, key: const Key('top-up-error'), style: TextStyle(color: scheme.error, fontSize: 14)),
        ],
        const SizedBox(height: 22),
        WalletNote(
          summary.topUpMaxCentimes > 0
              ? tr('You approve the payment on your phone with your mobile money PIN. Up to {max} at a time.', {'max': formatMoney(summary.topUpMaxCentimes, summary.currency)})
              : tr('You approve the payment on your phone with your mobile money PIN.'),
          icon: Icons.lock_outline_rounded,
        ),
      ],
    );
  }
}

/// One of the four quick amounts; the chosen one is ink.
class _Preset extends StatelessWidget {
  const _Preset({super.key, required this.label, required this.selected, required this.onTap});

  final String label;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      selected: selected,
      button: true,
      child: Material(
        color: selected ? scheme.onSurface : scheme.surfaceContainerLowest,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(14),
          side: BorderSide(color: selected ? scheme.onSurface : scheme.surfaceContainerHighest),
        ),
        child: InkWell(
          borderRadius: BorderRadius.circular(14),
          onTap: onTap,
          child: SizedBox(
            height: 44,
            child: Center(
              child: FittedBox(
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 4),
                  child: Text(
                    label,
                    style: TextStyle(
                      fontFamily: TastyTypography.displayFontFamily,
                      fontSize: 14,
                      fontWeight: FontWeight.w600,
                      color: selected ? scheme.surface : scheme.onSurface,
                      fontFeatures: const [FontFeature.tabularFigures()],
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
