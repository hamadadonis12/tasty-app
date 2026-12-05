import 'package:customer/api/app_config.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/l10n/tr.dart';
import 'package:customer/services/location_provider.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// The test location a TestFlight build can be given
/// (--dart-define=CUSTOMER_SIMULATE_LOCATION=true).
///
/// A tester outside Kinshasa would otherwise be shown no restaurants at all.
/// It must never be on unless a build asks for it, and it must never pass
/// for the phone's own location.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  CustomerSession sessionWith({required LocationProvider location, bool chooseLocationOnStart = false}) {
    final backend = FakeBackend();
    return CustomerSession(
      auth: FakeAuthRepository(backend),
      discovery: FakeDiscoveryRepository(backend),
      ordering: FakeOrderingRepository(backend),
      loyalty: FakeLoyaltyRepository(backend),
      location: location,
      chooseLocationOnStart: chooseLocationOnStart,
    );
  }

  Future<void> settle() async {
    for (var i = 0; i < 10; i++) {
      await Future<void>.delayed(Duration.zero);
    }
  }

  test('is off unless a build turns it on', () {
    const config = AppConfig(
      apiBaseUrl: 'https://api.example.test/api/v1',
      showSimulatedOtp: false,
      developmentTools: false,
    );
    expect(config.simulateLocation, isFalse);
    expect(AppConfig.fromEnvironment().simulateLocation, isFalse);
  });

  test('a test build starts in Gombe, says so, and shows who delivers there', () async {
    final session = sessionWith(
      location: const SimulatedLocationProvider(),
      chooseLocationOnStart: true,
    );

    await session.bootstrap();
    await settle();

    final point = session.deliveryPoint;
    expect(point, isNotNull);
    expect(point!.lat, SimulatedLocationProvider.gombe.lat);
    expect(point.lng, SimulatedLocationProvider.gombe.lng);
    expect(point.label, tr('Test location (Gombe, Kinshasa)'));
    expect(point.line, tr('Simulated for testing, not your phone’s location'));
    expect(session.restaurants, isNotEmpty);
  });

  test("the phone's real location is still called that", () async {
    final session = sessionWith(location: FixedLocationProvider.at(-4.3167, 15.3));

    await session.bootstrap();
    expect(session.deliveryPoint, isNull, reason: 'nothing is chosen for a guest at launch');

    await session.useCurrentLocation();
    expect(session.deliveryPoint!.label, tr('Current location'));
  });
}
