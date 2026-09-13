import 'package:flutter/material.dart';

import 'owner_controller.dart';
import 'owner_models.dart';

/// Sticky bulk-action bar shown in selection mode.
///
/// Undo is offered **only** for availability, which is reversible. Anything
/// destructive or financial confirms first and then reports what happened —
/// an undo affordance on an irreversible action is a lie.
class OwnerBulkBar extends StatelessWidget {
  const OwnerBulkBar({super.key, required this.controller});

  final OwnerController controller;

  Future<void> _bulkAvailability(
    BuildContext context,
    Availability next,
  ) async {
    final messenger = ScaffoldMessenger.of(context);
    final count = controller.selection.length;
    final previous = await controller.bulkSetAvailability(next);
    messenger.showSnackBar(
      SnackBar(
        content: Text(
          '$count item${count == 1 ? '' : 's'} set to ${next.shortLabel.toLowerCase()}.',
        ),
        action: SnackBarAction(
          label: 'Undo',
          onPressed: () => controller.restoreAvailability(previous),
        ),
      ),
    );
  }

  Future<void> _removeFromMenu(BuildContext context) async {
    final count = controller.selection.length;
    final messenger = ScaffoldMessenger.of(context);
    // Destructive: confirm up front, report after. No Undo promised.
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('Hide $count item${count == 1 ? '' : 's'} from the menu?'),
        content: const Text(
          'Customers will no longer see them. You can re-enable each item '
          'individually afterwards.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(ctx).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(ctx).pop(true),
            child: const Text('Hide items'),
          ),
        ],
      ),
    );
    if (ok != true) return;
    await controller.bulkSetAvailability(Availability.hidden);
    messenger.showSnackBar(
      SnackBar(content: Text('$count item${count == 1 ? '' : 's'} hidden.')),
    );
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: controller,
      builder: (context, _) {
        if (!controller.selectionMode) return const SizedBox.shrink();
        final scheme = Theme.of(context).colorScheme;
        final n = controller.selection.length;
        final enabled = n > 0 && controller.canWrite;
        return Material(
          key: const Key('owner-bulk-bar'),
          color: scheme.surfaceContainerHighest,
          child: SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(8, 8, 8, 8),
              child: Wrap(
                spacing: 8,
                runSpacing: 8,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  IconButton(
                    onPressed: controller.exitSelection,
                    icon: const Icon(Icons.close),
                    tooltip: 'Cancel selection',
                  ),
                  Text('$n selected'),
                  TextButton(
                    onPressed: controller.selectAll,
                    child: const Text('Select all'),
                  ),
                  FilledButton(
                    onPressed: enabled
                        ? () => _bulkAvailability(
                            context, Availability.available)
                        : null,
                    child: const Text('Mark available'),
                  ),
                  OutlinedButton(
                    onPressed: enabled
                        ? () => _bulkAvailability(
                            context, Availability.outUntilNextOpening)
                        : null,
                    child: const Text('Out of stock'),
                  ),
                  OutlinedButton(
                    onPressed: enabled ? () => _removeFromMenu(context) : null,
                    child: const Text('Hide from menu'),
                  ),
                ],
              ),
            ),
          ),
        );
      },
    );
  }
}
