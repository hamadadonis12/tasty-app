import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../api/app_version.dart';
import '../../domain/models/notification_models.dart';
import '../../features/account/data_export.dart';
import '../../features/account/delete_account_flow.dart';
import '../../features/account/dietary_preferences_screen.dart';
import '../../features/favourites/favourites_screen.dart';
import '../../features/plus/plus_widgets.dart';
import '../../features/privacy/privacy_settings_screen.dart';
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
import 'notifications_screen.dart';
import 'privacy_policy_screen.dart';
import '../../features/orders/order_history_screen.dart';
import 'profile_photo_picker.dart';
import 'saved_addresses_screen.dart';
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

/// `account_profile` — the Profile tab, the one place for account and app
/// settings (TastyLife Plus package): the user header (avatar, name, tier,
/// Plus), the TastyLife Plus card, then rows grouped Account, Activity,
/// Preferences, Notifications, About, and Delete account at the end.
///
/// There used to be a separate Settings page behind a gear icon repeating
/// the same rows (Personal information, Language, Appearance,
/// Notifications); everything is here once now.
class AccountProfileScreen extends StatefulWidget {
  const AccountProfileScreen({super.key});

  @override
  State<AccountProfileScreen> createState() => _AccountProfileScreenState();
}

class _AccountProfileScreenState extends State<AccountProfileScreen> {
  /// The notification switches, saved with the account (audit G-112). Null
  /// for a guest or until loaded.
  NotificationSettings? _notify;
  bool _notifyAsked = false;

  @override
  void initState() {
    super.initState();
    AppState.instance.addListener(_onAccountChanged);
    _onAccountChanged();
  }

  @override
  void dispose() {
    AppState.instance.removeListener(_onAccountChanged);
    super.dispose();
  }

