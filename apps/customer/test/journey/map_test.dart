import 'dart:io';

import 'package:customer/features/tracking/customer_map.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';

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

  testWidgets('without a key it shows the places as text, with no developer words',
      (tester) async {
    installFakeBackend(FakeBackend());

    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: CustomerMap(markers: markers, configuredOverride: false)),
      ),
    );

    expect(find.byKey(const Key('map-unavailable')), findsOneWidget);
    // The restaurant and the address, plainly (customer app audit P0 item 8).
    expect(find.text('Burger Lab'), findsOneWidget);
    expect(find.text('12 Avenue du Commerce'), findsOneWidget);
    // Nothing about builds or keys, and no crash.
    expect(find.textContaining('build'), findsNothing);
    expect(find.textContaining('key'), findsNothing);
    expect(find.textContaining('Google'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('a keyed build renders a real map, not a placeholder',
      (tester) async {
    installFakeBackend(FakeBackend());

    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: CustomerMap(markers: markers, configuredOverride: true)),
      ),
    );

    expect(find.byKey(const Key('map-unavailable')), findsNothing);
    // The actual Google Maps widget, not a stand-in that looks like one.
    expect(find.byKey(const Key('map-google')), findsOneWidget);
    expect(find.byType(GoogleMap), findsOneWidget);
  });

  testWidgets('with nothing to show yet it waits instead of opening on 0,0 (CA-35)',
      (tester) async {
    installFakeBackend(FakeBackend());

    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: CustomerMap(markers: [], configuredOverride: true)),
      ),
    );

    expect(find.byKey(const Key('map-waiting')), findsOneWidget);
    expect(find.byType(GoogleMap), findsNothing);
  });

  testWidgets('the real map is given the backend markers and no route',
      (tester) async {
    installFakeBackend(FakeBackend());

    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: CustomerMap(markers: markers, configuredOverride: true)),
      ),
    );

    final map = tester.widget<GoogleMap>(find.byType(GoogleMap));

    expect(map.markers, hasLength(2));
    // A route between two points is a guess about which streets a driver will
    // take, and there is no routing provider to ask.
    expect(map.polylines, isEmpty);
    // The customer's own position is not the subject here; the order is.
    expect(map.myLocationEnabled, isFalse);
  });

  testWidgets('a new driver position reaches the map', (tester) async {
    installFakeBackend(FakeBackend());

    Widget withMarkers(List<MapMarker> m) => MaterialApp(
          home: Scaffold(body: CustomerMap(markers: m, configuredOverride: true)),
        );

    await tester.pumpWidget(withMarkers(markers));
    expect(tester.widget<GoogleMap>(find.byType(GoogleMap)).markers, hasLength(2));

    await tester.pumpWidget(
      withMarkers([
        ...markers,
        const MapMarker(
          id: 'driver',
          lat: -4.3180,
          lng: 15.3050,
          label: 'Papy',
          kind: MapMarkerKind.driver,
        ),
      ]),
    );

    final map = tester.widget<GoogleMap>(find.byType(GoogleMap));
    expect(map.markers, hasLength(3));
    expect(
      map.markers.map((m) => m.markerId.value),
      containsAll(['pickup', 'dropoff', 'driver']),
    );
  });

  group('markers', () {
    test('each kind is distinguishable without reading the label', () {
      final converted = CustomerMap.markersFor(markers);

      expect(converted.map((m) => m.markerId.value), ['pickup', 'dropoff']);

      // A role and a name, so a tapped marker and a screen reader each say
      // which of the three this is.
      final pickup = converted.firstWhere((m) => m.markerId.value == 'pickup');
      expect(pickup.infoWindow.title, 'Restaurant');
      expect(pickup.infoWindow.snippet, 'Burger Lab');

      final dropoff = converted.firstWhere((m) => m.markerId.value == 'dropoff');
      expect(dropoff.infoWindow.title, 'Your address');
    });

    test('the three kinds have three different hues', () {
      final hues = MapMarkerKind.values.map((k) => k.hue).toSet();

      expect(hues, hasLength(3));
    });

    test('positions come across exactly, not rounded onto a grid', () {
      final converted = CustomerMap.markersFor(markers).toList();

      expect(converted.first.position.latitude, -4.3167);
      expect(converted.first.position.longitude, 15.3);
    });

    test('no markers means no markers - not a default pin', () {
      expect(CustomerMap.markersFor(const []), isEmpty);
    });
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
      // Local Firebase and Maps files stay on the machine and out of git.
      // `git ls-files` from this package lists paths relative to it.
      final tracked = (Process.runSync('git', ['ls-files']).stdout as String)
          .split('\n')
          .where((p) => p.isNotEmpty)
          .toSet();

      for (final entity in Directory('.').listSync(recursive: true)) {
        if (entity is! File) continue;

        final path = entity.path;
        final relative = path.startsWith('./') ? path.substring(2) : path;
        if (!tracked.contains(relative)) continue;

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

    test('the configured path has no placeholder left to fall back to', () {
      final source = File('lib/features/tracking/customer_map.dart').readAsStringSync();

      // The configured branch used to render a stand-in that counted markers.
      // It looked like progress and was not a map.
      expect(source, isNot(contains('_Placeholder')));
      expect(source, contains('GoogleMap('));

      // And the fallback is still there for a build with no key.
      expect(source, contains('_Unavailable'));
    });

    test('the native wiring the documentation describes exists', () {
      final gradle = File('android/app/build.gradle.kts').readAsStringSync();
      final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
      final appDelegate = File('ios/Runner/AppDelegate.swift').readAsStringSync();
      final plist = File('ios/Runner/Info.plist').readAsStringSync();

      // Android: read from local.properties, injected as a placeholder.
      expect(gradle, contains('local.properties'));
      expect(gradle, contains('manifestPlaceholders["googleMapsApiKey"]'));
      expect(manifest, contains('com.google.android.geo.API_KEY'));
      expect(manifest, contains(r'${googleMapsApiKey}'));

      // iOS: the key reaches the native target, and is only used if present.
      expect(plist, contains('GoogleMapsApiKey'));
      expect(appDelegate, contains('GMSServices.provideAPIKey'));
      expect(appDelegate, contains('!key.isEmpty'));

      for (final config in ['ios/Flutter/Debug.xcconfig', 'ios/Flutter/Release.xcconfig']) {
        expect(
          File(config).readAsStringSync(),
          contains('Maps.xcconfig'),
          reason: '$config does not include the key configuration',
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
