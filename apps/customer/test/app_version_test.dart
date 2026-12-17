import 'dart:io';

import 'package:customer/api/app_version.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('the version the app reports is the one in pubspec.yaml (G-116)', () {
    final line = File('pubspec.yaml').readAsLinesSync().firstWhere((l) => l.startsWith('version:'));
    final version = line.split(':').last.trim().split('+').first;

    expect(AppVersion.builtVersion, version);
  });

  test('screens show the installed version and build, not a typed-in one (QA TL-026)', () {
    AppVersion.debugSet(version: '1.1.0', build: '11');
    expect(AppVersion.label, '1.1.0 (11)');
    expect(appVersion, '1.1.0');

    AppVersion.debugSet(version: '1.1.0');
    expect(AppVersion.label, '1.1.0');
    AppVersion.debugSet(version: AppVersion.builtVersion);
  });

  test('no screen shows a hard-coded version', () {
    for (final path in ['lib/screens/customer/account_profile_screen.dart', 'lib/screens/customer/legal_screen.dart']) {
      final source = File(path).readAsStringSync();
      expect(source, contains('AppVersion.label'), reason: path);
      expect(source, isNot(contains("'1.0.0'")), reason: path);
    }
  });
}
