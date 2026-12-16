import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../features/account/data_export.dart';
import '../../features/account/delete_account_flow.dart';
import '../../features/account/dietary_preferences_screen.dart';
import '../../features/favourites/favourites_screen.dart';
import '../../features/support/support_screens.dart';
import '../../features/auth/auth_gate.dart';
import '../../features/auth/sign_in_invitation.dart';
import '../../features/session/customer_services.dart';
import '../../features/trust/signed_in_devices_screen.dart';
import '../../features/wallet/wallet_screen.dart';
import '../../state/app_state.dart';
import 'appearance_settings_screen.dart';
import 'edit_profile_screen.dart';
import 'help_support_screen.dart';
import 'language_settings_screen.dart';
import 'legal_screen.dart';
import '../../features/rewards/rewards_screen.dart';
import 'notifications_screen.dart';
import '../../features/orders/order_history_screen.dart';
import 'profile_photo_picker.dart';
import 'saved_addresses_screen.dart';
import 'settings_screen.dart';
import '../../widgets/shell_insets.dart';
import '../../l10n/tr.dart';

/// "Download my data" (audit G-128): a readable summary, to share or save
/// as a PDF (TL-042). It used to be raw JSON with internal ids.
Future<void> _exportData(BuildContext context) async {
  final messenger = ScaffoldMessenger.of(context);
  final navigator = Navigator.of(context);
  final result = await CustomerServices.instance.session.exportData();
  if (!context.mounted) return;

  final failure = result.failureOrNull;
  final data = result.valueOrNull;
  if (failure != null || data == null) {
    messenger.showSnackBar(SnackBar(content: Text(failure?.message ?? tr('Something went wrong. Please try again.'))));
    return;
  }

  await navigator.push(
    MaterialPageRoute(builder: (_) => DataExportScreen(summary: DataExportSummary.fromJson(data))),
  );
}

void _confirmLogout(BuildContext context) async {
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Log out?')),
      content: Text(tr('You will need to sign in again to place orders.')),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(ctx, false),
          child: Text(tr('Cancel')),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(ctx, true),
          child: Text(tr('Log out')),
        ),
      ],
    ),
  );
  if (ok == true && context.mounted) {
    // Actually signs out: revokes the token on the server and drops the
    // session to a guest. It used to only show a "(demo)" message, leaving
    // the customer signed in.
    final messenger = ScaffoldMessenger.of(context);
    Navigator.of(context).popUntil((route) => route.isFirst);
    await CustomerServices.instance.session.logout();
    messenger.showSnackBar(
      SnackBar(
        content: Text(tr('You are signed out.')),
        behavior: SnackBarBehavior.floating,
      ),
    );
  }
}

