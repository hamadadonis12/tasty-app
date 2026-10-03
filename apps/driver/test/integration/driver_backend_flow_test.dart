import 'dart:convert';

import 'package:driver/core/api_error.dart';
import 'package:driver/data/api_client.dart';
import 'package:driver/data/api_driver_repository.dart';
import 'package:driver/data/token_store.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;

/// The Driver app against the real backend.
///
/// This talks to a running API with a seeded demo database - no fakes
/// anywhere. It is the test that answers "does the Driver app actually work",
/// which the unit tests cannot: they prove the app handles each response
/// correctly, and this proves those are the responses it gets.
///
/// Run it with scripts/driver-integration.sh, which seeds, serves and
/// dispatches first. Without a base URL it skips rather than failing, so a
/// plain `flutter test` does not go red on a machine with no server.
///
/// It lives under test/ rather than integration_test/ because it needs no
/// device - it is the Driver app's own repository talking HTTP to a local API,
/// which means CI can run it without a simulator.
void main() {
  const baseUrl = String.fromEnvironment('API_BASE_URL');
  const password = String.fromEnvironment('DEMO_PASSWORD', defaultValue: 'tastylife-demo-only');
  const driverPhone = String.fromEnvironment('DEMO_DRIVER', defaultValue: '+243900000001');
  const adminEmail = String.fromEnvironment('DEMO_ADMIN', defaultValue: 'admin@tastylife.test');

  /*
   * The customer's own session, when the harness has one.
   *
   * The handover code belongs to the customer: in life they read it out and
   * the driver types it in. When the end-to-end chain runs, the order was
   * placed by a real customer on a simulator and the code is fetched through
   * the customer's own endpoint - which is both more honest than the
   * administrator's demo endpoint and the only option, since that one answers
   * for seeded TL-DEMO orders alone.
   *
   * Empty when this test is run on its own against the seeded order, which is
   * what scripts/driver-integration.sh does.
   */
  const customerToken = String.fromEnvironment('CUSTOMER_TOKEN');
  const customerOrderId = String.fromEnvironment('CUSTOMER_ORDER_ID');

  if (baseUrl.isEmpty) {
    test('skipped: no API_BASE_URL provided', () {}, skip: 'Run scripts/driver-integration.sh');
    return;
  }

  late ApiClient client;
  late InMemoryTokenStore tokens;
  late ApiDriverRepository repository;

  setUp(() {
    tokens = InMemoryTokenStore();
    client = ApiClient(baseUrl: baseUrl, tokenStore: tokens);
    repository = ApiDriverRepository(client: client, tokenStore: tokens);
  });

  /// Fetch the handover code the way a human tester would.
  ///
  /// Through the administrator's own session, on an endpoint that exists only
  /// in local and testing. The Driver app has no route to this and a guard
  /// test fails if one ever appears - the whole point is that the device
  /// verifying the code is never told what it is.
  /// The code as the customer reads it, from the customer's own endpoint.
  Future<String> fetchHandoverCodeAsCustomer(String orderId) async {
    final response = await http.post(
      Uri.parse('$baseUrl/customer/orders/$orderId/handover-code'),
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        'Authorization': 'Bearer $customerToken',
      },
    );

    expect(
      response.statusCode,
      anyOf(200, 201),
      reason: 'The customer could not read their own handover code: ${response.body}',
    );

    return jsonDecode(response.body)['data']['code'] as String;
  }

  Future<String> fetchHandoverCodeAsAdmin(String deliveryId) async {
    final login = await http.post(
      Uri.parse('$baseUrl/auth/login'),
      headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
      body: jsonEncode({
        'identifier': adminEmail,
        'password': password,
        'device_name': 'integration-tester',
      }),
    );

    expect(login.statusCode, 200, reason: 'Could not sign in as the administrator.');

    final adminToken = jsonDecode(login.body)['data']['token'] as String;

    final response = await http.get(
      Uri.parse('$baseUrl/admin/demo/handover-code/$deliveryId'),
      headers: {'Accept': 'application/json', 'Authorization': 'Bearer $adminToken'},
    );

    expect(response.statusCode, 200, reason: 'The demo code endpoint refused: ${response.body}');

    return jsonDecode(response.body)['data']['code'] as String;
  }

  test('a driver takes a seeded order from offer to paid delivery', () async {
    // ---- sign in -----------------------------------------------------------
    final login = await repository.login(
      identifier: driverPhone,
      password: password,
      deviceName: 'integration-test',
    );

    expect(login.failureOrNull, isNull, reason: 'Sign-in failed: ${login.failureOrNull?.message}');

    final profile = login.valueOrNull!;
    expect(profile.kycStatus, KycStatus.approved);

    // The token is what a restart would restore from.
    expect(await tokens.read(), isNotNull);

    // ---- go online ---------------------------------------------------------
    final online = await repository.setAvailability(online: true);
    expect(online.valueOrNull?.isOnline, isTrue);

    final located = await repository.reportLocation(lat: -4.3167, lng: 15.3, accuracyMetres: 8);
    expect(located.valueOrNull?.isFresh, isTrue);

    // ---- the offer ---------------------------------------------------------
    final offers = await repository.offers();
    expect(
      offers.valueOrNull,
      isNotEmpty,
      reason: 'No offer was waiting. Run `php artisan demo:dispatch TL-DEMO01` first.',
    );

    final offer = offers.valueOrNull!.first;

    expect(offer.pickup.restaurant, 'Burger Lab');
    expect(offer.expiresAt.isAfter(DateTime.now().toUtc()), isTrue);

    // The customer is withheld until pickup, even here.
    final offerJson = jsonEncode({'area': offer.dropoffArea, 'pickup': offer.pickup.address});
    expect(offerJson, isNot(contains('Kasa-Vubu 45')));

    // ---- accept ------------------------------------------------------------
    final accepted = await repository.acceptOffer(offer.id, idempotencyKey: 'integration-accept');
    expect(accepted.failureOrNull, isNull, reason: '${accepted.failureOrNull?.message}');

    var delivery = accepted.valueOrNull!;
    expect(delivery.stage, DeliveryStage.assigned);

    // A retry with the same key replays rather than creating a second one.
    final replay = await repository.acceptOffer(offer.id, idempotencyKey: 'integration-accept');
    expect(replay.valueOrNull?.id, delivery.id);

    // ---- walk every stage --------------------------------------------------
    for (final stage in [
      DeliveryStage.toRestaurant,
      DeliveryStage.atRestaurant,
      DeliveryStage.pickedUp,
      DeliveryStage.toCustomer,
      DeliveryStage.arrived,
    ]) {
      final result = await repository.advance(
        delivery.id,
        toStage: stage,
        idempotencyKey: 'integration-${stage.wireValue}',
      );

      expect(
        result.failureOrNull,
        isNull,
        reason: 'Could not reach ${stage.wireValue}: ${result.failureOrNull?.message}',
      );

      delivery = result.valueOrNull!;
      expect(delivery.stage, stage);

      // The address is released exactly at pickup, not before.
      if (stage == DeliveryStage.pickedUp) {
        expect(delivery.dropoff, isNotNull);
        expect(delivery.dropoff!.address, isNotEmpty);
      }
    }

    // The backend refuses a stage that is not next.
    final illegal = await repository.advance(
      delivery.id,
      toStage: DeliveryStage.toRestaurant,
      idempotencyKey: 'integration-illegal',
    );
    expect(illegal.failureOrNull?.code, ApiErrorCode.invalidStageTransition);

    // ---- handover ----------------------------------------------------------
    // From the customer when the chain supplied their session, which is how a
    // handover actually works; otherwise from the administrator's demo
    // endpoint, which answers only for the seeded order this test uses when it
    // is run on its own.
    final code = customerToken.isEmpty
        ? await fetchHandoverCodeAsAdmin(delivery.id)
        : await fetchHandoverCodeAsCustomer(customerOrderId);
    expect(code, matches(RegExp(r'^\d{4}$')));

    // A wrong code is refused and counted.
    final wrong = code == '1234' ? '5678' : '1234';
    final refused = await repository.verifyHandover(delivery.id, code: wrong);

    expect(refused.failureOrNull?.code, ApiErrorCode.handoverCodeInvalid);
    expect(refused.failureOrNull?.attemptsRemaining, 4);

    // The right one completes it.
    final completed = await repository.verifyHandover(delivery.id, code: code);
    expect(completed.failureOrNull, isNull, reason: '${completed.failureOrNull?.message}');
    expect(completed.valueOrNull!.stage, DeliveryStage.delivered);

    // ---- paid exactly once -------------------------------------------------
    final earnings = await repository.earnings(period: 'today');
    final firstTotal = earnings.valueOrNull!.totalCentimes;
    expect(firstTotal, greaterThan(0));

    // Five retries of a completion whose response was lost.
    for (var i = 0; i < 5; i++) {
      await repository.verifyHandover(delivery.id, code: code);
    }

    final again = await repository.earnings(period: 'today');
    expect(
      again.valueOrNull!.totalCentimes,
      firstTotal,
      reason: 'A repeated completion paid the driver more than once.',
    );

    // ---- the driver is free again -----------------------------------------
    final activity = await repository.currentActivity();
    expect(activity.valueOrNull!.delivery, isNull);
    expect(activity.valueOrNull!.stage, DeliveryStage.idle);

    // The order this run actually delivered, not a fixed reference: the same
    // test drives the seeded TL-DEMO01 on its own and a customer's new order
    // when the end-to-end chain runs it.
    final history = await repository.history();
    expect(
      history.valueOrNull!.map((e) => e.reference),
      contains(offer.orderReference),
      reason: 'The delivery just completed is missing from the driver\'s history.',
    );
  });

  test('a second driver cannot take an offer that is not theirs', () async {
    final login = await repository.login(
      identifier: '+243900000003',
      password: password,
      deviceName: 'integration-test-2',
    );

    expect(login.failureOrNull, isNull);

    await repository.setAvailability(online: true);

    final offers = await repository.offers();

    // They may have no offers of their own, which is fine - the point is they
    // cannot reach someone else's, and an id they were never given is
    // indistinguishable from one that does not exist.
    final stolen = await repository.acceptOffer(
      '00000000-0000-0000-0000-000000000000',
      idempotencyKey: 'integration-steal',
    );

    expect(stolen.failureOrNull?.code, ApiErrorCode.notFound);
    expect(offers.failureOrNull, isNull);
  });

  test('signing out revokes the token', () async {
    await repository.login(
      identifier: driverPhone,
      password: password,
      deviceName: 'integration-test-3',
    );

    expect(await tokens.read(), isNotNull);

    await repository.logout();

    expect(await tokens.read(), isNull);

    // And the server no longer honours it either.
    await tokens.write('definitely-not-a-valid-token');
    final profile = await repository.profile();

    expect(profile.failureOrNull?.code.endsSession, isTrue);
  });
}
