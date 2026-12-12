import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/tr.dart';
import '../../services/analytics.dart';
import '../../state/local_store.dart';
import '../session/customer_services.dart';
import 'consents.dart';

/// When the app asks for consent (close-out A6).
///
/// - Help improve the app (analytics): once, the first time the home screen
///   shows on this phone. The answer is kept on the phone at once, so a guest
///   can answer too, and sent to the account when the customer is signed in.
/// - Offers by notification: once, after the customer's first delivered
///   order, never at sign-up. A "No thanks" is recorded as a no.
///
/// Nothing is assumed while unanswered: no analytics, no marketing.
class ConsentPrompts {
  ConsentPrompts._();

  static const analyticsKey = 'privacy.analytics';
  static const analyticsUnsentKey = 'privacy.analytics.unsent';
  static const marketingAskedKey = 'privacy.marketing.asked';

  /// Tests install a repository and a store; production builds them.
  static PrivacyRepository? Function() repository = _production;
  static LocalStore store = PreferencesLocalStore();

  /// Whether the gate asks anything. By default only where the app talks to
  /// the API; tests that do not install one see no question.
  static bool? enabledOverride;

  static bool get enabled => enabledOverride ?? CustomerServices.instance.client != null;

  static PrivacyRepository? _production() {
    final services = CustomerServices.instance;
    final client = services.client;
    if (client == null || !services.session.isAuthenticated) return null;
    return ApiPrivacyRepository(client: client);
  }

  /// The analytics answer on this phone: true, false, or null if never asked.
  /// The gate for the app's analytics (close-out B3).
  static Future<bool?> analyticsAllowed() async => switch (await store.getString(analyticsKey)) {
        'yes' => true,
        'no' => false,
        _ => null,
      };

  static Future<void> rememberAnalytics(bool given) async {
    await store.setString(analyticsKey, given ? 'yes' : 'no');
    // Takes effect at once: events start, or stop and are forgotten (B3).
    await Analytics.instance.setAllowed(given);
  }

  /// An answer given as a guest, sent once signed in.
  static Future<void> sendUnsentAnalytics() async {
    if (await store.getString(analyticsUnsentKey) == null) return;
    final repository = ConsentPrompts.repository();
    final given = await analyticsAllowed();
    if (repository == null || given == null) return;
    final result = await repository.save({'analytics': given}, ConsentSource.firstLaunch);
    if (result.isSuccess) await store.remove(analyticsUnsentKey);
  }
}

/// Wraps the home screen and asks, at the right moment, the questions above.
/// Does nothing where the app has no API (tests that do not install one).
class ConsentGate extends StatefulWidget {
  const ConsentGate({super.key, required this.child});

  final Widget child;

  @override
  State<ConsentGate> createState() => _ConsentGateState();
}

class _ConsentGateState extends State<ConsentGate> {
  bool _asking = false;
  bool _active = false;

  @override
  void initState() {
    super.initState();
    _active = ConsentPrompts.enabled;
    if (!_active) return;
    CustomerServices.instance.session.addListener(_check);
    CustomerServices.instance.orders.addListener(_check);
    WidgetsBinding.instance.addPostFrameCallback((_) => _check());
  }

  @override
  void dispose() {
    if (_active) {
      CustomerServices.instance.session.removeListener(_check);
      CustomerServices.instance.orders.removeListener(_check);
    }
    super.dispose();
  }

  Future<void> _check() async {
    if (!mounted || _asking) return;
    _asking = true;
    try {
      if (await ConsentPrompts.analyticsAllowed() == null) {
        await _askAnalytics();
      } else {
        await ConsentPrompts.sendUnsentAnalytics();
      }
      final delivered = CustomerServices.instance.orders.orders.any((o) => o.status == 'delivered');
      if (delivered && CustomerServices.instance.session.isAuthenticated && await ConsentPrompts.store.getString(ConsentPrompts.marketingAskedKey) == null) {
        await _askMarketing();
      }
    } finally {
      _asking = false;
    }
  }

  Future<void> _askAnalytics() async {
    if (!mounted) return;
    final given = await showModalBottomSheet<bool>(
      context: context,
      isDismissible: false,
      enableDrag: false,
      builder: (context) => _Question(
        key: const Key('consent-analytics'),
        title: tr('Help improve TastyLife?'),
        body: consentText('analytics').$2,
        yes: tr('Yes, share'),
        no: tr('No thanks'),
      ),
    );
    if (given == null) return;
    await ConsentPrompts.rememberAnalytics(given);
    final repository = ConsentPrompts.repository();
    final sent = repository != null && (await repository.save({'analytics': given}, ConsentSource.firstLaunch)).isSuccess;
    if (!sent) await ConsentPrompts.store.setString(ConsentPrompts.analyticsUnsentKey, '1');
  }

  Future<void> _askMarketing() async {
    final repository = ConsentPrompts.repository();
    if (!mounted || repository == null) return;
    // Already answered on another phone, or in Settings: do not ask again.
    final current = (await repository.load()).valueOrNull;
    final push = current?.where((c) => c.purpose == 'marketing_push').firstOrNull;
    if (current == null || push == null) return;
    if (push.answered) {
      await ConsentPrompts.store.setString(ConsentPrompts.marketingAskedKey, '1');
      return;
    }
    if (!mounted) return;
    final given = await showModalBottomSheet<bool>(
      context: context,
      isDismissible: false,
      enableDrag: false,
      builder: (context) => _Question(
        key: const Key('consent-marketing'),
        title: tr('Get offers from TastyLife?'),
        body: consentText('marketing_push').$2,
        yes: tr('Yes, send me offers'),
        no: tr('No thanks'),
      ),
    );
    if (given == null) return;
    final saved = await repository.save({'marketing_push': given}, ConsentSource.afterFirstOrder);
    if (!saved.isSuccess) return;
    await ConsentPrompts.store.setString(ConsentPrompts.marketingAskedKey, '1');
    // The "Offers and news" switch in Settings says the same thing.
    unawaited(CustomerServices.instance.session.updateNotificationSettings(offers: given));
  }

  @override
  Widget build(BuildContext context) => widget.child;
}

class _Question extends StatelessWidget {
  const _Question({super.key, required this.title, required this.body, required this.yes, required this.no});

  final String title;
  final String body;
  final String yes;
  final String no;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(title, style: text.titleMedium),
            const SizedBox(height: TastySpacing.stackSm),
            Text(body, style: text.bodyMedium),
            const SizedBox(height: TastySpacing.stackSm),
            Text(tr('You can change this at any time in Settings, Privacy choices.'), style: text.bodySmall),
            const SizedBox(height: TastySpacing.stackMd),
            FilledButton(key: const Key('consent-yes'), onPressed: () => Navigator.of(context).pop(true), child: Text(yes)),
            const SizedBox(height: TastySpacing.stackSm),
            // As easy to say no as yes: the same size, right below.
            OutlinedButton(key: const Key('consent-no'), onPressed: () => Navigator.of(context).pop(false), child: Text(no)),
          ],
        ),
      ),
    );
  }
}
