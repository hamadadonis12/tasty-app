import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:image/image.dart' as img;

/// What the stores see before anyone opens the app (RM-46): its name, its
/// icon, and the key it is signed with.
///
/// Nothing here fails while developing. A build with Flutter's blue template
/// icon, or a store build signed with the debug key, runs perfectly well on a
/// laptop; it is only refused, or looks unfinished, once it reaches a store.
void main() {
  /// How much of the picture is close to the brand orange (#FF9930).
  double orangeShare(img.Image image) {
    var orange = 0;
    for (final p in image) {
      if (p.r > 220 && p.g > 120 && p.g < 180 && p.b < 90) orange++;
    }
    return orange / (image.width * image.height);
  }

  /// How much of it is the blue of Flutter's template icon.
  double blueShare(img.Image image) {
    var blue = 0;
    for (final p in image) {
      if (p.b > 150 && p.b > p.r + 60) blue++;
    }
    return blue / (image.width * image.height);
  }

  group('launcher icon', () {
    test('the App Store icon is the TastyLife mark, not the Flutter template', () {
      final icon = img.decodePng(
        File('ios/Runner/Assets.xcassets/AppIcon.appiconset/Icon-App-1024x1024@1x.png').readAsBytesSync(),
      )!;

      expect(icon.width, 1024);
      expect(icon.height, 1024);
      expect(orangeShare(icon), greaterThan(0.02));
      expect(blueShare(icon), lessThan(0.001));
    });

    test('the App Store icon has no transparency, which App Store Connect refuses', () {
      final icon = img.decodePng(
        File('ios/Runner/Assets.xcassets/AppIcon.appiconset/Icon-App-1024x1024@1x.png').readAsBytesSync(),
      )!;

      expect(icon.hasAlpha, isFalse);
    });

    test('every Android density carries the TastyLife mark', () {
      for (final density in ['mdpi', 'hdpi', 'xhdpi', 'xxhdpi', 'xxxhdpi']) {
        final icon = img.decodePng(File('android/app/src/main/res/mipmap-$density/ic_launcher.png').readAsBytesSync())!;

        expect(orangeShare(icon), greaterThan(0.02), reason: density);
        expect(blueShare(icon), lessThan(0.001), reason: density);
        expect(File('android/app/src/main/res/drawable-$density/ic_launcher_foreground.png').existsSync(), isTrue,
            reason: density);
      }
    });

    test('Android 8 and later get an adaptive icon, so launchers can shape it', () {
      final adaptive = File('android/app/src/main/res/mipmap-anydpi-v26/ic_launcher.xml').readAsStringSync();

      expect(adaptive, contains('@drawable/ic_launcher_foreground'));
      expect(adaptive, contains('@color/ic_launcher_background'));
    });

    test('the artwork the icons are generated from is in the repository', () {
      final pubspec = File('pubspec.yaml').readAsStringSync();

      for (final path in ['assets/icon/app_icon.png', 'assets/icon/app_icon_foreground.png']) {
        expect(pubspec, contains(path));
        expect(File(path).existsSync(), isTrue, reason: path);
      }
    });
  });

  group('name', () {
    test('the home screen says "TastyLife Driver" on both systems', () {
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
      final plist = File('ios/Runner/Info.plist').readAsStringSync();

      expect(manifest, contains('android:label="TastyLife Driver"'));
      expect(plist, matches(RegExp(r'<key>CFBundleDisplayName</key>\s*<string>TastyLife Driver</string>')));
    });
  });

  group('release signing', () {
    test('a store build is signed with the upload key from android/key.properties', () {
      final gradle = File('android/app/build.gradle.kts').readAsStringSync();

      expect(gradle, contains('rootProject.file("key.properties")'));
      expect(gradle, contains('signingConfigs.getByName("release")'));
      // Without the file it says so rather than quietly shipping a debug build.
      expect(gradle, contains('logger.warn'));
    });

    test('the key and its passwords can never be committed', () {
      final ignored = File('android/.gitignore').readAsLinesSync().map((l) => l.trim()).toSet();

      expect(ignored, containsAll(['key.properties', '**/*.keystore', '**/*.jks']));
    });
  });
}
