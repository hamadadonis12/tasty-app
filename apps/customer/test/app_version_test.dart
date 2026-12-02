import 'dart:io';

import 'package:customer/api/app_version.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('the version the app reports is the one in pubspec.yaml (G-116)', () {
    final line = File('pubspec.yaml').readAsLinesSync().firstWhere((l) => l.startsWith('version:'));
    final version = line.split(':').last.trim().split('+').first;

    expect(appVersion, version);
  });
}
