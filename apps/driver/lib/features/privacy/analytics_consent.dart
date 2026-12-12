import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../../l10n/app_localizations.dart';
import '../../services/analytics.dart';
import '../../ui/driver_ui.dart';
import 'driver_privacy.dart';

/// Where the driver's analytics answer is kept on the phone.
abstract class AnalyticsConsentStore {
  Future<String?> read();
  Future<void> write(String value);
}

class SecureAnalyticsConsentStore implements AnalyticsConsentStore {
  SecureAnalyticsConsentStore([FlutterSecureStorage? storage]) : _storage = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _storage;
  static const _key = 'tastylife.privacy.analytics';

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String value) => _storage.write(key: _key, value: value);
}

/// For tests.
class MemoryAnalyticsConsentStore implements AnalyticsConsentStore {
  MemoryAnalyticsConsentStore([this.value]);

  String? value;

  @override
  Future<String?> read() async => value;

  @override
  Future<void> write(String value) async => this.value = value;
}

/// The driver's answer to "Help improve the app?" (close-out B3), the gate
/// for the app's analytics.
///
/// The account's answer (GET /driver/privacy/consents, close-out A6) is the
/// one that counts; the phone keeps a copy so analytics knows it at launch,
/// before signing in. Nothing is assumed while unanswered. The driver is
/// asked once, on the dashboard, and can change it in Privacy choices.
class AnalyticsConsent {
  AnalyticsConsent._();

  /// Tests install a memory store.
  static AnalyticsConsentStore store = SecureAnalyticsConsentStore();

  /// True while the account has no answer (or one to an older wording):
  /// the dashboard asks.
  static final ValueNotifier<bool> needsAnswer = ValueNotifier(false);

  /// The answer kept on this phone: true, false, or null if never given.
  static Future<bool?> stored() async => switch (await store.read()) {
        'yes' => true,
        'no' => false,
        _ => null,
      };

  /// Keep [given] on the phone and apply it to analytics at once.
  static Future<void> remember(bool given) async {
    await store.write(given ? 'yes' : 'no');
    needsAnswer.value = false;
    await Analytics.instance.setAllowed(given);
  }

  /// After signing in: take the account's answer; or, when the account has
  /// none, send it the answer given on this phone; or else ask. With no
  /// signal nothing changes, and it is tried at the next sign-in or launch.
  static Future<void> sync() async {
    final repository = DriverPrivacy.repository;
    if (repository == null) return;
    final consents = (await repository.load()).valueOrNull;
    final analytics = consents?.where((c) => c.purpose == 'analytics').firstOrNull;
    if (analytics == null) return;

    if (analytics.answered && !analytics.needsReview) {
      await remember(analytics.given);
      return;
    }
    if (analytics.needsReview) {
      // Agreed to an older wording: nothing is sent until asked again.
      await Analytics.instance.setAllowed(null);
      needsAnswer.value = true;
      return;
    }
    final local = await stored();
    if (local != null) {
      await repository.save({'analytics': local});
      return;
    }
    needsAnswer.value = true;
  }

  /// The driver answered the question: kept on the phone and the account.
  static Future<void> answer(bool given) async {
    await remember(given);
    await DriverPrivacy.repository?.save({'analytics': given});
  }
}

/// Wraps the dashboard and asks "Help improve the app?" once, when the
/// account has no answer yet. Answering "No thanks" is as easy as "Yes".
/// Closing the sheet without answering asks again at the next launch.
class AnalyticsConsentPrompt extends StatefulWidget {
  const AnalyticsConsentPrompt({super.key, required this.child});

  final Widget child;

  @override
  State<AnalyticsConsentPrompt> createState() => _AnalyticsConsentPromptState();
}

class _AnalyticsConsentPromptState extends State<AnalyticsConsentPrompt> {
  /// Asked once per app run at most, whatever happens.
  static bool _askedThisRun = false;

  @override
  void initState() {
    super.initState();
    AnalyticsConsent.needsAnswer.addListener(_check);
    WidgetsBinding.instance.addPostFrameCallback((_) => _check());
  }

  @override
  void dispose() {
    AnalyticsConsent.needsAnswer.removeListener(_check);
    super.dispose();
  }

  Future<void> _check() async {
    if (!mounted || _askedThisRun || !AnalyticsConsent.needsAnswer.value) return;
    _askedThisRun = true;
    final l = AppLocalizations.of(context);
    final given = await showModalBottomSheet<bool>(
      context: context,
      builder: (context) => SafeArea(
        child: Padding(
          key: const Key('analytics-consent'),
          padding: const EdgeInsets.all(DriverMetrics.pagePadding),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(l.analyticsAskTitle, style: Theme.of(context).textTheme.titleMedium),
              const SizedBox(height: 8),
              Text(l.privacyAnalyticsBody),
              const SizedBox(height: 8),
              Text(l.analyticsAskNote, style: Theme.of(context).textTheme.bodySmall),
              const SizedBox(height: 16),
              FilledButton(
                key: const Key('analytics-consent-yes'),
                onPressed: () => Navigator.of(context).pop(true),
                child: Text(l.analyticsAskYes),
              ),
              const SizedBox(height: 8),
              // As easy to say no as yes: the same size, right below.
              OutlinedButton(
                key: const Key('analytics-consent-no'),
                onPressed: () => Navigator.of(context).pop(false),
                child: Text(l.analyticsAskNo),
              ),
            ],
          ),
        ),
      ),
    );
    if (given != null) await AnalyticsConsent.answer(given);
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
