import 'dart:convert';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../features/auth/auth_gate.dart';
import '../../features/auth/sign_in_invitation.dart';
import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import 'appearance_settings_screen.dart';
import 'delivery_address_setup_screen.dart';
import 'edit_profile_screen.dart';
import 'help_support_screen.dart';
import 'language_settings_screen.dart';
import 'legal_screen.dart';
import '../../features/rewards/rewards_screen.dart';
import 'notifications_screen.dart';
import '../../features/orders/order_history_screen.dart';
import 'profile_photo_picker.dart';
import 'settings_screen.dart';
import '../../l10n/tr.dart';

/// "Download my data" (audit G-128): everything held about the customer,
/// shown as text they can copy and keep.
Future<void> _exportData(BuildContext context) async {
  final messenger = ScaffoldMessenger.of(context);
  final result = await CustomerServices.instance.session.exportData();
  if (!context.mounted) return;

  final failure = result.failureOrNull;
  if (failure != null) {
    messenger.showSnackBar(SnackBar(content: Text(failure.message)));
    return;
  }

  final text = const JsonEncoder.withIndent('  ').convert(result.valueOrNull);
  await showDialog<void>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Your data')),
      content: SizedBox(
        width: double.maxFinite,
        child: SingleChildScrollView(
          child: SelectableText(text, style: const TextStyle(fontFamily: 'monospace', fontSize: 12)),
        ),
      ),
      actions: [
        TextButton(
          onPressed: () async {
            await Clipboard.setData(ClipboardData(text: text));
            if (ctx.mounted) Navigator.pop(ctx);
            messenger.showSnackBar(SnackBar(content: Text(tr('Copied. Paste it somewhere safe to keep it.'))));
          },
          child: Text(tr('Copy all')),
        ),
        FilledButton(onPressed: () => Navigator.pop(ctx), child: Text(tr('Close'))),
      ],
    ),
  );
}

