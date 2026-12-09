import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../features/session/customer_session.dart';
import '../l10n/tr.dart';
import '../services/store_link.dart';

/// "A new version is available" (RM-42): shown above the tab bar when the
/// server recommends a newer version than this one, until the customer taps
/// Later or Update. It never stands in the way of ordering; a version the
/// server no longer serves gets the blocking screen instead.
class UpdateBanner extends StatelessWidget {
  const UpdateBanner({super.key, required this.session});

  final CustomerSession session;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Material(
      key: const Key('update-banner'),
      color: scheme.secondaryContainer,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 4, 8, 4),
        child: Row(
          children: [
            Icon(Icons.system_update, size: 18, color: scheme.onSecondaryContainer),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                tr('A new version of TastyLife is available.'),
                style: text.labelLarge?.copyWith(color: scheme.onSecondaryContainer),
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
    );
  }
}
