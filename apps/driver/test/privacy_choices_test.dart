import 'package:driver/core/result.dart';
import 'package:driver/features/privacy/driver_privacy.dart';
import 'package:driver/features/privacy/driver_privacy_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_repository.dart';
import 'support/harness.dart';

/// The driver's privacy choices (close-out A6).
class FakeDriverPrivacy implements DriverPrivacyRepository {
  final Map<String, bool> answers = {};
  final List<Map<String, bool>> saved = [];
  static const purposes = ['analytics', 'location_background', 'marketing_push', 'marketing_sms'];

  List<DriverConsent> get _choices => [
        for (final p in purposes)
          DriverConsent(purpose: p, given: answers[p] ?? false, answered: answers.containsKey(p), needsReview: false),
      ];

  @override
  Future<Result<List<DriverConsent>>> load() async => Success(_choices);

  @override
  Future<Result<List<DriverConsent>>> save(Map<String, bool> answers) async {
    saved.add(answers);
    this.answers.addAll(answers);
    return Success(_choices);
  }
}

void main() {
  testWidgets('every choice starts off and is saved at once when turned on', (tester) async {
    final privacy = FakeDriverPrivacy();
    final session = buildSession(FakeDriverRepository());

    await mount(tester, DriverPrivacyScreen(repository: privacy), session: session);
    await tester.pumpAndSettle();

    expect(find.text('Privacy choices'), findsOneWidget);
    final location = find.byKey(const Key('privacy-location_background'));
    expect(tester.widget<SwitchListTile>(location).value, isFalse);
    expect(find.text('Location when you are not working'), findsOneWidget);

    await tester.tap(location);
    await tester.pumpAndSettle();

    expect(privacy.saved.single, {'location_background': true});
    expect(tester.widget<SwitchListTile>(location).value, isTrue);
  });

  testWidgets('every purpose has its own words, in every size', (tester) async {
    final session = buildSession(FakeDriverRepository());

    await mount(tester, DriverPrivacyScreen(repository: FakeDriverPrivacy()), session: session, size: const Size(320, 640), textScale: 2.0);
    await tester.pumpAndSettle();

    // At this size the list is longer than the screen: each is scrolled to.
    for (final p in FakeDriverPrivacy.purposes) {
      await tester.scrollUntilVisible(find.byKey(Key('privacy-$p')), 200, scrollable: find.byType(Scrollable).first);
      expect(find.byKey(Key('privacy-$p')), findsOneWidget);
      expect(renderOverflows(), isEmpty);
    }
  });
}
