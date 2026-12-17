import 'dart:io';

import 'package:customer/features/auth/auth_gate.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/l10n/strings_fr.dart';
import 'package:customer/legal/privacy_policy.dart';
import 'package:customer/screens/customer/legal_screen.dart';
import 'package:customer/screens/customer/privacy_policy_screen.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// The privacy policy is in the app, in both languages, and is the same text
/// the stores link to (RM-42, RM-05).
void main() {
  // The published copy keeps the owner's to-do markers until the company
  // details are filled in (TL-025, RM-05); the app never shows them.
  String orMarker(String value, String marker) => value.isEmpty ? '[FILL IN: $marker]' : value;
  String fill(String text) => text
      .replaceAll('{controller}', orMarker(PrivacyPolicy.controller, 'legal entity name'))
      .replaceAll('{address}', orMarker(PrivacyPolicy.address, 'registered address'))
      .replaceAll('{email}', orMarker(PrivacyPolicy.email, 'privacy contact email'));

  group('the text', () {
    test('every section reads in French', () {
      expect(frenchStrings[PrivacyPolicy.updated], isNotNull);
      expect(frenchStrings[PrivacyPolicy.rightsWithoutEmail], isNotNull);
      for (final (title, body) in PrivacyPolicy.english) {
        expect(frenchStrings[title], isNotNull, reason: 'no French for "$title"');
        expect(frenchStrings[body], isNotNull, reason: 'no French for the "$title" text');
        // The French names the same facts in the same places.
        for (final fact in ['{controller}', '{address}', '{email}']) {
          expect(frenchStrings[body]!.contains(fact), body.contains(fact), reason: '$fact in "$title"');
        }
      }
    });

    test('it says what the app collects', () {
      final all = PrivacyPolicy.english.map((s) => '${s.$1} ${s.$2}').join(' ');
      for (final fact in [
        'mobile number',
        'first and last name',
        'saved addresses',
        'location',
        'what you ordered',
        'notification token',
      ]) {
        expect(all, contains(fact));
      }
    });

    test('the published policy is the same, in English and in French', () {
      final published = File('../../docs/store/privacy-policy.md').readAsStringSync();

      expect(published, contains(PrivacyPolicy.updated));
      expect(published, contains(frenchStrings[PrivacyPolicy.updated]));
      for (final (title, body) in PrivacyPolicy.english) {
        expect(published, contains('### $title'));
        expect(published, contains(fill(body)), reason: '"$title" differs from the app');
        expect(published, contains('### ${frenchStrings[title]}'));
        expect(published, contains(fill(frenchStrings[body]!)), reason: '"$title" in French differs from the app');
      }
    });
  });

  group('in the app', () {
    late FakeBackend backend;

    setUp(() => backend = FakeBackend());
    tearDown(teardownFakeBackend);

    Future<void> open(WidgetTester tester, Widget screen) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: screen));
      await tester.pumpAndSettle();
    }

    void expectPolicyOpen() {
      expect(find.byType(PrivacyPolicyScreen), findsOneWidget);
      expect(find.text(PrivacyPolicy.sections.first.$1), findsOneWidget);
      // No template text reaches the customer (TL-025).
      expect(find.textContaining('FILL IN'), findsNothing);
    }

    testWidgets('shows every section', (tester) async {
      await open(tester, const PrivacyPolicyScreen());

      for (final (title, _) in PrivacyPolicy.sections) {
        await tester.scrollUntilVisible(find.text(title), 300, scrollable: find.byType(Scrollable).first);
        expect(find.text(title), findsOneWidget);
      }
    });

    testWidgets('opens from Legal & terms', (tester) async {
      await signedInSession(backend);
      await open(tester, const LegalScreen());

      await tester.tap(find.byKey(const Key('legal-privacy-policy')));
      await tester.pumpAndSettle();

      expectPolicyOpen();
    });

    testWidgets('opens from Profile, About', (tester) async {
      await signedInSession(backend);
      await open(tester, const AccountProfileScreen());

      await tester.scrollUntilVisible(find.byKey(const Key('account-privacy-policy')), 200,
          scrollable: find.byType(Scrollable).first);
      // The rows are already built, so the scroll jumps without a frame: draw it before tapping.
      await tester.pump();
      await tester.tap(find.byKey(const Key('account-privacy-policy')));
      await tester.pumpAndSettle();

      expectPolicyOpen();
    });

    testWidgets('can be read before agreeing to it, without losing the form', (tester) async {
      final CustomerSession session = installFakeBackend(backend);
      await session.bootstrap();
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: Center(
              child: FilledButton(
                onPressed: () => showAuthGate(context, session: session),
                child: const Text('Open'),
              ),
            ),
          ),
        ),
      ));
      await tester.tap(find.text('Open'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Create account'));
      await tester.pumpAndSettle();
      await tester.enterText(find.byKey(const Key('auth-first-name')), 'Grace');

      await tester.ensureVisible(find.byKey(const Key('auth-read-privacy')));
      await tester.tap(find.byKey(const Key('auth-read-privacy')));
      await tester.pumpAndSettle();
      expectPolicyOpen();

      await tester.pageBack();
      await tester.pumpAndSettle();
      expect(find.text('Grace'), findsOneWidget);
    });
  });
}
