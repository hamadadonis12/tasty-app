import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../api/api_error.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';
import '../checkout/idempotency_key.dart';
import 'wallet_controller.dart';
import 'wallet_models.dart';
import 'wallet_ui.dart';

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

  String _initials(String? name) {
    final parts = (name ?? '').trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty).toList();
    if (parts.isEmpty) return '•';
    return (parts.first[0] + (parts.length > 1 ? parts[1][0] : '')).toUpperCase();
  }

  @override
  Widget build(BuildContext context) {
    final busyLabel = tr('Please wait…');
    return PopScope(
      canPop: _step != _Step.confirm || _busy,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop && _step == _Step.confirm) _back();
      },
      child: switch (_step) {
        _Step.details => WalletPage(
            title: tr('Send money'),
            bottom: WalletMainButton(key: const Key('send-continue'), label: _busy ? busyLabel : tr('Continue'), onPressed: _busy ? null : _continue),
            children: _details(context),
          ),
        _Step.confirm => WalletPage(
            title: tr('Confirm'),
            bottom: WalletMainButton(
              key: const Key('send-confirm'),
              label: _busy ? busyLabel : tr('Send {amount}', {'amount': formatMoney(_prepared!.transfer.amountCentimes, _prepared!.transfer.currency)}),
              onPressed: _busy ? null : _confirm,
            ),
            children: _confirmation(context),
          ),
        _Step.done => WalletPage(
            title: tr('Send money'),
            bottom: WalletMainButton(key: const Key('send-done'), label: tr('Done'), onPressed: () => Navigator.of(context).pop(true)),
            children: _success(context),
          ),
      },
    );
  }

  Widget? _errorText(BuildContext context) => _error == null
      ? null
      : Padding(
          padding: const EdgeInsets.only(top: TastySpacing.stackMd),
          child: Text(_error!, key: const Key('send-error'), style: TextStyle(color: Theme.of(context).colorScheme.error)),
        );

  List<Widget> _details(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return [
      WalletSectionTitle(tr('To')),
      TextField(
        key: const Key('send-phone'),
        controller: _phone,
        enabled: !_busy,
        keyboardType: TextInputType.phone,
        decoration: walletInput(context, hint: tr('Their phone number'), prefixIcon: const Icon(Icons.person_search_outlined)),
      ),
      const SizedBox(height: 6),
      Text(tr('Only people with a TastyLife account. You see their name before anything is sent.'), style: TextStyle(fontSize: 12.5, color: scheme.onSurfaceVariant)),
      const SizedBox(height: 14),
      WalletBigAmount(
        caption: Text(
          tr('From your balance of {amount}', {'amount': formatMoney(_summary.balanceCentimes, _summary.currency)}),
          key: const Key('send-available'),
        ),
        child: SizedBox(
          width: 230,
          child: TextField(
            key: const Key('send-amount'),
            controller: _amount,
            enabled: !_busy,
            keyboardType: TextInputType.number,
            textAlign: TextAlign.right,
            style: WalletBigAmount.numberStyle(context),
            decoration: InputDecoration(
              border: InputBorder.none,
              isCollapsed: true,
              hintText: '0',
              hintStyle: WalletBigAmount.numberStyle(context).copyWith(color: scheme.outlineVariant),
              semanticCounterText: tr('Amount (FC)'),
            ),
          ),
        ),
      ),
      const SizedBox(height: 18),
      Text(tr('Note (optional)'), style: TextStyle(fontSize: 13, color: scheme.onSurfaceVariant)),
      const SizedBox(height: 6),
      TextField(
        key: const Key('send-note'),
        controller: _note,
        enabled: !_busy,
        maxLength: 140,
        decoration: walletInput(context, hint: tr('Lunch, thanks!')),
      ),
      ?_errorText(context),
      const SizedBox(height: 14),
      WalletNote(tr('We text you a code to confirm. Money sent to the right person can\'t be taken back, so check the name.'), icon: Icons.shield_outlined),
    ];
  }

  List<Widget> _confirmation(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final prepared = _prepared!;
    final who = prepared.recipient.name ?? tr('this TastyLife customer');
    return [
      Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: scheme.surfaceContainerHigh),
        ),
        child: Row(
          children: [
            Container(
              width: 46,
              height: 46,
              alignment: Alignment.center,
              decoration: const BoxDecoration(color: Color(0xFF1D1915), shape: BoxShape.circle),
              child: Text(_initials(prepared.recipient.name), style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w700, color: TastyColors.primary)),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr('Send {amount} to {name}?', {'amount': formatMoney(prepared.transfer.amountCentimes, prepared.transfer.currency), 'name': who}),
                    key: const Key('send-confirm-title'),
                    style: TextStyle(fontSize: 15, fontWeight: FontWeight.w600, color: scheme.onSurface),
                  ),
                  Text(prepared.recipient.phone, key: const Key('send-recipient-phone'), style: TextStyle(fontSize: 12.5, color: scheme.onSurfaceVariant)),
                  if (prepared.transfer.note != null) Text('“${prepared.transfer.note}”', style: TextStyle(fontSize: 12.5, color: scheme.onSurfaceVariant)),
                ],
              ),
            ),
          ],
        ),
      ),
      const SizedBox(height: 10),
      Text(tr('Check the name. Money sent to the wrong person can only be returned by TastyLife support.'), style: TextStyle(fontSize: 12.5, color: scheme.onSurfaceVariant)),
      const SizedBox(height: 26),
      Text(tr('Enter the code we texted you'), style: TextStyle(fontFamily: TastyTypography.displayFontFamily, fontSize: 18, fontWeight: FontWeight.w600, color: scheme.onSurface)),
      const SizedBox(height: 4),
      Text(tr('We sent a code to {phone}. Type it to send the money.', {'phone': prepared.codeSentTo}), style: TextStyle(fontSize: 13, color: scheme.onSurfaceVariant)),
      const SizedBox(height: 14),
      TextField(
        key: const Key('send-code'),
        controller: _code,
        enabled: !_busy,
        keyboardType: TextInputType.number,
        textAlign: TextAlign.center,
        maxLength: 6,
        style: const TextStyle(fontFamily: TastyTypography.displayFontFamily, fontSize: 28, fontWeight: FontWeight.w600, letterSpacing: 14, fontFeatures: [FontFeature.tabularFigures()]),
        decoration: walletInput(context, hint: '••••••').copyWith(counterText: '', semanticCounterText: tr('Code')),
      ),
      ?_errorText(context),
      const SizedBox(height: 8),
      Center(
        child: TextButton(
          key: const Key('send-back'),
          onPressed: _busy ? null : _back,
          child: Text(tr('Change the details')),
        ),
      ),
    ];
  }

  List<Widget> _success(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final prepared = _prepared!;
    return [
      const SizedBox(height: 48),
      Center(
        child: Container(
          width: 96,
          height: 96,
          decoration: BoxDecoration(color: TastyColors.primary.withValues(alpha: 0.16), shape: BoxShape.circle),
          alignment: Alignment.center,
          child: Container(
            width: 64,
            height: 64,
            decoration: const BoxDecoration(color: TastyColors.primary, shape: BoxShape.circle),
            child: const Icon(Icons.check_rounded, size: 34, color: TastyColors.onPrimary),
          ),
        ),
      ),
      const SizedBox(height: 22),
      Text(
        tr('{amount} sent to {name}', {
          'amount': formatMoney(prepared.transfer.amountCentimes, prepared.transfer.currency),
          'name': prepared.recipient.name ?? tr('this TastyLife customer'),
        }),
        key: const Key('send-success'),
        textAlign: TextAlign.center,
        style: TextStyle(fontFamily: TastyTypography.displayFontFamily, fontSize: 24, fontWeight: FontWeight.w600, letterSpacing: -0.4, color: scheme.onSurface),
      ),
      const SizedBox(height: 8),
      Text(tr('They have been told.'), textAlign: TextAlign.center, style: TextStyle(fontSize: 14, color: scheme.onSurfaceVariant)),
      const SizedBox(height: 14),
      Center(
        child: Text.rich(
          TextSpan(children: [
            TextSpan(text: tr('New balance ')),
            TextSpan(text: formatMoney(widget.controller.balance, _summary.currency), style: TextStyle(fontWeight: FontWeight.w700, color: scheme.onSurface)),
          ]),
          style: TextStyle(fontSize: 13, color: scheme.onSurfaceVariant),
        ),
      ),
    ];
  }
}
