import 'package:flutter/material.dart';

import '../l10n/tr.dart';

/// "Fries removed · Undo" (plan §3 UndoSnack, B3): one sentence and an Undo
/// button, for 4 seconds, after something the customer may not have meant:
/// a line taken out of the bag, the bag emptied, a favourite removed.
///
/// A newer one replaces the one on screen at once rather than queueing
/// behind it: only the last thing done can be undone, and a queue of old
/// "Undo"s would undo something else than the customer thinks.
class UndoSnack {
  const UndoSnack._();

  /// How long Undo is offered.
  static const duration = Duration(seconds: 4);

  /// Show [message] with Undo, which calls [onUndo]. Nothing happens where
  /// there is no messenger to show it in.
  static void show(
    BuildContext context, {
    required String message,
    required VoidCallback onUndo,
    Key? key,
  }) {
    final messenger = ScaffoldMessenger.maybeOf(context);
    if (messenger == null) return;
    messenger
      ..removeCurrentSnackBar()
      ..showSnackBar(
        SnackBar(
          key: key,
          content: Text(message),
          behavior: SnackBarBehavior.floating,
          duration: duration,
          // A snack bar with an action stays until it is tapped unless told
          // otherwise; Undo is only offered for a moment.
          persist: false,
          action: SnackBarAction(
            key: const Key('undo-snack-action'),
            label: tr('Undo'),
            onPressed: onUndo,
          ),
        ),
      );
  }
}