  void _onAccountChanged() {
    final signedIn = AppState.instance.isAuthenticated;
    if (!signedIn) {
      _notifyAsked = false;
      if (_notify != null && mounted) {
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) setState(() => _notify = null);
        });
      }
      return;
    }
    if (_notifyAsked) return;
    _notifyAsked = true;
    _loadNotify();
  }

  Future<void> _loadNotify() async {
    final session = CustomerServices.instance.session;
    if (!session.isAuthenticated) return;
    final settings = (await session.notificationSettings()).valueOrNull;
    if (mounted && settings != null) setState(() => _notify = settings);
  }

  Future<void> _setNotify({bool? orderUpdates, bool? offers}) async {
    final result = await CustomerServices.instance.session
        .updateNotificationSettings(orderUpdates: orderUpdates, offers: offers);
    final saved = result.valueOrNull;
    if (!mounted) return;
    if (saved != null) {
      setState(() => _notify = saved);
    } else {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(content: Text(result.failureOrNull?.message ?? tr('Not saved. Try again.'))),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      // No back arrow on the Profile tab, where there is nothing to go back
      // to (TL-053); the app bar adds one when this screen is pushed. No
      // gear either: the settings are the rows below.
      // "Profile", as the tab says (UI audit).
      appBar: AppBar(title: Text(tr('Profile'))),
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
              borderRadius: TastyRadii.cardRadius,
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
                const SizedBox(height: 12),
                ListenableBuilder(
                  listenable: AppState.instance,
                  builder: (ctx, _) => Text(
                    AppState.instance.isAuthenticated
                        ? AppState.instance.name
                        : tr('Browsing as a guest'),
                    style: text.titleLarge,
                  ),
                ),
                // The tier from the loyalty API, the same name Points and
                // Home show; a guest has none (TL-039). The Plus badge beside
                // it for a member.
                ListenableBuilder(
                  listenable: AppState.instance,
                  builder: (ctx, _) {
                    final tier = AppState.instance.memberTier;
                    final plus = AppState.instance.isAuthenticated && (AppState.instance.session?.loyaltyBalance?.plusMember ?? false);
                    if (tier == null && !plus) return const SizedBox.shrink();
                    return Padding(
                      padding: const EdgeInsets.only(top: 4),
                      child: Wrap(
                        spacing: 6,
                        runSpacing: 4,
                        alignment: WrapAlignment.center,
                        children: [
                          if (tier != null)
                            Container(
                              key: const Key('account-tier'),
                              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                              // A brand-orange wash from the theme: the fixed light
                              // peach was a bright pill on the dark-mode card.
                              decoration: BoxDecoration(
                                color: scheme.onSurface.withValues(alpha: 0.18),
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
                          if (plus) const PlusBadge(),
                        ],
                      ),
                    );
                  },
                ),
                const _AccountStats(),
              ],
            ),
          ),
          // TastyLife Plus (TastyLife Plus package); nothing for a guest.
          const Padding(
            padding: EdgeInsets.only(top: TastySpacing.stackMd),
            child: PlusCard(),
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          // Rebuilt when the customer signs in or out, so a guest never sees
          // account-only rows (TL-032).
          ListenableBuilder(
            listenable: AppState.instance,
            builder: (context, _) {
              final signedIn = AppState.instance.isAuthenticated;
              final notify = signedIn ? _notify : null;
              return Column(
                children: [
                  _Group(tr('Account'), [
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
                    // Saved cards live in the wallet; the mobile-money
                    // network is chosen at checkout.
                    if (signedIn) ...[
                      // What the customer agrees to (close-out A6).
                      _Tile(
                        key: const Key('account-privacy-choices'),
                        icon: Icons.verified_user_outlined,
                        title: tr('Privacy choices'),
                        onTap: () => _push(context, const PrivacySettingsScreen()),
                      ),
                      // The phones signed in to this account (B4).
                      if (CustomerServices.instance.trust != null)
                        _Tile(
                          key: const Key('account-signed-in-devices'),
                          icon: Icons.devices_outlined,
                          title: tr('Signed-in devices'),
                          onTap: () => _push(context, SignedInDevicesScreen(trust: CustomerServices.instance.trust!)),
                        ),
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
                    ],
                  ]),
                  _Group(tr('Activity'), [
                    _Tile(
                      key: const Key('account-order-history'),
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
                    if (signedIn)
                      _Tile(
                        key: const Key('account-my-requests'),
                        icon: Icons.forum_outlined,
                        title: tr('My requests'),
                        onTap: () => _push(context, const SupportRequestsScreen()),
                      ),
                    _Tile(
                      key: const Key('account-help'),
                      icon: Icons.help_outline,
                      title: tr('Help and support'),
                      onTap: () => _push(context, const HelpSupportScreen()),
                    ),
                  ]),
                  _Group(tr('Preferences'), [
                    _Tile(
                      key: const Key('account-language'),
                      icon: Icons.language,
                      title: tr('Language'),
                      value: AppState.instance.language.label,
                      onTap: () => _push(context, const LanguageSettingsScreen()),
                    ),
                    _Tile(
                      key: const Key('account-appearance'),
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
                  ]),
                  _Group(tr('Notifications'), [
                    // Saved with the account, so they hold on every phone.
                    if (notify != null) ...[
                      SwitchListTile(
                        key: const Key('account-notify-orders'),
                        value: notify.orderUpdates,
                        onChanged: (v) => _setNotify(orderUpdates: v),
                        title: Text(tr('Order updates')),
                        subtitle: Text(tr('When your order is accepted, on its way and delivered')),
                      ),
                      SwitchListTile(
                        key: const Key('account-notify-offers'),
                        value: notify.offers,
                        onChanged: (v) => _setNotify(offers: v),
                        title: Text(tr('Offers and news')),
                      ),
                    ],
                    // The inbox, with the switches at its top (TL-055).
                    _Tile(
                      key: const Key('account-notification-center'),
                      icon: Icons.notifications_outlined,
                      title: tr('Notification center'),
                      onTap: () => _push(context, const NotificationsScreen()),
                    ),
                  ]),
                  _Group(tr('About'), [
                    _Tile(
                      key: const Key('account-legal'),
                      icon: Icons.gavel,
                      title: tr('Legal & terms'),
                      onTap: () => _push(context, const LegalScreen()),
                    ),
                    _Tile(
                      key: const Key('account-privacy-policy'),
                      icon: Icons.privacy_tip_outlined,
                      title: tr('Privacy policy'),
                      onTap: () => _push(context, const PrivacyPolicyScreen()),
                    ),
                    _Tile(
                      key: const Key('account-app-version'),
                      icon: Icons.info_outline,
                      title: tr('App version'),
                      // The installed version and build, as Android shows it
                      // (audit CA-34, QA TL-026).
                      value: AppVersion.label,
                    ),
                  ]),
                  // Only a signed-in customer has an account to delete. The
                  // stores expect it where the settings are (RM-42).
                  if (signedIn)
                    _Group(tr('Delete account'), [
                      _Tile(
                        key: const Key('delete-account'),
                        icon: Icons.delete_forever_outlined,
                        title: tr('Delete my account'),
                        danger: true,
                        onTap: () => confirmDeleteAccount(context),
                      ),
                    ]),
                  Center(
                    child: Text(
                      tr('TastyLife · Made in Kinshasa'),
                      style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  ),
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
            // Sentence case, as written: no capitals shouted at the reader.
            child: Text(
              label,
              style: text.titleSmall?.copyWith(
                color: scheme.onSurfaceVariant,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
          Container(
            decoration: BoxDecoration(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.cardRadius,
              boxShadow: TastyShadows.ambient,
            ),
            clipBehavior: Clip.antiAlias,
            // The switches' ink needs a Material above the card's colour.
            child: Material(
              type: MaterialType.transparency,
              child: Column(children: children),
            ),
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
            // Beside the arrow, not halfway across the row: the title takes
            // the free space, the value only what it needs (at most 140).
            if (value != null)
              ConstrainedBox(
                constraints: const BoxConstraints(maxWidth: 140),
                child: Text(
                  value!,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  textAlign: TextAlign.end,
                  style: text.labelMedium,
                ),
              ),
            if (onTap != null) ...[
              const SizedBox(width: 6),
              Icon(Icons.chevron_right, color: scheme.onSurfaceVariant, size: 20),
            ],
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
          style: text.titleLarge?.copyWith(color: scheme.onSurface),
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
