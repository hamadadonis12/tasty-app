import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../features/session/customer_session.dart';
import '../l10n/tr.dart';
import '../services/store_link.dart';

/// "A new version is available" (RM-42): a small card at the top of Home
/// when the server recommends a newer version than this one, until the
/// customer taps Later or Update (UI audit H1: it used to be a bar over every
/// tab, covering the list). It never stands in the way of ordering; a version the
/// server no longer serves gets the blocking screen instead.
class UpdateBanner extends StatelessWidget {
  const UpdateBanner({super.key, required this.session});

  final CustomerSession session;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Padding(
      padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackSm),
      child: Material(
        key: const Key('update-banner'),
        color: scheme.surfaceContainerHigh,
        borderRadius: TastyRadii.cardRadius,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 2, 4, 2),
          child: Row(
            children: [
              Icon(Icons.system_update, size: 18, color: scheme.onSurfaceVariant),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  tr('A new version of TastyLife is available.'),
                  style: text.bodySmall?.copyWith(color: scheme.onSurface),
                ),
              ),
              TextButton(
                key: const Key('update-later'),
                onPressed: session.dismissUpdatePrompt,
                child: Text(tr('Later')),
              ),
              if (StoreLink.available)
                TextButton(
                  key: const Key('update-now'),
                  onPressed: () {
                    StoreLink.open();
                    session.dismissUpdatePrompt();
                  },
                  child: Text(tr('Update')),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
