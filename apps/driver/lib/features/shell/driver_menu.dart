import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../app/app_version.dart';
import '../../app/locale_controller.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../agreement/agreement_screen.dart';
import '../earnings/earnings_screen.dart';
import '../inbox/inbox_screen.dart';
import '../payout/payout_account_screen.dart';
import '../privacy/driver_privacy_screen.dart';
import '../session/driver_session.dart';
import '../signup/documents_screen.dart';

/// The menu that slides in from the left of the map (map-first layout).
///
/// At the top, the driver: photo (or initials), name, rating and vehicle,
/// as in the leading rider apps. Then everything not needed while driving, one row each with
/// its icon: earnings, documents, where pay goes, the driver terms, the
/// language (one row that opens a picker), help, and signing out. The app's
/// version sits at the bottom, for when operations ask for it.
///
/// The rating shows when the server sends it (`rating` on the profile).
class DriverMenu extends StatelessWidget {
  const DriverMenu({super.key});

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final locale = context.watch<LocaleController>();
    final profile = session.profile;
    final company = profile?.company;
    final name = profile?.name ?? '';
    final vehicle = profile?.vehicle;
    final rating = profile?.rating;
    final english = Localizations.localeOf(context).languageCode == 'en';

    void open(Widget screen) {
      final navigator = Navigator.of(context);
      navigator.pop();
      navigator.push(MaterialPageRoute<void>(builder: (_) => screen));
    }

