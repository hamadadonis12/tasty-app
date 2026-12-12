import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../services/trust_safety.dart';

/// "Confirm it is you" (enterprise gaps B4).
///
/// Shown when checkout is refused with STEP_UP_REQUIRED: a risk rule saw
/// something unusual (many orders from this phone in a short time, for
/// instance) and wants a code sent to the account's own phone. True once the
/// code was accepted; the next order then carries the pass. False when the
/// customer gave up or the code could not be sent; the reason is shown.
Future<bool> confirmItIsYou(BuildContext context, TrustSafety trust) async {
  final messenger = ScaffoldMessenger.of(context);
  final sent = await trust.requestStepUpCode();
  if (!context.mounted) return false;

  final sendFailure = sent.failureOrNull;
  if (sendFailure != null) {
    messenger.showSnackBar(SnackBar(content: Text(sendFailure.message)));
    return false;
  }

  final code = sent.valueOrNull;
  final confirmed = await showDialog<bool>(
    context: context,
    barrierDismissible: false,
    builder: (_) => StepUpDialog(trust: trust, sentTo: code?.phone ?? '', offered: code?.code ?? ''),
  );

  return confirmed == true;
}

/// Asks for the code, checks it, and says when it is wrong. Owns its text
/// field's controller, so the field is not left without one while the
/// dialog animates away.
class StepUpDialog extends StatefulWidget {
  const StepUpDialog({super.key, required this.trust, required this.sentTo, this.offered = ''});

  final TrustSafety trust;

  /// The masked number the code went to ("••••4567").
  final String sentTo;

  /// The code, when the server hands it back (a simulated SMS); else empty.
  final String offered;

  @override
  State<StepUpDialog> createState() => _StepUpDialogState();
}

class _StepUpDialogState extends State<StepUpDialog> {
  late final _code = TextEditingController(text: widget.offered);
  bool _checking = false;
  String? _error;

  @override
  void dispose() {
    _code.dispose();
    super.dispose();
  }

  Future<void> _confirm() async {
    final code = _code.text.trim();
    if (code.isEmpty) return;

    setState(() {
      _checking = true;
      _error = null;
    });

    final result = await widget.trust.confirmStepUp(code);
    if (!mounted) return;

    final failure = result.failureOrNull;
    if (failure == null) {
      Navigator.pop(context, true);
      return;
    }

    setState(() {
      _checking = false;
      _error = failure.message;
    });
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text(tr('Confirm it is you')),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr('For your safety, enter the code we sent to {phone} to place this order.', {'phone': widget.sentTo})),
          const SizedBox(height: 12),
          TextField(
            key: const Key('step-up-code'),
            controller: _code,
            keyboardType: TextInputType.number,
            autofillHints: const [AutofillHints.oneTimeCode],
            decoration: InputDecoration(labelText: tr('Code'), errorText: _error),
            onSubmitted: (_) => _confirm(),
          ),
        ],
      ),
      actions: [
        TextButton(
          onPressed: _checking ? null : () => Navigator.pop(context, false),
          child: Text(tr('Cancel')),
        ),
        FilledButton(
          key: const Key('confirm-step-up'),
          onPressed: _checking ? null : _confirm,
          child: Text(tr('Confirm and place order')),
        ),
      ],
    );
  }
}