/// `account_profile` — user header (avatar, name, tier), stat strip,
/// settings list grouped (Account / Activity / Preferences / Other).
class AccountProfileScreen extends StatelessWidget {
  const AccountProfileScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      // No back arrow on the Profile tab, where there is nothing to go back
      // to (TL-053); the app bar adds one when this screen is pushed.
      appBar: AppBar(
        title: Text(tr('Account')),
        actions: [
          IconButton(
            icon: const Icon(Icons.settings_outlined),
            onPressed: () => _push(context, const SettingsScreen()),
          ),
          const SizedBox(width: 4),
        ],
      ),
      // The last rows clear the floating tab bar (TL-043) and the live-order
      // card above it (staging QA Q4): it covered Legal and Download my
      // data. ShellBottomInset is the larger of what the shell reports and
      // what it really drew.
      body: ShellInsetBuilder(
        builder: (context, bottom) => ListView(
        key: const Key('account-list'),
        padding: EdgeInsets.fromLTRB(
          TastySpacing.marginPage,
          TastySpacing.marginPage,
          TastySpacing.marginPage,
          TastySpacing.marginPage + bottom + TastySpacing.stackLg,
        ),
        children: [
          // A guest has no profile to show. Saying so, with a way in, beats a
          // card full of blanks where an account would be.
          ListenableBuilder(
            listenable: AppState.instance,
            builder: (ctx, _) => AppState.instance.isAuthenticated
                ? const SizedBox.shrink()
                : Padding(
                    padding: const EdgeInsets.only(bottom: TastySpacing.stackMd),
                    child: SignInInvitation(
                      headline: tr('You are browsing as a guest'),
                      detail: tr('Sign in to save addresses, track orders and collect points on what you order.'),
                      onSignIn: () => showAuthGate(ctx),
                    ),
                  ),
          ),
          // Profile card
          Container(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.xxlRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Column(
              children: [
                InkWell(
                  customBorder: const CircleBorder(),
                  onTap: () => showProfilePhotoPicker(context),
                  child: Stack(
                    children: [
                      const ProfileAvatar(radius: 36),
                      Positioned(
                        right: 0,
                        bottom: 0,
                        child: Container(
                          padding: const EdgeInsets.all(4),
                          decoration: BoxDecoration(
                            color: scheme.primary,
                            shape: BoxShape.circle,
                          ),
                          child: Icon(
                            Icons.edit,
                            color: scheme.onPrimary,
                            size: 12,
                          ),
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 10),
                ListenableBuilder(
                  listenable: AppState.instance,
                  builder: (ctx, _) => Text(
                    AppState.instance.isAuthenticated
                        ? AppState.instance.name
                        : tr('Browsing as a guest'),
                    style: text.titleLarge,
                  ),
                ),
                // The tier from the loyalty API, the same name Rewards and
                // Home show; a guest has none (TL-039).
                ListenableBuilder(
                  listenable: AppState.instance,
                  builder: (ctx, _) {
                    final tier = AppState.instance.memberTier;
                    if (tier == null) return const SizedBox.shrink();
                    return Padding(
                      padding: const EdgeInsets.only(top: 4),
                      child: Container(
                        key: const Key('account-tier'),
                        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                        // A brand-orange wash from the theme: the fixed light
                        // peach was a bright pill on the dark-mode card.
                        decoration: BoxDecoration(
                          color: scheme.primary.withValues(alpha: 0.18),
                          borderRadius: TastyRadii.fullRadius,
                        ),
                        child: Text(
                          tier,
                          style: text.labelSmall?.copyWith(
                            color: scheme.onSurface,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                    );
                  },
                ),
                const _AccountStats(),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          // Rebuilt when the customer signs in or out, so a guest never sees
          // account-only rows (TL-032).
          ListenableBuilder(
            listenable: AppState.instance,
            builder: (context, _) {
              final signedIn = AppState.instance.isAuthenticated;
              return Column(
                children: [
                  _Group(tr('ACCOUNT'), [
                    if (signedIn)
                      _Tile(
                        key: const Key('account-personal-information'),
                        icon: Icons.person_outline,
                        title: tr('Personal information'),
                        onTap: () => _push(context, const EditProfileScreen()),
                      ),
                    // The customer's own saved addresses, counted from the session.
                    // A list first (TL-038), not the map form for one of them.
                    _Tile(
                      key: const Key('account-saved-addresses'),
                      icon: Icons.location_on_outlined,
                      title: tr('Saved addresses'),
                      value: signedIn && AppState.instance.addresses.isNotEmpty ? '${AppState.instance.addresses.length}' : null,
                      onTap: () => _push(context, const SavedAddressesScreen()),
                    ),
                    // The wallet (docs/ops/wallet.md): only for a signed-in
                    // customer, and only while it is switched on.
                    if (signedIn) const _WalletTile(),
                  ]),
                  _Group(tr('ACTIVITY'), [
                    _Tile(
                      icon: Icons.receipt_long_outlined,
                      title: tr('Order history'),
                      onTap: () => _push(context, const CustomerOrderHistoryScreen()),
                    ),
                    // The restaurants hearted, kept with the account or, for a
                    // guest, on this phone (TL-048).
                    _Tile(
                      key: const Key('account-favourites'),
                      icon: Icons.favorite_border,
                      title: tr('Favourites'),
                      onTap: () => _push(context, const FavouritesScreen()),
                    ),
                    _Tile(
                      icon: Icons.workspace_premium_outlined,
                      title: tr('Loyalty & Rewards'),
                      onTap: () => _push(context, const CustomerRewardsScreen()),
                    ),
                  ]),
                  _Group(tr('PREFERENCES'), [
                    _Tile(
                      icon: Icons.language,
                      title: tr('Language'),
                      value: AppState.instance.language.label,
                      onTap: () => _push(context, const LanguageSettingsScreen()),
                    ),
                    _Tile(
                      icon: Icons.dark_mode_outlined,
                      title: tr('Appearance'),
                      value: AppState.instance.themeModeLabel,
                      onTap: () => _push(context, const AppearanceSettingsScreen()),
                    ),
                    // What the customer eats or avoids (TL-005).
                    _Tile(
                      key: const Key('account-dietary'),
                      icon: Icons.eco_outlined,
                      title: tr('Dietary preferences'),
                      onTap: () => _push(context, const DietaryPreferencesScreen()),
                    ),
                    // The inbox, with the switches at its top (TL-055).
                    _Tile(
                      icon: Icons.notifications_outlined,
                      title: tr('Notifications'),
                      onTap: () => _push(context, const NotificationsScreen()),
                    ),
                    // The phones signed in to this account (B4).
                    if (signedIn && CustomerServices.instance.trust != null)
                      _Tile(
                        key: const Key('account-signed-in-devices'),
                        icon: Icons.devices_outlined,
                        title: tr('Signed-in devices'),
                        onTap: () => _push(context, SignedInDevicesScreen(trust: CustomerServices.instance.trust!)),
                      ),
                  ]),
                  _Group(tr('OTHER'), [
                    _Tile(
                      icon: Icons.help_outline,
                      title: tr('Help & support'),
                      onTap: () => _push(context, const HelpSupportScreen()),
                    ),
                    if (signedIn)
                      _Tile(
                        key: const Key('account-my-requests'),
                        icon: Icons.forum_outlined,
                        title: tr('My requests'),
                        onTap: () => _push(context, const SupportRequestsScreen()),
                      ),
                    _Tile(
                      icon: Icons.gavel,
                      title: tr('Legal'),
                      onTap: () => _push(context, const LegalScreen()),
                    ),
                    // Account-only actions: a guest has nothing to download, sign
                    // out of or delete (TL-032).
                    if (signedIn) ...[
                      _Tile(
                        key: const Key('account-download-data'),
                        icon: Icons.download_outlined,
                        title: tr('Download my data'),
                        onTap: () => _exportData(context),
                      ),
                      _Tile(
                        key: const Key('account-log-out'),
                        icon: Icons.logout,
                        title: tr('Log out'),
                        danger: true,
                        onTap: () => _confirmLogout(context),
                      ),
                      _Tile(
                        key: const Key('delete-account'),
                        icon: Icons.delete_forever_outlined,
                        title: tr('Delete my account'),
                        danger: true,
                        onTap: () => confirmDeleteAccount(context),
                      ),
                    ],
                  ]),
                ],
              );
            },
          ),
        ],
      ),
      ),
    );
  }
}

class _Group extends StatelessWidget {
  const _Group(this.label, this.children);
  final String label;
  final List<Widget> children;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.only(bottom: TastySpacing.stackLg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Padding(
            padding: const EdgeInsets.only(bottom: 8, left: 4),
            child: Text(
              label,
              style: text.labelSmall?.copyWith(
                color: scheme.onSurfaceVariant,
                letterSpacing: 1.4,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
          Container(
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.xlRadius,
              boxShadow: TastyShadows.ambient,
            ),
            child: Column(children: children),
          ),
        ],
      ),
    );
  }
}

/// The Wallet row, with the balance; hidden while the wallet is off.
class _WalletTile extends StatelessWidget {
  const _WalletTile();

  @override
  Widget build(BuildContext context) {
    final wallet = CustomerServices.instance.wallet;
    if (wallet == null) return const SizedBox.shrink();
    return ListenableBuilder(
      listenable: wallet,
      builder: (context, _) => !wallet.isVisible
          ? const SizedBox.shrink()
          : _Tile(
              key: const Key('account-wallet'),
              icon: Icons.account_balance_wallet_outlined,
              title: tr('Wallet'),
              value: formatMoney(wallet.balance, wallet.summary?.currency ?? 'CDF'),
              onTap: () => _push(context, const WalletScreen()),
            ),
    );
  }
}

void _push(BuildContext context, Widget destination) {
  Navigator.of(context).push(MaterialPageRoute(builder: (_) => destination));
}

class _Tile extends StatelessWidget {
  const _Tile({
    super.key,
    required this.icon,
    required this.title,
    this.value,
    this.danger = false,
    this.onTap,
  });
  final IconData icon;
  final String title;
  final String? value;
  final bool danger;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final fg = danger ? scheme.error : scheme.onSurface;
    return InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        child: Row(
          children: [
            Icon(icon, color: fg, size: 22),
            const SizedBox(width: 14),
            Expanded(
              child: Text(title, style: text.bodyLarge?.copyWith(color: fg)),
            ),
            if (value != null)
              Flexible(
                child: Text(
                  value!,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: text.labelMedium,
                ),
              ),
            const SizedBox(width: 6),
            Icon(Icons.chevron_right, color: scheme.onSurfaceVariant, size: 20),
          ],
        ),
      ),
    );
  }
}

/// The signed-in customer's numbers, each from the backend: how many orders
/// they have placed (order history) and their points (`GET /customer/loyalty`).
/// A number the backend has not given is left out rather than shown as a
/// guess, and a guest sees none.
class _AccountStats extends StatefulWidget {
  const _AccountStats();

  @override
  State<_AccountStats> createState() => _AccountStatsState();
}

class _AccountStatsState extends State<_AccountStats> {
  @override
  void initState() {
    super.initState();
    final orders = CustomerServices.instance.orders;
    if (AppState.instance.isAuthenticated &&
        orders.total == null &&
        !orders.isLoading) {
      orders.load();
    }
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: Listenable.merge([
        AppState.instance,
        CustomerServices.instance.orders,
      ]),
      builder: (context, _) {
        if (!AppState.instance.isAuthenticated) return const SizedBox.shrink();
        final orderCount = CustomerServices.instance.orders.total;
        final points = AppState.instance.session?.loyaltyBalance?.points;
        if (orderCount == null && points == null) {
          return const SizedBox.shrink();
        }
        return Padding(
          padding: const EdgeInsets.only(top: TastySpacing.stackMd),
          child: Row(
            key: const Key('account-stats'),
            mainAxisAlignment: MainAxisAlignment.spaceAround,
            children: [
              if (orderCount != null)
                Expanded(
                  child: _Stat(value: '$orderCount', label: tr('Orders')),
                ),
              if (points != null)
                Expanded(
                  child: _Stat(
                    value: formatFc(points).replaceAll(' FC', ''),
                    label: tr('Points'),
                  ),
                ),
            ],
          ),
        );
      },
    );
  }
}

class _Stat extends StatelessWidget {
  const _Stat({required this.value, required this.label});
  final String value;
  final String label;
  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(
          value,
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: text.titleLarge?.copyWith(color: scheme.primary),
        ),
        Text(
          label,
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: text.labelSmall,
        ),
      ],
    );
  }
}
