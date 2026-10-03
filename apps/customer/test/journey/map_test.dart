import 'dart:io';

import 'package:customer/features/tracking/customer_map.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// The tracking map, and what it refuses to draw.
void main() {
  tearDown(teardownFakeBackend);

  const markers = [
    MapMarker(
      id: 'pickup',
      lat: -4.3167,
      lng: 15.3000,
      label: 'Burger Lab',
      kind: MapMarkerKind.pickup,
    ),
    MapMarker(
      id: 'dropoff',
      lat: -4.3200,
      lng: 15.3100,
      label: '12 Avenue du Commerce',
      kind: MapMarkerKind.dropoff,
    ),
  ];

  testWidgets('without a key it says so, and says the status is still live',
      (tester) async {
    installFakeBackend(FakeBackend());

    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: CustomerMap(markers: markers, configuredOverride: false)),
      ),
    );

    expect(find.byKey(const Key('map-unavailable')), findsOneWidget);
    expect(find.text('Map unavailable in this build'), findsOneWidget);
    // So nobody reads a missing map as a missing order.
    expect(find.textContaining('live from TastyLife'), findsOneWidget);
  });

  testWidgets('a keyed build renders the map surface instead of the fallback',
      (tester) async {
    installFakeBackend(FakeBackend());

    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: CustomerMap(markers: markers, configuredOverride: true)),
      ),
    );

    expect(find.byKey(const Key('map-unavailable')), findsNothing);
  });

  group('camera bounds', () {
    test('frame only the markers that exist', () {
      final bounds = CustomerMap.boundsFor(markers)!;

      expect(bounds.south, -4.32);
      expect(bounds.north, -4.3167);
      expect(bounds.west, 15.3);
      expect(bounds.east, 15.31);
    });

    test('a single marker frames itself rather than a default city view', () {
      final bounds = CustomerMap.boundsFor([markers.first])!;

      expect(bounds.south, bounds.north);
      expect(bounds.west, bounds.east);
    });

    test('no markers means nothing to frame', () {
      // Not Kinshasa by default: a map centred on a city the customer may not
      // be in is a guess dressed as information.
      expect(CustomerMap.boundsFor(const []), isNull);
    });
  });

  group('configuration', () {
    test('no API key is committed anywhere in the app', () {
      final suspicious = <String>[];

      for (final entity in Directory('.').listSync(recursive: true)) {
        if (entity is! File) continue;

        final path = entity.path;

        if (path.contains('/build/') ||
            path.contains('/.dart_tool/') ||
            path.contains('/Pods/') ||
            path.endsWith('.png') ||
            path.endsWith('.jpg') ||
            path.endsWith('.ttf')) {
          continue;
        }

        if (!path.endsWith('.dart') &&
            !path.endsWith('.plist') &&
            !path.endsWith('.xml') &&
            !path.endsWith('.gradle') &&
            !path.endsWith('.kts') &&
            !path.endsWith('.xcconfig') &&
            !path.endsWith('.properties')) {
          continue;
        }

        final contents = entity.readAsStringSync();

        // Google API keys begin AIza and are 39 characters. A key committed
        // here would be extractable from every build ever shipped.
        if (RegExp(r'AIza[0-9A-Za-z_\-]{35}').hasMatch(contents)) {
          suspicious.add(path);
        }
      }

      expect(suspicious, isEmpty, reason: 'a Google API key is committed in: $suspicious');
    });

    test('the example configuration files are committed, empty', () {
      for (final path in [
        'android/local.properties.example',
        'ios/Flutter/Maps.xcconfig.example',
      ]) {
        final file = File(path);
        expect(file.existsSync(), isTrue, reason: 'missing $path');
        expect(
          RegExp(r'AIza').hasMatch(file.readAsStringSync()),
          isFalse,
          reason: '$path carries a real key',
        );
      }
    });

    test('the real key files are git-ignored', () {
      final ignore = File('.gitignore').readAsStringSync();
      final androidIgnore = File('android/.gitignore').readAsStringSync();

      expect(ignore, contains('Maps.xcconfig'));
      expect(androidIgnore + ignore, contains('local.properties'));
    });
  });
}
