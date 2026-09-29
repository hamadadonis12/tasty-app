import 'package:driver/app/app_config.dart';
import 'package:driver/services/location_service.dart';
import 'package:flutter_test/flutter_test.dart';

/// The development affordances must be unreachable without a development build.
///
/// Two exist: a fixed location when the device reports none, and an automatic
/// sign-in. Both are genuinely useful - the simulator often has no GPS and
/// cannot be driven by tap - and both would be serious if they survived into a
/// release. Each is gated at build time rather than by a setting, and this is
/// what checks the gate.
void main() {
  group('simulated location', () {
    test('is off by default', () {
      const config = AppConfig(
        apiBaseUrl: 'https://api.example',
        developmentTools: false,
        simulateLocation: false,
      );

      expect(config.allowsSimulatedLocation, isFalse);
    });

    test('requires an explicit build flag', () {
      const production = AppConfig(
        apiBaseUrl: 'https://api.example',
        developmentTools: true,
        simulateLocation: false,
      );

      // Development tools alone are not enough: inventing a driver's position
      // is a separate decision from unlocking a component gallery.
      expect(production.allowsSimulatedLocation, isFalse);
    });
  });

  group('development sign-in', () {
    test('is off by default', () {
      const config = AppConfig(
        apiBaseUrl: 'https://api.example',
        developmentTools: false,
        simulateLocation: false,
      );

      expect(config.hasDevelopmentSignIn, isFalse);
    });

    test('credentials alone do not enable it', () {
      const config = AppConfig(
        apiBaseUrl: 'https://api.example',
        developmentTools: false,
        simulateLocation: false,
        developmentIdentifier: '+243900000001',
        developmentPassword: 'whatever',
      );

      // So a build that somehow carried the defines still cannot sign itself
      // in without the development flag.
      expect(config.hasDevelopmentSignIn, isFalse);
    });

    test('the development flag alone does not enable it either', () {
      const config = AppConfig(
        apiBaseUrl: 'https://api.example',
        developmentTools: true,
        simulateLocation: false,
      );

      expect(config.hasDevelopmentSignIn, isFalse);
    });

    test('all three together enable it', () {
      const config = AppConfig(
        apiBaseUrl: 'http://127.0.0.1:8000/api/v1',
        developmentTools: true,
        simulateLocation: true,
        developmentIdentifier: '+243900000001',
        developmentPassword: 'tastylife-demo-only',
      );

      expect(config.hasDevelopmentSignIn, isTrue);
    });
  });

  group('the development location override', () {
    test('takes precedence over whatever the device reports', () async {
      const config = AppConfig(
        apiBaseUrl: 'http://127.0.0.1:8000/api/v1',
        developmentTools: true,
        simulateLocation: true,
      );

      final service = GeolocatorLocationService(config: config);
      final reading = await service.current();

      /*
       * It has to win rather than merely fill a gap. The simulator reports a
       * location of its own - Apple's campus - so an override that only
       * applied when the device returned nothing never fired, and the driver
       * was dispatched against a position in California.
       */
      expect(reading.availability, LocationAvailability.ready);
      expect(reading.position!.isSimulated, isTrue);
      expect(reading.position!.lat, closeTo(-4.3167, 0.001));
      expect(reading.position!.lng, closeTo(15.3, 0.001));
    });
  });

  group('the defaults a release build gets', () {
    test('nothing is unlocked without a dart-define', () {
      // fromEnvironment with no defines - which is what a plain
      // `flutter build ipa` produces.
      final config = AppConfig.fromEnvironment();

      expect(config.developmentTools, isFalse);
      expect(config.allowsSimulatedLocation, isFalse);
      expect(config.hasDevelopmentSignIn, isFalse);

      // And no credential is compiled in.
      expect(config.developmentIdentifier, isEmpty);
      expect(config.developmentPassword, isEmpty);
    });

    test('no developer machine address is baked into the default', () {
      final config = AppConfig.fromEnvironment();

      // The default is loopback, which is wrong everywhere except a
      // simulator - deliberately, so a build that forgot to set the URL fails
      // loudly rather than quietly pointing at someone's laptop.
      expect(config.apiBaseUrl, startsWith('http://127.0.0.1'));
      expect(config.apiBaseUrl, isNot(matches(RegExp(r'192\.168|10\.\d+\.\d+\.\d+'))));
    });
  });
}
