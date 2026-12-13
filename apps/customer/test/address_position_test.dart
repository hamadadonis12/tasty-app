import 'package:customer/domain/models/customer_models.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/screens/customer/delivery_address_setup_screen.dart';
import 'package:customer/services/location_provider.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// Staging QA R2 and P6: with no map, a typed address took whatever position
/// the app was using, so "barsa" was saved on the Gombe test spot and a
/// driver would have gone there. Until there is a Maps key an address needs
/// "Use my location" (or a pin, with a map); the test location is never
/// used silently.
void main() {
  late FakeBackend backend;

  setUp(() => backend = FakeBackend());
  tearDown(teardownFakeBackend);

  /// No mapBuilder and no Maps key: the plain "map not available" box.
  Future<void> pumpAdd(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(const MaterialApp(home: DeliveryAddressSetupScreen(addNew: true)));
    await tester.pump();
  }

  Future<void> tap(WidgetTester tester, Key key) async {
    await tester.ensureVisible(find.byKey(key));
    await tester.tap(find.byKey(key));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 50));
  }

  test('only the phone\'s location or a pin counts as a real position', () {
    DeliveryPoint at(String label) => DeliveryPoint(lat: -4.3, lng: 15.3, label: label);

    expect(at(DeliveryPoint.currentLocation).isLocatedOrPinned, isTrue);
    expect(at(DeliveryPoint.pinnedLocation).isLocatedOrPinned, isTrue);
    expect(at(DeliveryPoint.testLocation).isLocatedOrPinned, isFalse);
    expect(at(DeliveryPoint.testLocation).isTestLocation, isTrue);
    expect(at('Gombe').isLocatedOrPinned, isFalse);
  });

  testWidgets('without a map, a typed address is not saved at the position in use', (tester) async {
    final session = await signedInSession(backend);
    await pumpAdd(tester);

    // A city to jump to means nothing without a map to look at.
    expect(find.byKey(const Key('address-city-Kinshasa')), findsNothing);

    await tester.enterText(find.byKey(const Key('address-line')), 'barsa');
    await tap(tester, const Key('address-confirm'));

    expect(backend.addresses, hasLength(1), reason: 'nothing new was saved');
    expect(session.deliveryPoint!.addressId, 'address-1');
    expect(find.textContaining('Use my location'), findsWidgets);
  });

  testWidgets('the test location is said out loud before an address is saved there', (tester) async {
    final session = await signedInSession(backend, location: const SimulatedLocationProvider());
    await session.useCurrentLocation();
    expect(session.deliveryPoint!.isTestLocation, isTrue);
    await pumpAdd(tester);

    await tester.enterText(find.byKey(const Key('address-line')), 'barsa');
    await tap(tester, const Key('address-confirm'));
    expect(find.byKey(const Key('address-test-location-dialog')), findsOneWidget);

    await tester.tap(find.text('Cancel'));
    await tester.pumpAndSettle();
    expect(backend.addresses, hasLength(1));

    await tap(tester, const Key('address-confirm'));
    await tester.tap(find.byKey(const Key('address-test-location-save')));
    await tester.pumpAndSettle();
    expect(backend.addresses, hasLength(2));
    // A real address now: the test location is no longer what is used.
    expect(session.deliveryPoint!.isTestLocation, isFalse);
    expect(session.deliveryPoint!.addressId, backend.addresses.last.id);
  });

  testWidgets('"Use my location" gives the new address its own position', (tester) async {
    final session = await signedInSession(backend, location: FixedLocationProvider.at(-4.335, 15.305));
    await pumpAdd(tester);

    await tester.enterText(find.byKey(const Key('address-line')), 'barsa');
    await tap(tester, const Key('address-use-location'));
    await tap(tester, const Key('address-confirm'));

    expect(backend.addresses.last.address, 'barsa');
    expect(backend.addresses.last.lat, -4.335);
    expect(session.deliveryPoint!.addressId, backend.addresses.last.id);
  });

  testWidgets('a saved address sitting on the test spot has to be placed again', (tester) async {
    final session = await signedInSession(backend);
    backend.addresses.add(CustomerAddress(
      id: 'address-barsa',
      label: 'Home',
      address: 'barsa',
      lat: SimulatedLocationProvider.gombe.lat,
      lng: SimulatedLocationProvider.gombe.lng,
    ));
    await session.refreshAddresses();
    await tester.binding.setSurfaceSize(const Size(390, 1600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(const MaterialApp(home: DeliveryAddressSetupScreen(editAddressId: 'address-barsa')));
    await tester.pump();

    await tap(tester, const Key('address-confirm'));

    expect(find.text('Address saved'), findsNothing);
    expect(find.textContaining('Use my location'), findsWidgets);
  });
}
