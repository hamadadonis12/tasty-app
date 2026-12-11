import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import '../../api/app_version.dart';
import '../../l10n/tr.dart';
import 'privacy_policy_screen.dart';

/// `legal` — Terms of Service, the privacy policy and licenses. Real, scrollable
/// content (no "coming soon"), grouped into expandable sections.
class LegalScreen extends StatelessWidget {
  const LegalScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(leading: const BackButton(), title: Text(tr('Legal'))),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text('TastyLife · Kinshasa', style: text.titleMedium),
          const SizedBox(height: 4),
          Text(
            tr('Effective 2 December 2026 · Version 2026-12'),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          // The full policy has its own page (RM-42); a summary here would be
          // a second version to keep in step.
          Container(
            margin: const EdgeInsets.only(bottom: TastySpacing.stackMd),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.lgRadius,
              boxShadow: TastyShadows.ambient,
            ),
            clipBehavior: Clip.antiAlias,
            // The tile's ink needs a Material above the card's colour.
            child: Material(
              type: MaterialType.transparency,
              child: ListTile(
                key: const Key('legal-privacy-policy'),
                title: Text(tr('Privacy policy'), style: text.titleSmall),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => const PrivacyPolicyScreen()),
                ),
              ),
            ),
          ),
          ..._sections.map((s) => _LegalSection(title: s.$1, body: s.$2)),
          const SizedBox(height: TastySpacing.stackLg),
          Center(
            child: TextButton.icon(
              onPressed: () => showLicensePage(
                context: context,
                applicationName: 'TastyLife',
                // The real version (audit CA-34), not a made-up 2.4.0.
                applicationVersion: AppVersion.label,
              ),
              icon: const Icon(Icons.description_outlined),
              label: Text(tr('Open-source licenses')),
            ),
          ),
        ],
      ),
    );
  }

  static List<(String, String)> get _sections => [
    (
      tr('Terms of Service'),
      tr('By using TastyLife you agree to order food through our marketplace for personal use. Orders are prepared by independent restaurants and delivered by TastyLife drivers. The price, the delivery fee and the total are shown before you confirm.'),
    ),
    (
      tr('Payments & Refunds'),
      tr('Today you pay the driver in cash when your order arrives; the driver is shown the amount to collect. Mobile money (M-Pesa, Orange Money, Airtel Money) will be offered in the app when it is available. If an order is cancelled before it reaches you, you do not pay for it. Problems with an order are reviewed by our support team.'),
    ),
    (
      tr('Courier & Restaurant Conduct'),
      tr('Drivers and restaurants follow our standards for hygiene, safety and respectful conduct. Report any concern by phone or email from Help & Support and our Kinshasa operations team will follow up.'),
    ),
  ];
}

class _LegalSection extends StatelessWidget {
  const _LegalSection({required this.title, required this.body});
  final String title;
  final String body;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      margin: const EdgeInsets.only(bottom: TastySpacing.stackMd),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.lgRadius,
        boxShadow: TastyShadows.ambient,
      ),
      child: Theme(
        data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
        child: ExpansionTile(
          shape: const Border(),
          tilePadding: const EdgeInsets.symmetric(horizontal: 16),
          childrenPadding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
          title: Text(title, style: text.titleSmall),
          children: [
            Align(
              alignment: Alignment.centerLeft,
              child: Text(body, style: text.bodyMedium?.copyWith(height: 1.5)),
            ),
          ],
        ),
      ),
    );
  }
}
