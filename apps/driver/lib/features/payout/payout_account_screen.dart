import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// Where the driver is paid (tracker G-121).
///
/// Shows the account in use, masked, and any change waiting. A new account
/// is checked by TastyLife and used no sooner than 24 hours after the change,
/// so a lost or stolen phone cannot send a week's pay elsewhere overnight;
/// until then the current account keeps being used. The full number never
/// comes back from the server.
class PayoutAccountScreen extends StatefulWidget {
  const PayoutAccountScreen({super.key});

  @override
  State<PayoutAccountScreen> createState() => _PayoutAccountScreenState();
}

class _PayoutAccountScreenState extends State<PayoutAccountScreen> {
  PayoutAccountSummary _summary = const PayoutAccountSummary();
  bool _loading = true;
  bool _sending = false;
  bool _editing = false;
  String? _error;
  String? _notice;

  String _method = 'mobile_money';
  String? _network;
  final _phone = TextEditingController();
  final _bankName = TextEditingController();
  final _accountNumber = TextEditingController();
  final _holder = TextEditingController();

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _phone.dispose();
    _bankName.dispose();
    _accountNumber.dispose();
    _holder.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final result = await context.read<DriverSession>().payoutAccount();
    if (!mounted) return;
    setState(() {
      _loading = false;
      _summary = result.valueOrNull ?? _summary;
      _error = result.failureOrNull?.message;
      _network ??= _summary.networks.isEmpty ? null : _summary.networks.first.code;
    });
  }

  PayoutAccountInput? _input() {
    final holder = _holder.text.trim();
    if (holder.isEmpty) return null;

    if (_method == 'mobile_money') {
      final network = _network;
      final phone = _phone.text.trim();
      if (network == null || phone.isEmpty) return null;
      return PayoutAccountInput.mobileMoney(network: network, phone: phone, holderName: holder);
    }

    final bank = _bankName.text.trim();
    final number = _accountNumber.text.trim();
    if (bank.isEmpty || number.isEmpty) return null;
    return PayoutAccountInput.bank(bankName: bank, accountNumber: number, holderName: holder);
  }

  Future<void> _submit() async {
    final l = AppLocalizations.of(context);
    final input = _input();
    if (input == null) {
      setState(() => _error = l.payoutFillAll);
      return;
    }

    setState(() {
      _sending = true;
      _error = null;
      _notice = null;
    });

    final result = await context.read<DriverSession>().submitPayoutAccount(input);
    if (!mounted) return;

    setState(() {
      _sending = false;
      result.fold((summary) {
        _summary = summary;
        _editing = false;
        _notice = l.payoutSent;
        _phone.clear();
        _accountNumber.clear();
      }, (failure) {
        _error = failure.message;
      });
    });
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(title: Text(l.payoutTitle), backgroundColor: TastyColors.paper),
      body: SafeArea(
        child: _loading
            ? const Center(child: CircularProgressIndicator())
            : ListView(
                padding: const EdgeInsets.all(DriverMetrics.pagePadding),
                children: [
                  Text(l.payoutIntro(_summary.holdHours), style: const TextStyle(height: 1.4)),
                  const SizedBox(height: 16),
                  if (_error != null) ...[
                    DriverBanner(message: _error!, tone: BannerTone.error),
                    const SizedBox(height: 12),
                  ],
                  if (_notice != null) ...[
                    DriverBanner(message: _notice!, key: const Key('payout-sent')),
                    const SizedBox(height: 12),
                  ],
                  _current(l),
                  const SizedBox(height: 16),
                  if (_editing) _form(l) else
                    DriverPrimaryAction(
                      key: const Key('payout-change'),
                      label: l.payoutChange,
                      icon: Icons.edit_outlined,
                      onPressed: () => setState(() {
                        _editing = true;
                        _notice = null;
                      }),
                    ),
                ],
              ),
      ),
    );
  }

  Widget _current(AppLocalizations l) {
    final inUse = _summary.inUse;
    final waiting = _summary.waiting;
    final rejected = _summary.rejected;

    return Card(
      key: const Key('payout-current'),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(l.payoutInUse, style: const TextStyle(color: TastyColors.brandMute)),
            const SizedBox(height: 4),
            Text(
              inUse?.label ?? l.payoutNone,
              key: const Key('payout-in-use'),
              style: TextStyle(fontSize: inUse == null ? 14 : 18, fontWeight: FontWeight.w700),
            ),
            if (waiting != null) ...[
              const SizedBox(height: 8),
              Text(
                waiting.state == 'verified_waiting' && waiting.usableFrom != null
                    ? l.payoutWaitingHold(waiting.label, _date(waiting.usableFrom!))
                    : l.payoutWaitingCheck(waiting.label),
                key: const Key('payout-waiting'),
              ),
            ],
            if (rejected != null) ...[
              const SizedBox(height: 8),
              Text(
                l.payoutRejected(rejected.label, rejected.reason ?? ''),
                key: const Key('payout-rejected'),
                style: const TextStyle(color: TastyColors.error),
              ),
            ],
          ],
        ),
      ),
    );
  }

  Widget _form(AppLocalizations l) {
    return Column(
      key: const Key('payout-form'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Wrap(
          spacing: 8,
          children: [
            ChoiceChip(
              key: const Key('payout-method-mobile'),
              label: Text(l.payoutMobileMoney),
              selected: _method == 'mobile_money',
              onSelected: (_) => setState(() => _method = 'mobile_money'),
            ),
            ChoiceChip(
              key: const Key('payout-method-bank'),
              label: Text(l.payoutBank),
              selected: _method == 'bank',
              onSelected: (_) => setState(() => _method = 'bank'),
            ),
          ],
        ),
        const SizedBox(height: 12),
        if (_method == 'mobile_money') ...[
          Text(l.payoutNetwork, style: const TextStyle(color: TastyColors.brandMute)),
          Wrap(
            spacing: 8,
            children: [
              for (final network in _summary.networks)
                ChoiceChip(
                  key: Key('payout-network-${network.code}'),
                  label: Text(network.name),
                  selected: _network == network.code,
                  onSelected: (_) => setState(() => _network = network.code),
                ),
            ],
          ),
          const SizedBox(height: 8),
          TextField(
            key: const Key('payout-phone'),
            controller: _phone,
            keyboardType: TextInputType.phone,
            decoration: InputDecoration(labelText: l.payoutPhone),
          ),
        ] else ...[
          TextField(
            key: const Key('payout-bank-name'),
            controller: _bankName,
            decoration: InputDecoration(labelText: l.payoutBankName),
          ),
          const SizedBox(height: 8),
          TextField(
            key: const Key('payout-account-number'),
            controller: _accountNumber,
            decoration: InputDecoration(labelText: l.payoutAccountNumber),
          ),
        ],
        const SizedBox(height: 8),
        TextField(
          key: const Key('payout-holder'),
          controller: _holder,
          textCapitalization: TextCapitalization.words,
          decoration: InputDecoration(labelText: l.payoutHolderName),
        ),
        const SizedBox(height: 16),
        DriverPrimaryAction(
          key: const Key('payout-save'),
          label: l.payoutSave,
          busy: _sending,
          onPressed: _submit,
        ),
      ],
    );
  }
}

String _date(DateTime at) {
  final local = at.toLocal();
  String two(int n) => n.toString().padLeft(2, '0');
  return '${two(local.day)}/${two(local.month)} ${two(local.hour)}:${two(local.minute)}';
}
