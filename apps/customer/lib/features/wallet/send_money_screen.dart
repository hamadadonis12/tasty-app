import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../api/api_error.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../checkout/idempotency_key.dart';
import 'wallet_controller.dart';
import 'wallet_models.dart';

/// Sending money to another TastyLife account (docs/ops/wallet.md).
///
/// Three steps: the recipient's phone number, the amount and an optional
/// note; then a check of who it is ("Amani K." and a masked number) and the
/// code texted to the customer's own phone; then the result. Nothing moves
/// before the code is typed, and a retried tap never sends twice.
class SendMoneyScreen extends StatefulWidget {
  const SendMoneyScreen({super.key, required this.controller});

  final WalletController controller;

  @override
  State<SendMoneyScreen> createState() => _SendMoneyScreenState();
}

enum _Step { details, confirm, done }

class _SendMoneyScreenState extends State<SendMoneyScreen> {
  final _phone = TextEditingController();
  final _amount = TextEditingController();
  final _note = TextEditingController();
  final _code = TextEditingController();

  _Step _step = _Step.details;
  bool _busy = false;
  String? _error;
  PreparedTransfer? _prepared;
  String _prepareKey = newIdempotencyKey();
  String _confirmKey = newIdempotencyKey();

  WalletSummary get _summary => widget.controller.summary ?? WalletSummary.off;

  @override
  void dispose() {
    _phone.dispose();
    _amount.dispose();
    _note.dispose();
    _code.dispose();
    super.dispose();
  }

  int? get _amountCentimes {
    final typed = int.tryParse(_amount.text.replaceAll(RegExp(r'[\s .,]'), ''));
    return typed == null ? null : typed * 100;
  }

  String _message(ApiFailure failure) => switch (failure.code) {
        ApiErrorCode.walletInsufficientFunds => tr('There is not enough money in your wallet.'),
        ApiErrorCode.walletLimitReached => _limitMessage(failure),
        ApiErrorCode.walletUnavailable => tr('Sending money is not available right now.'),
        _ => failure.firstFieldError ?? failure.message,
      };

  String _limitMessage(ApiFailure failure) {
    final left = failure.details['left_centimes'];
    return switch (failure.details['limit']) {
      'transfer_min' => tr('This is below the smallest amount you can send.'),
      'transfer_max' => tr('This is above the largest amount you can send at once.'),
      'daily_max' when left is num => tr('You can send {amount} more today.', {'amount': formatMoney(left.toInt(), _summary.currency)}),
      'monthly_max' when left is num => tr('You can send {amount} more this month.', {'amount': formatMoney(left.toInt(), _summary.currency)}),
      'account_too_new' => tr('Your account is too new to send money. Try again tomorrow.'),
      'max_balance' => tr('The recipient\'s wallet cannot hold this much.'),
      _ => tr('You have reached a limit for sending money. Try again later.'),
    };
  }

  Future<void> _continue() async {
    final amount = _amountCentimes;
    if (_phone.text.trim().isEmpty) {
      setState(() => _error = tr('Enter the phone number of the person you are sending to.'));
      return;
    }
    if (amount == null || amount <= 0) {
      setState(() => _error = tr('Enter an amount.'));
      return;
    }
    if (amount > _summary.balanceCentimes) {
      setState(() => _error = tr('There is not enough money in your wallet.'));
      return;
    }

    setState(() {
      _busy = true;
      _error = null;
    });

    final result = await widget.controller.repository.prepareTransfer(
      phone: _phone.text.trim(),
      amountCentimes: amount,
      note: _note.text,
      idempotencyKey: _prepareKey,
    );
    if (!mounted) return;

    result.fold(
      (prepared) => setState(() {
        _busy = false;
        _prepared = prepared;
        _step = _Step.confirm;
        _code.text = prepared.simulatedCode ?? '';
      }),
      (failure) => setState(() {
        _busy = false;
        _error = _message(failure);
        // Something must change before trying again: a new attempt, a new key.
        _prepareKey = newIdempotencyKey();
      }),
    );
  }

  Future<void> _confirm() async {
    final prepared = _prepared;
    if (prepared == null) return;
    if (_code.text.trim().isEmpty) {
      setState(() => _error = tr('Enter the code we sent you.'));
      return;
    }

    setState(() {
      _busy = true;
      _error = null;
    });

    final result = await widget.controller.repository.confirmTransfer(
      transferId: prepared.transfer.id,
      code: _code.text.trim(),
      idempotencyKey: _confirmKey,
    );
    if (!mounted) return;

    result.fold(
      (transfer) {
        widget.controller.balanceChanged(widget.controller.balance - transfer.amountCentimes);
        setState(() {
          _busy = false;
          _step = _Step.done;
        });
        // The server's own balance, a moment later.
        widget.controller.refresh();
      },
      (failure) => setState(() {
        _busy = false;
        _error = _message(failure);
        _confirmKey = newIdempotencyKey();
      }),
    );
  }

