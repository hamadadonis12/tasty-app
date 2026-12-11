import 'dart:io';

import 'package:customer/api/app_config.dart';
import 'package:customer/config/company_details.dart';
import 'package:customer/legal/privacy_policy.dart';
import 'package:customer/screens/customer/legal_screen.dart';
import 'package:customer/screens/customer/privacy_policy_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Company details live in one file and no template text ever reaches a
/// customer (TL-025, RM-05).
void main() {
  test('nothing in the app still says FILL IN', () {
    final offences = <String>[];
    for (final file in Directory('lib').listSync(recursive: true).whereType<File>()) {
      if (!file.path.endsWith('.dart')) continue;
      final lines = file.readAsLinesSync();
      for (var i = 0; i < lines.length; i++) {
        if (lines[i].contains('[FILL IN') || lines[i].contains('FILL IN:')) {
          offences.add('${file.path}:${i + 1}');
        }
      }
    }

    expect(offences, isEmpty, reason: 'Fill in lib/config/company_details.dart instead of leaving placeholder text');
  });

  test('a release build refuses to start with placeholder company details', () {
    expect(CompanyDetails.placeholderProblem(), isNull);
    expect(CompanyDetails.placeholderProblem(fields: const ['[FILL IN: legal entity name]']), isNotNull);
    // The real release check runs the same test.
    expect(AppConfig.releaseProblem('https://api.tastylife.cd/api/v1', release: true), isNull);
  });

  test('the policy hides who runs TastyLife until it is filled in', () {
    final titles = PrivacyPolicy.sections.map((s) => s.$1).toList();
    final bodies = PrivacyPolicy.sections.map((s) => s.$2).join(' ');

    if (CompanyDetails.legalDetailsComplete) {
      expect(titles, contains('Who we are'));
    } else {
      expect(titles, isNot(contains('Who we are')));
    }
    if (!CompanyDetails.hasPrivacyEmail) {
      expect(bodies, contains('use Help & Support in the app'));
    }
    expect(bodies, isNot(contains('{')));
    expect(bodies, isNot(contains('run by ,')));
  });

  testWidgets('Legal and the policy carry one date and no placeholders', (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 2400));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const LegalScreen()));
    await tester.pumpAndSettle();
    expect(find.text(PrivacyPolicy.updated), findsOneWidget);
    expect(find.textContaining('FILL IN'), findsNothing);

    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const PrivacyPolicyScreen()));
    await tester.pumpAndSettle();
    expect(find.text(PrivacyPolicy.updated), findsOneWidget);
    expect(find.textContaining('FILL IN'), findsNothing);
  });
}
