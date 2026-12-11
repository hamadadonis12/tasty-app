import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../session/customer_services.dart';
import '../session/customer_session.dart';

/// "Delete my account" (audits G-61, RM-42), behind a clear warning.
///
/// Offered in Account and in Settings. A warning, then a code sent to the
/// account's phone, then DELETE /customer/account; the API removes what
/// identifies the customer (docs/ops/data-protection.md) and the phone drops
/// back to a guest. The server's reason is shown when it refuses, for
/// instance while an order is on its way.
Future<void> confirmDeleteAccount(BuildContext context, {CustomerSession? session}) async {
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Delete your account?')),
      content: Text(tr('This cannot be undone. Your profile, saved addresses and points are removed. Past orders are kept for the restaurant\'s records without your name.')),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Cancel'))),
        FilledButton(
          key: const Key('confirm-delete-account'),
          // The theme's ink for its red, not the orange button's black.
          style: FilledButton.styleFrom(
            backgroundColor: Theme.of(ctx).colorScheme.error,
            foregroundColor: Theme.of(ctx).colorScheme.onError,
          ),
          onPressed: () => Navigator.pop(ctx, true),
          child: Text(tr('Delete my account')),
        ),
      ],
    ),
  );
  if (ok != true || !context.mounted) return;

  final messenger = ScaffoldMessenger.of(context);
  final account = session ?? CustomerServices.instance.session;

  // A code to the account's phone first (audit NF-018): a sign-in alone
  // could erase the account from an unlocked or stolen phone.
  final sent = await account.requestDeletionCode();
  if (!context.mounted) return;
  final sendFailure = sent.failureOrNull;
  if (sendFailure != null) {
    messenger.showSnackBar(SnackBar(content: Text(sendFailure.message)));
    return;
  }

  final code = await showDialog<String>(
    context: context,
    builder: (_) => _DeletionCodeDialog(offered: sent.valueOrNull ?? ''),
  );
  if (code == null || code.isEmpty || !context.mounted) return;

  final failure = await account.deleteAccount(code: code);
  if (!context.mounted) return;

  if (failure != null) {
    messenger.showSnackBar(SnackBar(content: Text(failure.message)));
    return;
  }

  Navigator.of(context).popUntil((route) => route.isFirst);
  messenger.showSnackBar(SnackBar(content: Text(tr('Your account is deleted.'))));
}

/// Asks for the code sent to the phone. It owns its text field's controller,
/// so the field is not left without one while the dialog animates away.
class _DeletionCodeDialog extends StatefulWidget {
  const _DeletionCodeDialog({required this.offered});

  /// The code, when the server hands it back (a simulated SMS); else empty.
  final String offered;

  @override
  State<_DeletionCodeDialog> createState() => _DeletionCodeDialogState();
}

class _DeletionCodeDialogState extends State<_DeletionCodeDialog> {
  late final _code = TextEditingController(text: widget.offered);

  @override
  void dispose() {
    _code.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text(tr('Enter the code we sent')),
      content: TextField(
        key: const Key('delete-account-code'),
        controller: _code,
        keyboardType: TextInputType.number,
        autofillHints: const [AutofillHints.oneTimeCode],
        decoration: InputDecoration(labelText: tr('Code')),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(context), child: Text(tr('Cancel'))),
        FilledButton(
          key: const Key('confirm-delete-code'),
          style: FilledButton.styleFrom(
            backgroundColor: Theme.of(context).colorScheme.error,
            foregroundColor: Theme.of(context).colorScheme.onError,
          ),
          onPressed: () => Navigator.pop(context, _code.text.trim()),
          child: Text(tr('Delete my account')),
        ),
      ],
    );
  }
}
