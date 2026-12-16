import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../checkout/idempotency_key.dart';
import 'wallet_controller.dart';
import 'wallet_models.dart';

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

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final summary = _summary;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Top up'))),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text(tr('How much?'), style: text.titleMedium),
          const SizedBox(height: TastySpacing.stackSm),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [
              for (final amount in _chips)
                if (summary.topUpMaxCentimes == 0 || amount <= summary.topUpMaxCentimes)
                  ChoiceChip(
                    key: Key('top-up-chip-$amount'),
                    label: Text(formatMoney(amount, summary.currency)),
                    selected: _chosen == amount,
                    onSelected: _busy
                        ? null
                        : (_) => setState(() {
                              _chosen = amount;
                              _amount.clear();
                            }),
                  ),
            ],
          ),
          const SizedBox(height: TastySpacing.stackSm),
          TextField(
            key: const Key('top-up-amount'),
            controller: _amount,
            enabled: !_busy,
            keyboardType: TextInputType.number,
            decoration: InputDecoration(labelText: tr('Other amount (FC)')),
            onChanged: (_) => setState(() => _chosen = null),
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          Text(tr('Pay with'), style: text.titleMedium),
          const SizedBox(height: TastySpacing.stackSm),
          RadioGroup<String>(
            groupValue: _source,
            onChanged: (value) {
              if (!_busy && value != null) setState(() => _source = value);
            },
            child: Column(
              children: [
                if (summary.mobileMoneyTopUp)
                  for (final network in _networks.entries)
                    RadioListTile<String>(
                      key: Key('top-up-${network.key}'),
                      contentPadding: EdgeInsets.zero,
                      value: network.key,
                      title: Text(network.value),
                    ),
                if (summary.cardTopUp)
                  for (final card in summary.cards.where((c) => !c.expired))
                    RadioListTile<String>(
                      key: Key('top-up-card-${card.id}'),
                      contentPadding: EdgeInsets.zero,
                      value: 'card:${card.id}',
                      title: Text(tr('{brand} ending in {last4}', {'brand': card.brand, 'last4': card.last4})),
                    ),
              ],
            ),
          ),
          if (!_source.startsWith('card:'))
            TextField(
              key: const Key('top-up-phone'),
              controller: _phone,
              enabled: !_busy,
              keyboardType: TextInputType.phone,
              decoration: InputDecoration(labelText: tr('Mobile money number')),
            ),
          if (_waitingFor != null) ...[
            const SizedBox(height: TastySpacing.stackMd),
            Row(
              children: [
                const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2)),
                const SizedBox(width: 12),
                Expanded(child: Text(tr('Approve the payment on your phone. Your wallet updates as soon as your network confirms.'), key: const Key('top-up-waiting'))),
              ],
            ),
          ],
          if (_error != null) ...[
            const SizedBox(height: TastySpacing.stackMd),
            Text(_error!, key: const Key('top-up-error'), style: text.bodyMedium?.copyWith(color: scheme.error)),
          ],
          const SizedBox(height: TastySpacing.sectionGap),
          FilledButton(
            key: const Key('top-up-submit'),
            onPressed: _busy ? null : _submit,
            child: Text(_busy ? tr('Please wait…') : tr('Top up')),
          ),
        ],
      ),
    );
  }
}
