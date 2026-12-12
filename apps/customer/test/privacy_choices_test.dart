import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/api/result.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/features/privacy/consent_gate.dart';
import 'package:customer/features/privacy/consents.dart';
import 'package:customer/features/privacy/privacy_settings_screen.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/state/local_store.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'support/fake_backend.dart';

/// Privacy choices and the consent questions (close-out A6).
class FakePrivacy implements PrivacyRepository {
  final Map<String, bool> answers = {};
  final List<(Map<String, bool>, ConsentSource)> saved = [];
  static const purposes = ['analytics', 'marketing_push', 'marketing_sms', 'marketing_email', 'personalised_ads'];

  List<ConsentChoice> get _choices => [
        for (final p in purposes)
          ConsentChoice(purpose: p, given: answers[p] ?? false, answered: answers.containsKey(p), needsReview: false),
      ];

  @override
  Future<Result<List<ConsentChoice>>> load() async => Success(_choices);

  @override
  Future<Result<List<ConsentChoice>>> save(Map<String, bool> answers, ConsentSource source) async {
    saved.add((answers, source));
    this.answers.addAll(answers);
    return Success(_choices);
  }
}

void main() {
  late FakePrivacy privacy;
  late MemoryLocalStore store;

  setUp(() {
    privacy = FakePrivacy();
    store = MemoryLocalStore();
    ConsentPrompts.repository = () => privacy;
    ConsentPrompts.store = store;
    ConsentPrompts.enabledOverride = true;
  });

  tearDown(() {
    ConsentPrompts.enabledOverride = null;
  });

  test('the API repository sends each answer with where it was given', () async {
    late http.Request sent;
    final client = ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: InMemoryTokenStore(),
      httpClient: MockClient((request) async {
        sent = request;
        return http.Response(
          '{"data":{"consents":[{"purpose":"analytics","given":true,"answered":true,"needs_review":false,'
          '"changed_at":"2026-12-12T10:00:00+00:00"}],"history":[]}}',
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );

    final result = await ApiPrivacyRepository(client: client).save({'analytics': true}, ConsentSource.firstLaunch);

    expect(sent.method, 'PUT');
    expect(sent.url.path, '/api/v1/customer/privacy/consents');
    expect(jsonDecode(sent.body), {
      'consents': [
        {'purpose': 'analytics', 'given': true},
      ],
      'source': 'first_launch',
    });
    final choices = result.valueOrNull!;
    expect(choices.single.given, isTrue);
    expect(choices.single.answered, isTrue);
  });

  testWidgets('each choice is a switch, off until the customer turns it on, saved at once', (tester) async {
    installFakeBackend(FakeBackend(), signedIn: true);
    await CustomerServices.instance.session.bootstrap();
    addTearDown(teardownFakeBackend);
    await tester.binding.setSurfaceSize(const Size(390, 1400));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: PrivacySettingsScreen(repository: privacy)));
    await tester.pumpAndSettle();

    final sms = find.byKey(const Key('privacy-marketing_sms'));
    expect(sms, findsOneWidget);
    expect(tester.widget<SwitchListTile>(sms).value, isFalse);
    expect(find.text('Offers by SMS'), findsOneWidget);

    await tester.tap(sms);
    await tester.pumpAndSettle();

    expect(privacy.saved.single.$1, {'marketing_sms': true});
    expect(privacy.saved.single.$2, ConsentSource.settings);
    expect(tester.widget<SwitchListTile>(sms).value, isTrue);
  });

  testWidgets('the analytics question is asked once on this phone, and no is as easy as yes', (tester) async {
    installFakeBackend(FakeBackend(), signedIn: true);
    await CustomerServices.instance.session.bootstrap();
    addTearDown(teardownFakeBackend);

    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      home: const ConsentGate(child: Scaffold(body: Text('Home'))),
    ));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('consent-analytics')), findsOneWidget);
    expect(find.byKey(const Key('consent-no')), findsOneWidget);
    await tester.tap(find.byKey(const Key('consent-no')));
    await tester.pumpAndSettle();

    expect(await ConsentPrompts.analyticsAllowed(), isFalse);
    expect(privacy.saved.single.$1, {'analytics': false});
    expect(privacy.saved.single.$2, ConsentSource.firstLaunch);

    // Shown again later: not asked twice.
    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      home: const ConsentGate(key: ValueKey('again'), child: Scaffold(body: Text('Home'))),
    ));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('consent-analytics')), findsNothing);
  });

  testWidgets('a guest answer is kept on the phone and sent once signed in', (tester) async {
    installFakeBackend(FakeBackend(), signedIn: false);
    await CustomerServices.instance.session.bootstrap();
    addTearDown(teardownFakeBackend);
    ConsentPrompts.repository = () => null;

    await tester.pumpWidget(MaterialApp(
      theme: TastyTheme.lightTheme,
      home: const ConsentGate(child: Scaffold(body: Text('Home'))),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('consent-yes')));
    await tester.pumpAndSettle();

    expect(await ConsentPrompts.analyticsAllowed(), isTrue);
    expect(await store.getString(ConsentPrompts.analyticsUnsentKey), isNotNull);

    ConsentPrompts.repository = () => privacy;
    await ConsentPrompts.sendUnsentAnalytics();
    expect(privacy.saved.single.$1, {'analytics': true});
    expect(await store.getString(ConsentPrompts.analyticsUnsentKey), isNull);
  });

  test('every choice has words on screen', () {
    for (final purpose in FakePrivacy.purposes) {
      final (title, body) = consentText(purpose);
      expect(title, isNot(purpose));
      expect(body, isNotEmpty);
    }
  });
}