/// "Delete my account" (audit G-61), behind a clear warning.
Future<void> _confirmDelete(BuildContext context) async {
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Delete your account?')),
      content: Text(tr('This cannot be undone. Your profile, saved addresses and points are removed. Past orders are kept for the restaurant\'s records without your name.')),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(tr('Cancel'))),
        FilledButton(
          key: const Key('confirm-delete-account'),
          style: FilledButton.styleFrom(backgroundColor: Theme.of(ctx).colorScheme.error),
          onPressed: () => Navigator.pop(ctx, true),
          child: Text(tr('Delete my account')),
        ),
      ],
    ),
  );
  if (ok != true || !context.mounted) return;

  final messenger = ScaffoldMessenger.of(context);
  final session = CustomerServices.instance.session;

  // A code to the account's phone first (audit NF-018): a sign-in alone
  // could erase the account from an unlocked or stolen phone.
  final sent = await session.requestDeletionCode();
  if (!context.mounted) return;
  final sendFailure = sent.failureOrNull;
  if (sendFailure != null) {
    messenger.showSnackBar(SnackBar(content: Text(sendFailure.message)));
    return;
  }

  final controller = TextEditingController(text: sent.valueOrNull ?? '');
  final code = await showDialog<String>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Enter the code we sent')),
      content: TextField(
        key: const Key('delete-account-code'),
        controller: controller,
        keyboardType: TextInputType.number,
        autofillHints: const [AutofillHints.oneTimeCode],
        decoration: InputDecoration(labelText: tr('Code')),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx), child: Text(tr('Cancel'))),
        FilledButton(
          key: const Key('confirm-delete-code'),
          style: FilledButton.styleFrom(backgroundColor: Theme.of(ctx).colorScheme.error),
          onPressed: () => Navigator.pop(ctx, controller.text.trim()),
          child: Text(tr('Delete my account')),
        ),
      ],
    ),
  );
  controller.dispose();
  if (code == null || code.isEmpty || !context.mounted) return;

  final failure = await session.deleteAccount(code: code);
  if (!context.mounted) return;

  if (failure != null) {
    messenger.showSnackBar(SnackBar(content: Text(failure.message)));
    return;
  }

  Navigator.of(context).popUntil((route) => route.isFirst);
  messenger.showSnackBar(SnackBar(content: Text(tr('Your account is deleted.'))));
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
      appBar: AppBar(
        leading: const BackButton(),
        title: Text(tr('Account')),
        actions: [
          IconButton(
            icon: const Icon(Icons.settings_outlined),
            onPressed: () => _push(context, const SettingsScreen()),
          ),
          const SizedBox(width: 4),
        ],
      ),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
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
                const SizedBox(height: 4),
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 4,
                  ),
                  decoration: BoxDecoration(
                    color: TastyColors.warningContainer,
                    borderRadius: TastyRadii.fullRadius,
                  ),
                  child: Text(
                    AppState.instance.memberTier ?? tr('No account yet'),
                    style: text.labelSmall?.copyWith(
                      color: TastyColors.onWarningContainer,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                const _AccountStats(),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.sectionGap),
          _Group('ACCOUNT', [
            _Tile(
              icon: Icons.person_outline,
              title: tr('Personal information'),
              onTap: () => _push(context, const EditProfileScreen()),
            ),
            // The customer's own saved addresses, counted from the session.
            ListenableBuilder(
              listenable: AppState.instance,
              builder: (context, _) {
                final count = AppState.instance.isAuthenticated
                    ? AppState.instance.addresses.length
                    : 0;
                return _Tile(
                  icon: Icons.location_on_outlined,
                  title: tr('Saved addresses'),
                  value: count > 0 ? '$count' : null,
                  onTap: () =>
                      _push(context, const DeliveryAddressSetupScreen()),
                );
              },
            ),
            // No "Payment methods" / wallet entry: the API has no wallet and
            // no saved payment methods, so that screen could only show an
            // invented balance and invented cards. The network is chosen at
            // checkout.
          ]),
          _Group('ACTIVITY', [
            _Tile(
              icon: Icons.receipt_long_outlined,
              title: tr('Order history'),
              onTap: () => _push(context, const CustomerOrderHistoryScreen()),
            ),
            // No "My favorites" or "Promotions": the API has neither, and both
            // screens were fixed lists - the same favourites and the same
            // promo codes for every customer, codes the server never applies.
            _Tile(
              icon: Icons.workspace_premium_outlined,
              title: tr('Loyalty & Rewards'),
              onTap: () => _push(context, const CustomerRewardsScreen()),
            ),
          ]),
          _Group('PREFERENCES', [
            ListenableBuilder(
              listenable: AppState.instance,
              builder: (context, _) => _Tile(
                icon: Icons.language,
                title: tr('Language'),
                value: AppState.instance.language.label,
                onTap: () => _push(context, const LanguageSettingsScreen()),
              ),
            ),
            ListenableBuilder(
              listenable: AppState.instance,
              builder: (context, _) => _Tile(
                icon: Icons.dark_mode_outlined,
                title: tr('Appearance'),
                value: AppState.instance.themeModeLabel,
                onTap: () => _push(context, const AppearanceSettingsScreen()),
              ),
            ),
            _Tile(
              icon: Icons.notifications_outlined,
              title: tr('Notifications'),
              onTap: () => _push(context, const NotificationsScreen()),
            ),
          ]),
          _Group('OTHER', [
            _Tile(
              icon: Icons.help_outline,
              title: tr('Help & support'),
              onTap: () => _push(context, const HelpSupportScreen()),
            ),
            _Tile(
              icon: Icons.gavel,
              title: tr('Legal'),
              onTap: () => _push(context, const LegalScreen()),
            ),
            if (CustomerServices.instance.session.isAuthenticated) ...[
              _Tile(
                icon: Icons.download_outlined,
                title: tr('Download my data'),
                onTap: () => _exportData(context),
              ),
            ],
            _Tile(
              icon: Icons.logout,
              title: tr('Log out'),
              danger: true,
              onTap: () => _confirmLogout(context),
            ),
            if (CustomerServices.instance.session.isAuthenticated)
              _Tile(
                key: const Key('delete-account'),
                icon: Icons.delete_forever_outlined,
                title: tr('Delete my account'),
                danger: true,
                onTap: () => _confirmDelete(context),
              ),
          ]),
        ],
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
