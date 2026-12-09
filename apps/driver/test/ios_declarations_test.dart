import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// What iOS and App Store Connect need to find in the Driver app's Info.plist.
///
/// A missing usage string produces no warning while developing: iOS ends the
/// app the moment the camera or the photo library is opened, and App Store
/// Connect refuses the upload (ITMS-90683). Checked here instead.
void main() {
  final plist = File('ios/Runner/Info.plist').readAsStringSync();

  /// The text after a key, or null when the key is not there.
  String? valueOf(String key) =>
      RegExp('<key>$key</key>\\s*<string>([^<]*)</string>').firstMatch(plist)?.group(1);

  test('says why it wants the camera (documents, failed deliveries)', () {
    expect(valueOf('NSCameraUsageDescription'), isNotNull);
    expect(valueOf('NSCameraUsageDescription'), contains('documents'));
  });

  test('says why it wants the photo library (documents)', () {
    expect(valueOf('NSPhotoLibraryUsageDescription'), isNotNull);
    expect(valueOf('NSPhotoLibraryUsageDescription'), contains('documents'));
  });

  test('answers the export-compliance question, so TestFlight builds are not held', () {
    expect(
      plist,
      matches(RegExp(r'<key>ITSAppUsesNonExemptEncryption</key>\s*<false/>')),
    );
  });
}
