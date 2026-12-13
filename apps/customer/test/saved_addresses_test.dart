import 'package:customer/domain/repositories/customer_repositories.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:customer/state/app_state.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// Saved addresses belong to the account, not to the device.
///
/// They used to be a seeded list of two that every install began with, which
/// meant a brand-new customer opened the app already "living" somewhere. Now
/// there are none until somebody signs in and saves one, and every change goes
/// to the backend - because the copy that matters is the one the driver is
/// given.
void main() {
  late FakeBackend backend;

  setUp(() => backend = FakeBackend());
  tearDown(teardownFakeBackend);

  test('a guest has none, and none are invented', () async {
    final session = installFakeBackend(backend);
    await session.bootstrap();

    expect(session.addresses, isEmpty);
    expect(AppState.instance.addresses, isEmpty);
    expect(AppState.instance.selectedAddressId, isNull);
  });

  test('a signed-in customer delivers to their default address', () async {
    final session = await signedInSession(backend, addressLine: '12 Avenue du Commerce');

    expect(session.addresses, hasLength(1));
    expect(session.deliveryPoint!.isSaved, isTrue);
    expect(AppState.instance.addressLine, '12 Avenue du Commerce');
  });

  test('adding an address saves it and delivers there', () async {
    final session = await signedInSession(backend);

    final added = await session.addAddress(
      const AddressDraft(
        address: '3 Avenue Kasa-Vubu',
        lat: -4.317,
        lng: 15.301,
        label: 'Work',
      ),
    );

    expect(added.isSuccess, isTrue);
    expect(session.addresses, hasLength(2));
    expect(session.deliveryPoint!.line, '3 Avenue Kasa-Vubu');
  });

  test('a new default address takes the flag off the old one', () async {
    final session = await signedInSession(backend);
    expect(session.addresses.single.isDefault, isTrue);

    await session.addAddress(
      const AddressDraft(address: '3 Avenue Kasa-Vubu', lat: -4.317, lng: 15.301, label: 'Work'),
    );

    expect(session.addresses, hasLength(2));
    expect(session.addresses.where((a) => a.isDefault).map((a) => a.address), ['3 Avenue Kasa-Vubu']);
  });

  test('choosing a different address changes where the order goes', () async {
    final session = await signedInSession(backend);
    await session.addAddress(
      const AddressDraft(address: '3 Avenue Kasa-Vubu', lat: -4.317, lng: 15.301, label: 'Work'),
    );

    await session.selectAddress('address-1');

    expect(session.deliveryPoint!.addressId, 'address-1');
  });

  test('an unknown id is ignored rather than blanking the header', () async {
    final session = await signedInSession(backend, addressLine: '12 Avenue du Commerce');

    await session.selectAddress('address-that-does-not-exist');

    expect(AppState.instance.addressLine, '12 Avenue du Commerce');
  });

  test('editing an address sends the change to the backend', () async {
    final session = await signedInSession(backend);

    final ok = await AppState.instance.updateAddress(
      'address-1',
      label: 'Office',
      line: '99 Rue du Port',
    );

    expect(ok, isTrue);
    expect(session.addresses.single.address, '99 Rue du Port');
    // And the header follows, because that is where the order is going.
    expect(AppState.instance.addressLine, '99 Rue du Port');
  });

  test('a guest cannot save or edit an address', () async {
    installFakeBackend(backend);

    expect(await AppState.instance.addAddress(label: 'Home', line: 'Anywhere'), isFalse);
    expect(await AppState.instance.updateAddress('address-1', line: 'Anywhere'), isFalse);
  });

  test('an address cannot be saved without coordinates to deliver to', () async {
    // Signed in, but nothing saved yet and no location chosen - the state a
    // customer is in immediately after registering without an address.
    backend.token = 'token-abc';
    final session = installFakeBackend(backend);
    await session.bootstrap();

    expect(session.isAuthenticated, isTrue);
    expect(session.hasDeliveryPoint, isFalse);

    // A street line alone finds nobody, so this refuses rather than saving an
    // address at a guessed position.
    expect(await AppState.instance.addAddress(label: 'Home', line: 'Somewhere'), isFalse);

    // A point the app picked, or the test location, is not where the
    // customer lives (staging QA R2, P6): still refused.
    await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Here');
    expect(await AppState.instance.addAddress(label: 'Home', line: 'Somewhere'), isFalse);
    await session.useTemporaryPoint(lat: -4.3175, lng: 15.3008, label: DeliveryPoint.testLocation);
    expect(await AppState.instance.addAddress(label: 'Home', line: 'Somewhere'), isFalse);

    // With the phone's own location, or a pin, the same call succeeds.
    await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: DeliveryPoint.currentLocation);
    expect(await AppState.instance.addAddress(label: 'Home', line: 'Somewhere'), isTrue);
  });

  test('the last address cannot be deleted', () async {
    await signedInSession(backend);

    // An order has to go somewhere.
    expect(await AppState.instance.deleteAddress('address-1'), isFalse);
  });
}
