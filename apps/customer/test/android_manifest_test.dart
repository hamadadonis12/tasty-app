import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// What the store build's manifest promises (audits CA-36, NF-099).
void main() {
  final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

  test('the login token cannot leave the phone in an Android backup', () {
    expect(manifest, contains('android:allowBackup="false"'));
  });

  test('the app stays upright: its screens are not built for landscape', () {
    expect(manifest, contains('android:screenOrientation="portrait"'));
  });
}