  Future<void> _back() async {
    final prepared = _prepared;
    if (prepared != null) await widget.controller.repository.cancelTransfer(prepared.transfer.id);
    if (!mounted) return;
    setState(() {
      _step = _Step.details;
      _prepared = null;
      _error = null;
      _code.clear();
      _prepareKey = newIdempotencyKey();
    });
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(tr('Send money'))),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: switch (_step) {
          _Step.details => _details(context),
          _Step.confirm => _confirmation(context),
          _Step.done => _success(context),
        },
      ),
    );
  }

  Widget? _errorText(BuildContext context) => _error == null
      ? null
      : Padding(
          padding: const EdgeInsets.only(top: TastySpacing.stackMd),
          child: Text(_error!, key: const Key('send-error'), style: TextStyle(color: Theme.of(context).colorScheme.error)),
        );

  List<Widget> _details(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return [
      Text(tr('Available: {amount}', {'amount': formatMoney(_summary.balanceCentimes, _summary.currency)}), key: const Key('send-available'), style: text.bodyMedium),
      const SizedBox(height: TastySpacing.stackMd),
      TextField(
        key: const Key('send-phone'),
        controller: _phone,
        enabled: !_busy,
        keyboardType: TextInputType.phone,
        decoration: InputDecoration(labelText: tr('Their phone number'), hintText: '08X XXX XXXX'),
      ),
      const SizedBox(height: TastySpacing.stackSm),
      TextField(
        key: const Key('send-amount'),
        controller: _amount,
        enabled: !_busy,
        keyboardType: TextInputType.number,
        decoration: InputDecoration(labelText: tr('Amount (FC)')),
      ),
      const SizedBox(height: TastySpacing.stackSm),
      TextField(
        key: const Key('send-note'),
        controller: _note,
        enabled: !_busy,
        maxLength: 140,
        decoration: InputDecoration(labelText: tr('Note (optional)')),
      ),
      ?_errorText(context),
      const SizedBox(height: TastySpacing.stackMd),
      FilledButton(
        key: const Key('send-continue'),
        onPressed: _busy ? null : _continue,
        child: Text(_busy ? tr('Please wait…') : tr('Continue')),
      ),
    ];
  }

  List<Widget> _confirmation(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final prepared = _prepared!;
    final who = prepared.recipient.name ?? tr('this TastyLife customer');
    return [
      Text(
        tr('Send {amount} to {name}?', {'amount': formatMoney(prepared.transfer.amountCentimes, prepared.transfer.currency), 'name': who}),
        key: const Key('send-confirm-title'),
        style: text.titleLarge,
      ),
      const SizedBox(height: 4),
      Text(prepared.recipient.phone, key: const Key('send-recipient-phone'), style: text.bodyMedium),
      if (prepared.transfer.note != null) ...[
        const SizedBox(height: 4),
        Text('“${prepared.transfer.note}”', style: text.bodyMedium),
      ],
      const SizedBox(height: TastySpacing.stackMd),
      Text(tr('Check the name. Money sent to the wrong person can only be returned by TastyLife support.'), style: text.bodySmall),
      const SizedBox(height: TastySpacing.stackMd),
      Text(tr('We sent a code to {phone}. Type it to send the money.', {'phone': prepared.codeSentTo})),
      const SizedBox(height: TastySpacing.stackSm),
      TextField(
        key: const Key('send-code'),
        controller: _code,
        enabled: !_busy,
        keyboardType: TextInputType.number,
        decoration: InputDecoration(labelText: tr('Code')),
      ),
      ?_errorText(context),
      const SizedBox(height: TastySpacing.stackMd),
      FilledButton(
        key: const Key('send-confirm'),
        onPressed: _busy ? null : _confirm,
        child: Text(_busy ? tr('Please wait…') : tr('Send money')),
      ),
      TextButton(
        key: const Key('send-back'),
        onPressed: _busy ? null : _back,
        child: Text(tr('Change the details')),
      ),
    ];
  }

  List<Widget> _success(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final prepared = _prepared!;
    return [
      const SizedBox(height: TastySpacing.stackLg),
      Icon(Icons.check_circle, size: 64, color: Theme.of(context).colorScheme.primary),
      const SizedBox(height: TastySpacing.stackMd),
      Text(
        tr('{amount} sent to {name}', {
          'amount': formatMoney(prepared.transfer.amountCentimes, prepared.transfer.currency),
          'name': prepared.recipient.name ?? tr('this TastyLife customer'),
        }),
        key: const Key('send-success'),
        style: text.titleLarge,
        textAlign: TextAlign.center,
      ),
      const SizedBox(height: TastySpacing.stackSm),
      Text(tr('They have been told.'), textAlign: TextAlign.center, style: text.bodyMedium),
      const SizedBox(height: TastySpacing.sectionGap),
      FilledButton(key: const Key('send-done'), onPressed: () => Navigator.of(context).pop(true), child: Text(tr('Done'))),
    ];
  }
}
