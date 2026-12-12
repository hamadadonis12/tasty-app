import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import 'driver_privacy.dart';
import 'analytics_consent.dart';

/// `privacy` - what the driver agrees to (close-out A6): help improving the
/// app, location in the background, offers by notification or SMS. Off
/// until turned on, saved at once, as easy to turn off as on. Location
/// while on a delivery is part of the work and not asked here; this is
/// about the app reading location when the driver is not working.
class DriverPrivacyScreen extends StatefulWidget {
  const DriverPrivacyScreen({super.key, this.repository});

  /// Injected by tests; otherwise the one main.dart set up.
  final DriverPrivacyRepository? repository;

  @override
  State<DriverPrivacyScreen> createState() => _DriverPrivacyScreenState();
}

class _DriverPrivacyScreenState extends State<DriverPrivacyScreen> {
  List<DriverConsent>? _choices;
  String? _error;
  final Set<String> _saving = {};

  DriverPrivacyRepository? get _repository => widget.repository ?? DriverPrivacy.repository;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final repository = _repository;
    if (repository == null) return;
    final result = await repository.load();
    if (!mounted) return;
    setState(() {
      _choices = result.valueOrNull ?? const [];
      _error = result.failureOrNull?.message;
    });
  }

  Future<void> _set(DriverConsent choice, bool value) async {
    final repository = _repository;
    if (repository == null || _saving.contains(choice.purpose)) return;
    final before = _choices;
    setState(() {
      _saving.add(choice.purpose);
      _error = null;
      _choices = [
        for (final c in _choices ?? const <DriverConsent>[]) c.purpose == choice.purpose ? c.withAnswer(value) : c,
      ];
    });
    final result = await repository.save({choice.purpose: value});
    // Analytics follows the switch at once (close-out B3).
    if (choice.purpose == 'analytics' && result.isSuccess) await AnalyticsConsent.remember(value);
    if (!mounted) return;
    setState(() {
      _saving.remove(choice.purpose);
      _choices = result.valueOrNull ?? before;
      _error = result.failureOrNull?.message;
    });
  }

  (String, String) _text(AppLocalizations l, String purpose) => switch (purpose) {
        'analytics' => (l.privacyAnalyticsTitle, l.privacyAnalyticsBody),
        'location_background' => (l.privacyLocationTitle, l.privacyLocationBody),
        'marketing_push' => (l.privacyPushTitle, l.privacyPushBody),
        'marketing_sms' => (l.privacySmsTitle, l.privacySmsBody),
        _ => (purpose, ''),
      };

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final choices = _choices;

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(title: Text(l.privacyTitle), backgroundColor: TastyColors.paper),
      body: SafeArea(
        child: _repository != null && choices == null
            ? const Center(child: CircularProgressIndicator())
            : ListView(
                padding: const EdgeInsets.all(DriverMetrics.pagePadding),
                children: [
                  Text(l.privacyIntro, style: const TextStyle(height: 1.4)),
                  const SizedBox(height: 16),
                  if (_error != null) ...[
                    DriverBanner(message: _error!, tone: BannerTone.error),
                    const SizedBox(height: 12),
                  ],
                  for (final choice in choices ?? const <DriverConsent>[])
                    SwitchListTile(
                      key: Key('privacy-${choice.purpose}'),
                      value: choice.given,
                      onChanged: _saving.contains(choice.purpose) ? null : (v) => _set(choice, v),
                      title: Text(_text(l, choice.purpose).$1),
                      subtitle: Text(
                        choice.needsReview ? '${_text(l, choice.purpose).$2}\n${l.privacyReview}' : _text(l, choice.purpose).$2,
                      ),
                      isThreeLine: true,
                    ),
                ],
              ),
      ),
    );
  }
}
