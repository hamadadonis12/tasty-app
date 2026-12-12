import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../api/app_version.dart';
import '../../domain/models/notification_models.dart';
import '../../features/account/delete_account_flow.dart';
import '../../features/privacy/privacy_settings_screen.dart';
import '../../features/session/customer_services.dart';
import '../../state/app_state.dart';
import 'appearance_settings_screen.dart';
import 'edit_profile_screen.dart';
import 'language_settings_screen.dart';
import 'legal_screen.dart';
import 'notifications_screen.dart';
import 'privacy_policy_screen.dart';
import '../../l10n/tr.dart';

/// `settings` — real settings hub reachable from the account app-bar gear.
/// Aggregates profile, preferences (language, appearance), notification
/// toggles, and legal. Toggles persist for the session via local state.
class SettingsScreen extends StatefulWidget {
  const SettingsScreen({super.key});

  @override
  State<SettingsScreen> createState() => _SettingsScreenState();
}

class _SettingsScreenState extends State<SettingsScreen> {
  /// Saved with the account (audit G-112). Null for a guest or until loaded.
  NotificationSettings? _notify;

  @override
  void initState() {
    super.initState();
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

  void _push(Widget screen) {
    HapticFeedback.selectionClick();
    Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Scaffold(
      backgroundColor: scheme.surface,
      // The theme's app bar, as Language and Appearance have (TL-057). The
      // glass bar here had no fill and a fixed 44 px row: the list scrolled
      // under the title and Back, and at large text the title outgrew the
      // row. This one is opaque, clears the notch and caps the title's size.
      appBar: AppBar(leading: const BackButton(), title: Text(tr('Settings'))),
      body: ListenableBuilder(
        listenable: AppState.instance,
        builder: (context, _) {
          final s = AppState.instance;
          return ListView(
            key: const Key('settings-list'),
            padding: EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              TastySpacing.stackSm,
              TastySpacing.marginPage,
              TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
            ),
            children: [
              // A guest has no account rows at all (TL-032).
              if (s.isAuthenticated) ...[
              _SectionLabel(tr('ACCOUNT')),
              _Card([
                // A guest has no details to edit (TL-032).
                if (s.isAuthenticated)
                  _NavTile(
                    icon: Icons.person_outline,
                    title: tr('Personal information'),
                    value: s.name,
                    onTap: () => _push(const EditProfileScreen()),
                  ),
                // What the customer agrees to (close-out A6).
                _NavTile(
                  key: const Key('settings-privacy-choices'),
                  icon: Icons.verified_user_outlined,
                  title: tr('Privacy choices'),
                  onTap: () => _push(const PrivacySettingsScreen()),
                ),
                // Also in Account; the stores expect it where settings are
                // (RM-42). Only a signed-in customer has an account to delete.
                if (CustomerServices.instance.session.isAuthenticated)
                  _NavTile(
                    key: const Key('settings-delete-account'),
                    icon: Icons.delete_outline,
                    title: tr('Delete my account'),
                    onTap: () => confirmDeleteAccount(context),
                  ),
              ]),
              ],
              _SectionLabel(tr('PREFERENCES')),
              _Card([
                _NavTile(
                  icon: Icons.language,
                  title: tr('Language'),
                  value: s.language.label,
                  onTap: () => _push(const LanguageSettingsScreen()),
                ),
                _NavTile(
                  icon: Icons.dark_mode_outlined,
                  title: tr('Appearance'),
                  value: s.themeModeLabel,
                  onTap: () => _push(const AppearanceSettingsScreen()),
                ),
              ]),
              _SectionLabel(tr('NOTIFICATIONS')),
              _Card([
                // Saved with the account, so they hold on every phone.
                if (_notify != null) ...[
                  SwitchListTile(
                    key: const Key('settings-notify-orders'),
                    value: _notify!.orderUpdates,
                    onChanged: (v) => _setNotify(orderUpdates: v),
                    title: Text(tr('Order updates')),
                    subtitle: Text(tr('When your order is accepted, on its way and delivered')),
                  ),
                  SwitchListTile(
                    key: const Key('settings-notify-offers'),
                    value: _notify!.offers,
                    onChanged: (v) => _setNotify(offers: v),
                    title: Text(tr('Offers and news')),
                  ),
                ],
                _NavTile(
                  icon: Icons.tune,
                  title: tr('Notification center'),
                  onTap: () => _push(const NotificationsScreen()),
                ),
              ]),
              _SectionLabel(tr('ABOUT')),
              _Card([
                _NavTile(
                  icon: Icons.gavel,
                  title: tr('Legal & terms'),
                  onTap: () => _push(const LegalScreen()),
                ),
                _NavTile(
                  key: const Key('settings-privacy-policy'),
                  icon: Icons.privacy_tip_outlined,
                  title: tr('Privacy policy'),
                  onTap: () => _push(const PrivacyPolicyScreen()),
                ),
                _NavTile(
                  icon: Icons.info_outline,
                  title: tr('App version'),
                  // The installed version and build, as Android shows it
                  // (audit CA-34, QA TL-026).
                  value: AppVersion.label,
                ),
              ]),
              const SizedBox(height: TastySpacing.stackLg),
              Center(
                child: Text(
                  tr('TastyLife · Made in Kinshasa'),
                  style: text.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ),
            ],
          );
        },
      ),
    );
  }
}

class _SectionLabel extends StatelessWidget {
  const _SectionLabel(this.label);
  final String label;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.only(
        bottom: 8,
        left: 4,
        top: TastySpacing.stackMd,
      ),
      child: Text(
        label,
        style: text.labelSmall?.copyWith(
          color: scheme.onSurfaceVariant,
          letterSpacing: 1.4,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}

class _Card extends StatelessWidget {
  const _Card(this.children);
  final List<Widget> children;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
        boxShadow: TastyShadows.ambient,
      ),
      clipBehavior: Clip.antiAlias,
      // The switches' ink needs a Material above the card's colour; without
      // it a signed-in customer's notification toggles failed to build.
      child: Material(
        type: MaterialType.transparency,
        child: Column(children: children),
      ),
    );
  }
}

class _NavTile extends StatelessWidget {
  const _NavTile({
    super.key,
    required this.icon,
    required this.title,
    this.value,
    this.onTap,
  });
  final IconData icon;
  final String title;
  final String? value;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        child: Row(
          children: [
            Icon(icon, color: scheme.onSurface, size: 22),
            const SizedBox(width: 14),
            Expanded(child: Text(title, style: text.bodyLarge)),
            if (value != null)
              Flexible(
                child: Text(
                  value!,
                  style: text.labelMedium?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                  overflow: TextOverflow.ellipsis,
                  textAlign: TextAlign.end,
                ),
              ),
            if (onTap != null) ...[
              const SizedBox(width: 6),
              Icon(
                Icons.chevron_right,
                color: scheme.onSurfaceVariant,
                size: 20,
              ),
            ],
          ],
        ),
      ),
    );
  }
}
