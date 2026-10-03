import 'package:driver/data/api_client.dart';
import 'package:driver/data/api_driver_repository.dart';
import 'package:driver/data/token_store.dart';
import 'package:flutter_test/flutter_test.dart';

/// A driver starting a shift, through the Driver app's own code.
///
/// Separate from the full flow test because of *when* it has to happen.
/// Dispatch chooses from drivers who are online with a position fresh enough
/// to trust, measured at the moment it runs - so a driver who comes online
/// afterwards is not retroactively offered anything. In the end-to-end proof
/// the order is placed on a phone, prepared in the portal and dispatched from
/// the console, which takes minutes; by then the seeded positions are stale
/// and dispatch correctly finds nobody.
///
/// That is not a bug, it is the system working. It does mean the demo has to
/// put a driver on shift before dispatch, which is also what happens in real
/// life: the rider's app is open and sending a heartbeat before the order
/// exists.
void main() {
  const baseUrl = String.fromEnvironment('API_BASE_URL');
  const password = String.fromEnvironment('DEMO_PASSWORD', defaultValue: 'tastylife-demo-only');
  const driverPhone = String.fromEnvironment('DEMO_DRIVER', defaultValue: '+243900000001');

  if (baseUrl.isEmpty) {
    test('skipped: no API_BASE_URL provided', () {}, skip: 'Run scripts/demo/end-to-end.sh');
    return;
  }

  test('a driver comes on shift and becomes visible to dispatch', () async {
    final tokens = InMemoryTokenStore();
    final repository = ApiDriverRepository(
      client: ApiClient(baseUrl: baseUrl, tokenStore: tokens),
      tokenStore: tokens,
    );

    final login = await repository.login(
      identifier: driverPhone,
      password: password,
      deviceName: 'demo-proof',
    );
    expect(login.failureOrNull, isNull, reason: '${login.failureOrNull?.message}');

    final online = await repository.setAvailability(online: true);
    expect(online.valueOrNull?.isOnline, isTrue);

    // The Gombe branch, which is where the demo's orders come from.
    final located = await repository.reportLocation(lat: -4.3167, lng: 15.3, accuracyMetres: 8);

    expect(
      located.valueOrNull?.isFresh,
      isTrue,
      reason: 'The server does not consider this position fresh, so dispatch will skip the driver.',
    );
  });
}