    return Drawer(
      key: const Key('driver-menu'),
      backgroundColor: TastyColors.surfaceContainerLowest,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // The driver.
          Container(
            key: const Key('menu-header'),
            color: TastyColors.brandOrangeTint,
            padding: EdgeInsets.fromLTRB(20, MediaQuery.paddingOf(context).top + 20, 20, 20),
            child: Row(
              children: [
                DriverAvatar(name: name, size: 64, photoUrl: profile?.photoUrl),
                const SizedBox(width: 14),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Semantics(
                        header: true,
                        child: Text(
                          name.isEmpty ? l.welcome : name,
                          style: const TextStyle(
                            fontSize: 20,
                            fontWeight: FontWeight.w900,
                            height: 1.2,
                            color: TastyColors.brandInk,
                          ),
                        ),
                      ),
                      if (rating != null) ...[
                        const SizedBox(height: 4),
                        Row(
                          key: const Key('menu-rating'),
                          children: [
                            const Icon(Icons.star_rounded, size: 18, color: TastyColors.brandOrangeDeep),
                            const SizedBox(width: 4),
                            Expanded(
                              child: Text(
                                rating.average == null
                                    ? l.ratingNone
                                    : '${rating.average!.toStringAsFixed(1).replaceAll('.', english ? '.' : ',')}'
                                          ' · ${l.ratingFrom(rating.count)}',
                                style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 14, color: TastyColors.brandInk),
                              ),
                            ),
                          ],
                        ),
                      ],
                      if (vehicle != null) ...[
                        const SizedBox(height: 4),
                        Row(
                          children: [
                            Icon(_vehicleIcon(vehicle.type), size: 18, color: TastyColors.onSurfaceVariant),
                            const SizedBox(width: 6),
                            Expanded(
                              child: Text(
                                [vehicle.label, if ((vehicle.plate ?? '').isNotEmpty) vehicle.plate!].join(' · '),
                                style: const TextStyle(color: TastyColors.onSurfaceVariant, fontSize: 14),
                              ),
                            ),
                          ],
                        ),
                      ],
                    ],
                  ),
                ),
              ],
            ),
          ),
          Expanded(
            child: ListView(
              padding: const EdgeInsets.symmetric(vertical: 8),
              children: [
                // Messages from the delivery company and TastyLife (logistics portal redesign).
                _MenuTile(
                  key: const Key('menu-inbox'),
                  icon: Icons.mail_outline,
                  title: l.inboxTitle,
                  subtitle: session.unreadNotices > 0 ? l.inboxUnread(session.unreadNotices.toString()) : null,
                  warning: session.unreadNotices > 0,
                  onTap: () => open(const InboxScreen()),
                ),
                // The company the driver works for, with its number.
                if (company != null)
                  _MenuTile(
                    key: const Key('menu-company'),
                    icon: Icons.business_outlined,
                    title: company.name,
                    subtitle: company.paused ? l.companyPausedShort : (company.phone == null ? l.companyYourCompany : l.companyCall(company.phone ?? '')),
                    warning: company.paused,
                    chevron: company.phone != null,
                    onTap: company.phone == null ? null : () => callNumber(context, company.phone ?? ''),
                  ),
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
                  // Something to renew (G-121): said here too, in warning
                  // colour, so it is seen without opening the screen.
                  subtitle: (profile?.needsDocumentRenewal ?? false) ? l.documentsRenew : null,
                  warning: profile?.needsDocumentRenewal ?? false,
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
                // What the driver agrees to (close-out A6).
                _MenuTile(
                  key: const Key('menu-privacy'),
                  icon: Icons.verified_user_outlined,
                  title: l.privacyTitle,
                  onTap: () => open(const DriverPrivacyScreen()),
                ),
                _MenuTile(
                  key: const Key('menu-terms'),
                  icon: Icons.description_outlined,
                  title: l.driverTermsTitle,
                  onTap: () => open(const DriverAgreementScreen()),
                ),
                // One row, the language in use under it; the three choices
                // open in a sheet.
                _MenuTile(
                  key: const Key('menu-language'),
                  icon: Icons.translate,
                  title: l.language,
                  subtitle: LocaleController.nativeName(locale.locale),
                  onTap: () => showLanguagePicker(context),
                ),
                _MenuTile(
                  key: const Key('menu-help'),
                  icon: Icons.support_agent,
                  title: l.helpAndSupport,
                  subtitle: l.helpAndSupportSubtitle,
                  onTap: () => _showSupport(context),
                ),
                const Divider(height: 24, indent: 20, endIndent: 20),
                _MenuTile(
                  key: const Key('menu-sign-out'),
                  icon: Icons.logout,
                  title: l.signOut,
                  chevron: false,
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
          SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(20, 8, 20, 12),
              child: Text(
                l.appVersionLabel(appVersion),
                key: const Key('menu-version'),
                style: const TextStyle(fontSize: 12, color: TastyColors.brandMute),
              ),
            ),
          ),
        ],
      ),
    );
  }

  static IconData _vehicleIcon(String type) => switch (type) {
    'bicycle' => Icons.pedal_bike,
    'car' => Icons.directions_car_outlined,
    _ => Icons.two_wheeler,
  };

  Future<void> _showSupport(BuildContext context) {
    final l = AppLocalizations.of(context);

    return showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      backgroundColor: TastyColors.surfaceContainerLowest,
      builder: (sheetContext) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 0, DriverMetrics.pagePadding, 20),
          child: Column(
            key: const Key('support-sheet'),
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(l.helpAndSupport, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900)),
              const SizedBox(height: 6),
              Text(l.supportSheetBody, style: const TextStyle(color: TastyColors.onSurfaceVariant, height: 1.4)),
              const SizedBox(height: 16),
              DriverPrimaryAction(
                key: const Key('menu-call-operations'),
                label: l.callOperations,
                icon: Icons.call,
                large: true,
                onPressed: () => callNumber(sheetContext, supportPhone),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// The three languages, each named in itself. The choice is kept on the
/// phone and sent with every request, so the server's own messages follow
/// it too.
Future<void> showLanguagePicker(BuildContext context) {
  final l = AppLocalizations.of(context);
  final locale = context.read<LocaleController>();

  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: true,
    backgroundColor: TastyColors.surfaceContainerLowest,
    builder: (sheetContext) => SafeArea(
      child: Column(
        key: const Key('language-picker'),
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 0, DriverMetrics.pagePadding, 8),
            child: Text(l.languageChoose, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900)),
          ),
          for (final option in LocaleController.supported)
            ListTile(
              key: Key('language-${option.languageCode}'),
              minTileHeight: 56,
              contentPadding: const EdgeInsets.symmetric(horizontal: DriverMetrics.pagePadding),
              title: Text(
                LocaleController.nativeName(option),
                style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w700),
              ),
              trailing: option == locale.locale
                  ? const Icon(Icons.check_circle, color: TastyColors.brandOrangeDeep)
                  : const Icon(Icons.circle_outlined, color: TastyColors.brandMuteSoft),
              selected: option == locale.locale,
              selectedColor: TastyColors.brandInk,
              onTap: () {
                locale.choose(option);
                Navigator.of(sheetContext).pop();
              },
            ),
          const SizedBox(height: 8),
        ],
      ),
    ),
  );
}

class _MenuTile extends StatelessWidget {
  const _MenuTile({
    super.key,
    required this.icon,
    required this.title,
    required this.onTap,
    this.subtitle,
    this.warning = false,
    this.chevron = true,
  });

  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback? onTap;
  final bool warning;
  final bool chevron;

  @override
  Widget build(BuildContext context) {
    return ListTile(
      minTileHeight: 64,
      contentPadding: const EdgeInsets.symmetric(horizontal: 20),
      leading: Container(
        width: 40,
        height: 40,
        decoration: BoxDecoration(
          color: warning ? TastyColors.warningContainer : TastyColors.brandOrangeSoft,
          shape: BoxShape.circle,
        ),
        child: Icon(icon, size: 21, color: warning ? TastyColors.onWarningContainer : TastyColors.brandInk),
      ),
      title: Text(title, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800, color: TastyColors.brandInk)),
      subtitle: subtitle == null
          ? null
          : Text(
              subtitle!,
              style: TextStyle(color: warning ? TastyColors.warning : TastyColors.onSurfaceVariant),
            ),
      trailing: chevron ? const Icon(Icons.chevron_right, color: TastyColors.brandMute) : null,
      enabled: onTap != null,
      onTap: onTap,
    );
  }
}
