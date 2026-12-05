import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../legal/privacy_policy.dart';

/// `privacy_policy` - the whole policy, every section open (RM-42).
///
/// Reachable from Settings, Legal and the sign-up form, before an account
/// exists. The text is selectable so it can be copied into a message.
class PrivacyPolicyScreen extends StatelessWidget {
  const PrivacyPolicyScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(leading: const BackButton(), title: Text(tr('Privacy policy'))),
      body: SelectionArea(
        child: ListView(
          key: const Key('privacy-policy'),
          padding: const EdgeInsets.all(TastySpacing.marginPage),
          children: [
            Text(
              tr(PrivacyPolicy.updated),
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
            for (final (title, body) in PrivacyPolicy.sections) ...[
              const SizedBox(height: TastySpacing.stackLg),
              Text(title, style: text.titleMedium),
              const SizedBox(height: TastySpacing.stackSm),
              Text(body, style: text.bodyMedium?.copyWith(height: 1.5)),
            ],
            const SizedBox(height: TastySpacing.sectionGap),
          ],
        ),
      ),
    );
  }
}
