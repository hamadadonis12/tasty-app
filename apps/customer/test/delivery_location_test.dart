import 'package:customer/domain/models/customer_models.dart';
import 'package:customer/features/location/pin_map.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/screens/customer/delivery_address_setup_screen.dart';
import 'package:customer/services/location_provider.dart';
import 'package:customer/state/local_store.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// Choosing where the order goes without GPS (audit CA-01), keeping saved
/// addresses on the account (CA-28), and keeping the choice when Android
/// closes the app (CA-20).
void main() {
  late FakeBackend backend;

  setUp(() => backend = FakeBackend());
  tearDown(teardownFakeBackend);

  const dropped = MapPoint(-4.33, 15.31);

  /// A map surface a test can drive: one button stands in for the customer
  /// moving the map under the pin.
  Widget fakeMap(BuildContext context, PinMapRequest request) => Column(
        children: [
          Text('camera ${request.camera.lat},${request.camera.lng}', key: const Key('fake-map-camera')),
          TextButton(
            key: const Key('fake-map-drop'),
            onPressed: () => request.onPinned(dropped),
            child: const Text('drop pin'),
          ),
        ],
      );

  Future<void> pumpPicker(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 1600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(home: DeliveryAddressSetupScreen(mapBuilder: fakeMap)));
    await tester.pump();
  }

  Future<void> tap(WidgetTester tester, Key key) async {
    await tester.ensureVisible(find.byKey(key));
    await tester.tap(find.byKey(key));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 50));
  }

  group('without GPS', () {
    testWidgets('a guest drops a pin and delivers there, and is not told it was saved',
        (tester) async {
      final session = installFakeBackend(backend);
      await session.bootstrap();
      await pumpPicker(tester);

      // Location is switched off on this phone.
      await tap(tester, const Key('address-use-location'));
      expect(find.textContaining('could not read your location'), findsOneWidget);

      await tap(tester, const Key('fake-map-drop'));
      await tester.enterText(find.byKey(const Key('address-line')), 'Near the blue mosque');
      await tester.enterText(find.byKey(const Key('address-notes')), 'Ring twice');
      await tap(tester, const Key('address-confirm'));

      final point = session.deliveryPoint!;
      expect(point.lat, dropped.lat);
      expect(point.lng, dropped.lng);
      expect(point.isSaved, isFalse);
      expect(point.line, 'Near the blue mosque');
      expect(point.instructions, 'Ring twice');

      // Nothing went to an account, and nothing says it did.
      expect(backend.addresses, isEmpty);
      expect(find.text('Address saved'), findsNothing);
      expect(find.byKey(const Key('address-save-to-account')), findsNothing);
      expect(find.byKey(const Key('address-guest-note')), findsOneWidget);
    });

    testWidgets('nothing is chosen until the pin has been put somewhere', (tester) async {
      final session = installFakeBackend(backend);
      await session.bootstrap();
      await pumpPicker(tester);

      // The map opens on a city, which is not anybody's door.
      expect(find.text('camera ${ServiceCity.all.first.centre.lat},${ServiceCity.all.first.centre.lng}'), findsOneWidget);

      await tap(tester, const Key('address-confirm'));

      expect(session.deliveryPoint, isNull);
      expect(find.textContaining('Move the map to put the pin on your door'), findsWidgets);
    });

    testWidgets('the phone\'s location moves the pin, and the customer confirms', (tester) async {
      final session = installFakeBackend(
        backend,
        location: FixedLocationProvider.at(-4.31, 15.29),
      );
      await session.bootstrap();
      await pumpPicker(tester);

      await tap(tester, const Key('address-use-location'));
      // Not chosen yet: only the pin moved.
      expect(session.deliveryPoint, isNull);
      expect(find.text('camera -4.31,15.29'), findsOneWidget);

      await tap(tester, const Key('address-confirm'));
      expect(session.deliveryPoint!.lat, -4.31);
    });
  });

  group('saved addresses (signed in)', () {
    testWidgets('a new pinned address is saved on the account with its label', (tester) async {
      final session = await signedInSession(backend);
      await pumpPicker(tester);

      await tap(tester, const Key('address-add-new'));
      await tap(tester, const Key('fake-map-drop'));
      await tester.enterText(find.byKey(const Key('address-line')), '3 Avenue Kasa-Vubu');
      await tester.enterText(find.byKey(const Key('address-notes')), 'Third floor');
      await tap(tester, const Key('address-label-Work'));
      await tap(tester, const Key('address-confirm'));

      expect(backend.addresses, hasLength(2));
      final added = backend.addresses.last;
      expect(added.address, '3 Avenue Kasa-Vubu');
      expect(added.label, 'Work');
      expect(added.lat, dropped.lat);
      expect(added.lng, dropped.lng);
      expect(added.instructions, 'Third floor');
      expect(session.deliveryPoint!.addressId, added.id);
      expect(find.text('Address saved'), findsOneWidget);
    });

    testWidgets('a signed-in customer can choose a point without saving it', (tester) async {
      final session = await signedInSession(backend);
      await pumpPicker(tester);

      await tap(tester, const Key('address-add-new'));
      await tap(tester, const Key('address-save-to-account'));
      await tap(tester, const Key('fake-map-drop'));
      await tap(tester, const Key('address-confirm'));

      expect(backend.addresses, hasLength(1));
      expect(session.deliveryPoint!.isSaved, isFalse);
      expect(find.text('Address saved'), findsNothing);
    });

    testWidgets('a saved address can be made the default, and deleted', (tester) async {
      final session = await signedInSession(backend);
      backend.addresses.add(
        const CustomerAddress(id: 'address-2', label: 'Work', address: '9 Rue du Port', lat: -4.30, lng: 15.28),
      );
      await session.refreshAddresses();
      await pumpPicker(tester);

      await tap(tester, const Key('address-default-address-2'));
      expect(backend.calls, contains('makeDefault'));
      expect(session.addresses.firstWhere((a) => a.id == 'address-2').isDefault, isTrue);
      expect(session.addresses.firstWhere((a) => a.id == 'address-1').isDefault, isFalse);

      // Deleting the address the order was going to moves it to the default.
      expect(session.deliveryPoint!.addressId, 'address-1');
      await tap(tester, const Key('address-delete-address-1'));
      expect(backend.addresses.map((a) => a.id), ['address-2']);
      expect(session.deliveryPoint!.addressId, 'address-2');

      // And the last one stays: an order has to go somewhere.
      final delete = tester.widget<IconButton>(find.byKey(const Key('address-delete-address-2')));
      expect(delete.onPressed, isNull);
    });
  });

  group('kept when Android closes the app (CA-20)', () {
    test('a guest\'s pinned point comes back on the next launch', () async {
      final memory = MemoryLocalStore();
      final first = installFakeBackend(backend, memory: memory);
      await first.bootstrap();
      await first.useTemporaryPoint(lat: -4.33, lng: 15.31, label: 'Pinned location', line: 'Blue gate');
      await pumpEventQueue();

      teardownFakeBackend();
      final next = installFakeBackend(FakeBackend(), memory: memory);
      await next.bootstrap();

      expect(next.deliveryPoint!.lat, -4.33);
      expect(next.deliveryPoint!.line, 'Blue gate');
      expect(next.deliveryPoint!.isSaved, isFalse);
    });

    test('a customer\'s chosen address wins over the default', () async {
      final memory = MemoryLocalStore();
      backend.token = 'token-abc';
      backend.addresses
        ..add(const CustomerAddress(
            id: 'address-1', label: 'Home', address: 'Home street', lat: -4.31, lng: 15.30, isDefault: true))
        ..add(const CustomerAddress(id: 'address-2', label: 'Work', address: 'Work street', lat: -4.30, lng: 15.28));
      final first = installFakeBackend(backend, memory: memory);
      await first.bootstrap();
      expect(first.deliveryPoint!.addressId, 'address-1');
      await first.selectAddress('address-2');
      await pumpEventQueue();

      final next = installFakeBackend(backend, memory: memory);
      await next.bootstrap();

      expect(next.deliveryPoint!.addressId, 'address-2');
    });

    test('signing out forgets a saved address on the phone too', () async {
      final memory = MemoryLocalStore();
      backend.token = 'token-abc';
      backend.addresses.add(FakeBackend.home);
      final session = installFakeBackend(backend, memory: memory);
      await session.bootstrap();
      expect(session.deliveryPoint!.isSaved, isTrue);
      await pumpEventQueue();
      expect(memory.values, isNotEmpty);

      await session.logout();
      await pumpEventQueue();

      expect(memory.values, isEmpty);
      final next = installFakeBackend(FakeBackend(), memory: memory);
      await next.bootstrap();
      expect(next.deliveryPoint, isNull);
    });

    test('a point is written down without the person who chose it', () {
      const point = DeliveryPoint(lat: -4.3, lng: 15.3, label: 'Home', line: '12 Rue', addressId: 'a-1');
      final json = point.toJson();

      expect(json.keys, unorderedEquals(['lat', 'lng', 'label', 'line', 'address_id', 'instructions']));
      expect(DeliveryPoint.fromJson(json)!.addressId, 'a-1');
      expect(DeliveryPoint.fromJson({'lat': 'x'}), isNull);
    });
  });
}

