import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app/locale_controller.dart';
import '../../l10n/app_localizations.dart';
import '../agreement/agreement_screen.dart';
import '../earnings/earnings_screen.dart';
import '../payout/payout_account_screen.dart';
import '../session/driver_session.dart';
import '../signup/documents_screen.dart';

/// The menu that slides in from the left of the map (map-first layout).
///
/// Everything that used to sit on the home screen and is not needed while
/// driving: earnings and past deliveries, documents, where pay goes, the
/// driver terms, the language, and signing out. Each opens the same screen
/// as before; only where the way in is has changed.
class DriverMenu extends StatelessWidget {
  const DriverMenu({super.key});

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final locale = context.watch<LocaleController>();
    final profile = session.profile;
    final name = profile?.name ?? '';
    final vehicle = profile?.vehicle;

    void open(Widget screen) {
      final navigator = Navigator.of(context);
      navigator.pop();
      navigator.push(MaterialPageRoute<void>(builder: (_) => screen));
    }

    return Drawer(
      key: const Key('driver-menu'),
      backgroundColor: TastyColors.surfaceContainerLowest,
      child: SafeArea(
        child: ListView(
          padding: const EdgeInsets.symmetric(vertical: 12),
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 8, 20, 16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Semantics(
                    header: true,
                    child: Text(
                      name.isEmpty ? l.welcome : l.hello(name.split(' ').first),
                      style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800, height: 1.2),
                    ),
                  ),
                  if (vehicle != null) ...[
                    const SizedBox(height: 4),
                    Text(
                      [vehicle.label, if ((vehicle.plate ?? '').isNotEmpty) vehicle.plate!].join(' · '),
                      style: const TextStyle(color: TastyColors.onSurfaceVariant),
                    ),
                  ],
                ],
              ),
            ),
            const Divider(height: 1),
            _MenuTile(
              key: const Key('menu-earnings'),
              icon: Icons.account_balance_wallet_outlined,
              title: l.earnings,
              subtitle: l.recentDeliveries,
              onTap: () => open(const EarningsScreen()),
            ),
            _MenuTile(
              key: const Key('menu-documents'),
              icon: Icons.badge_outlined,
              title: l.myDocuments,
              onTap: () => open(const DriverDocumentsScreen()),
            ),
            // Where earnings are paid, masked (G-121).
            if (profile != null)
              _MenuTile(
                key: const Key('payout-link'),
                icon: Icons.account_balance_outlined,
                title: profile.payoutAccount == null ? l.payoutTitle : '${l.payoutInUse} ${profile.payoutAccount}',
                onTap: () => open(const PayoutAccountScreen()),
              ),
            _MenuTile(
              key: const Key('menu-terms'),
              icon: Icons.description_outlined,
              title: l.driverTermsTitle,
              onTap: () => open(const DriverAgreementScreen()),
            ),
            const Divider(height: 24),

            // The three languages, each named in itself. The choice is kept
            // on the phone and sent with every request, so the server's own
            // messages follow it too.
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 4, 20, 4),
              child: Row(
                children: [
                  const Icon(Icons.translate, size: 20, color: TastyColors.onSurfaceVariant),
                  const SizedBox(width: 10),
                  Text(l.language, style: const TextStyle(fontWeight: FontWeight.w700)),
                ],
              ),
            ),
            for (final option in LocaleController.supported)
              ListTile(
                key: Key('language-${option.languageCode}'),
                minTileHeight: 52,
                contentPadding: const EdgeInsets.only(left: 50, right: 20),
                title: Text(LocaleController.nativeName(option)),
                trailing: option == locale.locale ? const Icon(Icons.check, color: TastyColors.brandInk) : null,
                selected: option == locale.locale,
                selectedColor: TastyColors.brandInk,
                onTap: () => locale.choose(option),
              ),
            const Divider(height: 24),
            _MenuTile(
              key: const Key('menu-sign-out'),
              icon: Icons.logout,
              title: l.signOut,
              onTap: session.isBusy
                  ? null
                  : () {
                      Navigator.of(context).pop();
                      session.signOut();
                    },
            ),
          ],
        ),
      ),
    );
  }
}

class _MenuTile extends StatelessWidget {
  const _MenuTile({super.key, required this.icon, required this.title, required this.onTap, this.subtitle});

  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    return ListTile(
      minTileHeight: 60,
      contentPadding: const EdgeInsets.symmetric(horizontal: 20),
      leading: Icon(icon, color: TastyColors.brandInk),
      title: Text(title, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700)),
      subtitle: subtitle == null ? null : Text(subtitle!),
      trailing: const Icon(Icons.chevron_right),
      enabled: onTap != null,
      onTap: onTap,
    );
  }
}
