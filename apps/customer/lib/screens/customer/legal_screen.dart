import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import '../../api/app_version.dart';
import '../../l10n/tr.dart';
import '../../legal/privacy_policy.dart';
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
          // One date for the terms and the privacy policy (TL-025).
          Text(
            tr(PrivacyPolicy.updated),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          // The full policy has its own page (RM-42); a summary here would be
          // a second version to keep in step.
          Container(
            margin: const EdgeInsets.only(bottom: TastySpacing.stackMd),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.cardRadius,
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
          Padding(
            padding: const EdgeInsets.only(bottom: TastySpacing.stackSm, top: TastySpacing.stackSm),
            child: Text(tr('Terms of Service'), style: text.titleMedium),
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

  /// The terms, section by section (TL-031, TL-049). Every sentence is true
  /// of the app and the API today: cash is always accepted, mobile money only
  /// where checkout offers it, and cancelling follows the order's own rules.
  static List<(String, String)> get _sections => [
    (
      tr('About these terms'),
      tr('These terms apply when you use the TastyLife app to order food in Kinshasa. TastyLife is a marketplace: independent restaurants prepare the food, and TastyLife drivers deliver it. By creating an account or placing an order you accept these terms and the privacy policy.'),
    ),
    (
      tr('Your account'),
      tr('You sign in with your mobile number and a code we send by SMS. Keep your phone and the codes to yourself: anything done from your account is treated as done by you. You can correct your details, download your data or delete your account at any time from Account.'),
    ),
    (
      tr('Orders and prices'),
      tr('Before you confirm, checkout shows the dishes, the delivery fee, any other fee and the total. The restaurant may refuse an order or take off a dish it cannot make; you are then told in the app and you do not pay for what was taken off. Orders are for personal use.'),
    ),
    (
      tr('Payments and refunds'),
      tr('Checkout shows the ways to pay that work for your order. You can always pay in cash: to the driver when your order arrives, or at the counter when you collect it. Where mobile money (M-Pesa, Orange Money, Airtel Money) is offered at checkout, your order goes to the restaurant once it is paid. If an order is cancelled before it reaches you, you do not pay for it: a mobile-money payment is refunded automatically to the number that paid, and points you used are given back. How long a refund takes depends on your operator; if it has not arrived after 7 days, contact us from Help & Support with your order reference.'),
    ),
    (
      tr('Cancelling an order'),
      tr('You can cancel from the order page until the restaurant accepts your order. An order for later can be cancelled until it is sent to the restaurant. After that the food is being made for you: ask for help on the order and our support team will look at it.'),
    ),
    (
      tr('Delivery and pick-up'),
      tr('Delivery times are estimates. Follow your order live in the app. When the driver arrives, give them the handover code shown in the app. If you choose pick-up, collect your order at the restaurant and show your order reference at the counter.'),
    ),
    (
      tr('Problems with an order'),
      tr('If something is missing, wrong or late, tell us from Help & Support. Choose the order, describe the problem and keep the request reference: our team answers in the app. We review every request and, where we agree something went wrong, we put it right.'),
    ),
    (
      tr('Courier and restaurant conduct'),
      tr('Drivers and restaurants follow our standards for hygiene, safety and respectful conduct. Report any concern from Help & Support and our Kinshasa operations team will follow up.'),
    ),
    (
      tr('Your conduct'),
      tr('Be respectful to drivers, restaurant staff and our team. Do not place orders you do not intend to receive or pay for, and do not misuse codes, points or referrals. We may suspend an account that does.'),
    ),
    (
      tr('Changes to these terms'),
      tr('When these terms change, the new version is shown here with a new date at the top. Using the app after that means you accept the new version.'),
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
        borderRadius: TastyRadii.cardRadius,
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
