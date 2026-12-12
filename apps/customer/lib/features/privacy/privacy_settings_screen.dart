import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../l10n/tr.dart';
import '../session/customer_services.dart';
import 'consent_gate.dart';
import 'consents.dart';

/// `privacy_settings` - what the customer agrees to (close-out A6): offers by
/// notification, SMS or email, help improving the app, offers chosen for
/// them. Each switch is saved at once and can be turned off as easily as on.
/// Every change is kept with the account, goes with "Download my data" and is
/// erased with the account.
class PrivacySettingsScreen extends StatefulWidget {
  const PrivacySettingsScreen({super.key, this.repository});

  /// Injected by tests; otherwise the app's own.
  final PrivacyRepository? repository;

  @override
  State<PrivacySettingsScreen> createState() => _PrivacySettingsScreenState();
}

class _PrivacySettingsScreenState extends State<PrivacySettingsScreen> {
  List<ConsentChoice>? _choices;
  String? _failure;
  final Set<String> _saving = {};

  PrivacyRepository? get _repository => widget.repository ?? ConsentPrompts.repository();

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final repository = _repository;
    if (repository == null) {
      // Still inside initState: no rebuild to ask for.
      _failure = tr('Sign in to choose what you agree to.');
      return;
    }
    final result = await repository.load();
    if (!mounted) return;
    setState(() {
      _choices = result.valueOrNull;
      _failure = result.failureOrNull?.message;
    });
  }

  Future<void> _set(ConsentChoice choice, bool given) async {
    final repository = _repository;
    if (repository == null || _saving.contains(choice.purpose)) return;
    HapticFeedback.selectionClick();
    final before = _choices;
    // Shown at once; put back if the save fails.
    setState(() {
      _saving.add(choice.purpose);
      _choices = [
        for (final c in _choices ?? const <ConsentChoice>[]) c.purpose == choice.purpose ? c.copyWith(given: given) : c,
      ];
    });
    final result = await repository.save({choice.purpose: given}, ConsentSource.settings);
    if (!mounted) return;
    final saved = result.valueOrNull;
    setState(() {
      _saving.remove(choice.purpose);
      _choices = saved ?? before;
    });
    if (saved == null) {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(content: Text(result.failureOrNull?.message ?? tr('Not saved. Try again.'))),
      );
      return;
    }
    if (choice.purpose == 'analytics') await ConsentPrompts.rememberAnalytics(given);
    // "Offers and news" in Settings follows the notification offers choice.
    if (choice.purpose == 'marketing_push') {
      await CustomerServices.instance.session.updateNotificationSettings(offers: given);
    }
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final choices = _choices;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(leading: const BackButton(), title: Text(tr('Privacy choices'))),
      body: ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text(
            tr('Nothing is switched on unless you say so. You can change your mind at any time.'),
            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.stackMd),
          if (_failure != null)
            Padding(
              padding: const EdgeInsets.only(bottom: TastySpacing.stackMd),
              child: Text(_failure!, key: const Key('privacy-failure'), style: text.bodyMedium?.copyWith(color: scheme.error)),
            ),
          if (choices == null && _failure == null) const Center(child: CircularProgressIndicator()),
          if (choices != null)
            for (final choice in choices)
              SwitchListTile(
                key: Key('privacy-${choice.purpose}'),
                value: choice.given,
                onChanged: _saving.contains(choice.purpose) ? null : (v) => _set(choice, v),
                title: Text(consentText(choice.purpose).$1),
                subtitle: Text(
                  choice.needsReview
                      ? '${consentText(choice.purpose).$2}\n${tr('The wording changed. Check this choice again.')}'
                      : consentText(choice.purpose).$2,
                ),
                isThreeLine: true,
              ),
          const SizedBox(height: TastySpacing.stackMd),
          Text(
            tr('Order updates are not marketing: they are set under Notifications in Settings.'),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ],
      ),
    );
  }
}
