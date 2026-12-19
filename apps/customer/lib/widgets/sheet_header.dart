import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../l10n/tr.dart';

/// The top of every bottom sheet (design benchmark, Dec 2026): the title on
/// the left and a round close button on the right, under the theme's handle.
/// The sheet's main action stays pinned at its bottom.
class SheetHeader extends StatelessWidget {
  const SheetHeader({super.key, required this.title, this.titleKey, this.onClose});

  final String title;
  final Key? titleKey;

  /// Defaults to closing the sheet with no result.
  final VoidCallback? onClose;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Row(
      children: [
        Expanded(child: Text(title, key: titleKey, style: text.titleLarge)),
        const SizedBox(width: 12),
        Semantics(
          button: true,
          label: tr('Close'),
          excludeSemantics: true,
          child: Material(
            color: scheme.surfaceContainerHigh,
            shape: const CircleBorder(),
            child: InkWell(
              key: const Key('sheet-close'),
              customBorder: const CircleBorder(),
              onTap: onClose ?? () => Navigator.of(context).maybePop(),
              child: SizedBox.square(
                dimension: 36,
                child: Icon(Icons.close_rounded, size: 20, color: scheme.onSurface),
              ),
            ),
          ),
        ),
      ],
    );
  }
}
