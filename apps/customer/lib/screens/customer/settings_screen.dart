import 'package:design_tokens/design_tokens.dart' hide GlassAppBar;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart'
    show GlassAppBar;

import '../../main.dart';
import '../../state/app_state.dart';
import '../../state/cart_controller.dart';
import 'appearance_settings_screen.dart';
import 'edit_profile_screen.dart';
import 'language_settings_screen.dart';
import 'legal_screen.dart';
import 'notifications_screen.dart';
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
  bool _pushEnabled = true;
  bool _emailPromos = false;
  bool _orderSounds = true;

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
      // Content scrolls behind the glass bar so it has live pixels to blur.
      extendBodyBehindAppBar: true,
      appBar: GlassAppBar(leading: BackButton(), title: Text(tr('Settings'))),
      body: ListenableBuilder(
        listenable: AppState.instance,
        builder: (context, _) {
          final s = AppState.instance;
          return ListView(
            padding: EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              MediaQuery.of(context).padding.top + 52,
              TastySpacing.marginPage,
              TastySpacing.marginPage,
            ),
            children: [
              _SectionLabel('ACCOUNT'),
              _Card([
                _NavTile(
                  icon: Icons.person_outline,
                  title: tr('Personal information'),
                  value: s.name,
                  onTap: () => _push(const EditProfileScreen()),
                ),
              ]),
              _SectionLabel('PREFERENCES'),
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
              _SectionLabel('NOTIFICATIONS'),
              _Card([
                _SwitchTile(
                  icon: Icons.notifications_active_outlined,
                  title: tr('Push notifications'),
                  subtitle: tr('Order updates and offers'),
                  value: _pushEnabled,
                  onChanged: (v) => setState(() => _pushEnabled = v),
                ),
                _SwitchTile(
                  icon: Icons.mail_outline,
                  title: tr('Email promotions'),
                  subtitle: tr('Weekly deals and news'),
                  value: _emailPromos,
                  onChanged: (v) => setState(() => _emailPromos = v),
                ),
                _SwitchTile(
                  icon: Icons.volume_up_outlined,
                  title: tr('In-app sounds'),
                  subtitle: tr('Play a sound on order events'),
                  value: _orderSounds,
                  onChanged: (v) => setState(() => _orderSounds = v),
                ),
                _NavTile(
                  icon: Icons.tune,
                  title: tr('Notification center'),
                  onTap: () => _push(const NotificationsScreen()),
                ),
              ]),
              _SectionLabel('DEMO'),
              _Card([
                _NavTile(
                  key: const Key('settings-reset-demo'),
                  icon: Icons.restart_alt,
                  title: tr('Reset demo'),
                  value: tr('Start over'),
                  onTap: () => _confirmReset(context),
                ),
              ]),
              _SectionLabel('ABOUT'),
              _Card([
                _NavTile(
                  icon: Icons.gavel,
                  title: tr('Legal & terms'),
                  onTap: () => _push(const LegalScreen()),
                ),
                _NavTile(
                  icon: Icons.info_outline,
                  title: tr('App version'),
                  value: '2.4.0',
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

/// Confirms, then returns the whole demo to its first-run state.
Future<void> _confirmReset(BuildContext context) async {
  final messenger = ScaffoldMessenger.of(context);
  final navigator = Navigator.of(context);
  final ok = await showDialog<bool>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: Text(tr('Reset demo?')),
      content: Text(
        tr('Clears the cart, any order in progress, order history, notifications, loyalty points and your saved preferences, then returns to the first-run state. Nothing leaves this device.'),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(ctx).pop(false),
          child: Text(tr('Cancel')),
        ),
        FilledButton(
          key: const Key('settings-reset-confirm'),
          onPressed: () => Navigator.of(ctx).pop(true),
          child: Text(tr('Reset')),
        ),
      ],
    ),
  );
  if (ok != true) return;

  // Await the cart reset: it clears the lock-screen order card, and the demo
  // is not "reset" until that is actually gone.
  await CartController.instance.resetDemo();
  AppState.instance.resetDemo();

  // Back to the very first onboarding screen, not Home.
  navigator.popUntil((r) => r.isFirst);
  demoRestartSignal.value++;

  messenger.showSnackBar(
    SnackBar(
      content: Text(tr('Demo reset — starting again from the beginning.')),
      behavior: SnackBarBehavior.floating,
    ),
  );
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
      child: Column(children: children),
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

class _SwitchTile extends StatelessWidget {
  const _SwitchTile({
    required this.icon,
    required this.title,
    required this.subtitle,
    required this.value,
    required this.onChanged,
  });
  final IconData icon;
  final String title;
  final String subtitle;
  final bool value;
  final ValueChanged<bool> onChanged;
  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Padding(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
      child: Row(
        children: [
          Icon(icon, color: scheme.onSurface, size: 22),
          const SizedBox(width: 14),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: text.bodyLarge),
                Text(
                  subtitle,
                  style: text.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
          ),
          Switch(
            value: value,
            onChanged: (v) {
              HapticFeedback.selectionClick();
              onChanged(v);
            },
          ),
        ],
      ),
    );
  }
}
