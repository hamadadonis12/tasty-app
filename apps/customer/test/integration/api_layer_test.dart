import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/api/api_error.dart';
import 'package:customer/data/api_customer_repositories.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// The layer between the app and /api/v1.
///
/// Tested against a fake transport rather than a live server, so these run
/// anywhere and fail for one reason only: the app and the API disagreeing
/// about the contract.
void main() {
  /// Records what the app actually put on the wire.
  late List<http.Request> sent;

  MockClient respond(int status, Object body) {
    return MockClient((request) async {
      sent.add(request);
      return http.Response(
        body is String ? body : jsonEncode(body),
        status,
        headers: {'content-type': 'application/json'},
      );
    });
  }

  ApiClient clientWith(
    MockClient http_, {
    TokenStore? tokens,
    void Function()? onSessionEnded,
    void Function()? onAccountSuspended,
  }) {
    return ApiClient(
      baseUrl: 'https://example.test/api/v1',
      tokenStore: tokens ?? InMemoryTokenStore(),
      httpClient: http_,
      onSessionEnded: onSessionEnded,
      onAccountSuspended: onAccountSuspended,
    );
  }

  setUp(() => sent = []);

  group('the client', () {
    test('sends the stored token and nothing else identifying', () async {
      final client = clientWith(
        respond(200, {'data': {}}),
        tokens: InMemoryTokenStore('token-abc'),
      );

      await client.get('/customer/me');

      expect(sent.single.headers['Authorization'], 'Bearer token-abc');
    });

    test('sends no Authorization header for a guest', () async {
      final client = clientWith(respond(200, {'data': {}}));

      await client.get('/customer/restaurants', query: {'lat': '-4.3', 'lng': '15.3'});

      expect(sent.single.headers.containsKey('Authorization'), isFalse);
      expect(sent.single.url.queryParameters['lat'], '-4.3');
    });

    test('sends an idempotency key only when given one', () async {
      final client = clientWith(respond(201, {'data': {}}));

      await client.post('/customer/orders', idempotencyKey: 'key-1');
      await client.post('/customer/addresses');

      expect(sent[0].headers['Idempotency-Key'], 'key-1');
      expect(sent[1].headers.containsKey('Idempotency-Key'), isFalse);
    });

    test('turns the error envelope into a code the app can branch on', () async {
      final client = clientWith(respond(409, {
        'error': {
          'code': 'ORDER_ALREADY_ACTIVE',
          'message': 'You already have an order on the way.',
          'details': {'order_id': 'order-1'},
        },
      }));

      final failure = (await client.post('/customer/orders')).failureOrNull!;

      expect(failure.code, ApiErrorCode.orderAlreadyActive);
      expect(failure.activeOrderId, 'order-1');
      // Shown as the backend wrote it. Two voices for one failure is how a
      // product ends up apologising twice in different words.
      expect(failure.message, 'You already have an order on the way.');
    });

    test('treats a code it has never heard of as retryable, not fatal', () async {
      final client = clientWith(respond(418, {
        'error': {'code': 'SOMETHING_NEW', 'message': 'A newer backend.'},
      }));

      final failure = (await client.get('/x')).failureOrNull!;

      // An older app must not brick when the backend adds a code.
      expect(failure.code, ApiErrorCode.unknown);
      expect(failure.code.isRetryable, isTrue);
    });

    test('a dropped connection is a network failure, not a crash', () async {
      final client = clientWith(MockClient((_) => throw const SocketishException()));

      final failure = (await client.get('/x')).failureOrNull!;

      expect(failure.code, ApiErrorCode.network);
      // No exception text: nobody can act on a SocketException.
      expect(failure.message, isNot(contains('Socket')));
    });

    test('a 200 carrying something that is not our envelope is not a success', () async {
      // A captive portal or a misconfigured proxy answering with HTML.
      final client = clientWith(respond(200, '<html>Sign in to the wifi</html>'));

      final failure = (await client.get('/customer/me')).failureOrNull!;

      expect(failure.code, ApiErrorCode.network);
    });

    test('tells the app once when the session is over', () async {
      var ended = 0;
      final client = clientWith(
        respond(401, {'error': {'code': 'SESSION_EXPIRED', 'message': 'Signed out.'}}),
        onSessionEnded: () => ended++,
      );

      await client.get('/customer/me');

      expect(ended, 1);
    });

    test('says when the reason is a suspended account (NF-096)', () async {
      var ended = 0;
      var suspended = 0;
      final client = clientWith(
        respond(403, {'error': {'code': 'ACCOUNT_SUSPENDED', 'message': 'Suspended.'}}),
        onSessionEnded: () => ended++,
        onAccountSuspended: () => suspended++,
      );

      await client.get('/customer/me');

      expect(ended, 1);
      expect(suspended, 1);
    });
  });

  group('authentication', () {
    test('stores the token as part of verifying, not after it', () async {
      final tokens = InMemoryTokenStore();
      final repo = ApiAuthRepository(
        client: clientWith(
          respond(200, {
            'data': {
              'customer': {'id': 'c1', 'first_name': 'Jérôme', 'name': 'Jérôme Kalala'},
              'token': 'secret-token',
            },
          }),
          tokens: tokens,
        ),
        tokens: tokens,
      );

      final session = (await repo.verifyLoginCode(
        phone: '+243850000001',
        code: '123456',
        deviceName: 'customer-app',
      )).valueOrNull!;

      expect(session.customer.greetingName, 'Jérôme');
      // Persisted by the repository, so there is no path where the app thinks
      // it is signed in but nothing was written.
      expect(await tokens.read(), 'secret-token');
    });

    test('each install signs in under its own name (NF-086)', () async {
      final tokens = InMemoryTokenStore();
      Map<String, dynamic>? posted;
      final repo = ApiAuthRepository(
        client: clientWith(
          MockClient((request) async {
            posted = jsonDecode(request.body) as Map<String, dynamic>;
            return http.Response(
              jsonEncode({
                'data': {
                  'customer': {'id': 'c1', 'first_name': 'Jérôme', 'name': 'Jérôme Kalala'},
                  'token': 't',
                },
              }),
              200,
              headers: {'content-type': 'application/json'},
            );
          }),
          tokens: tokens,
        ),
        tokens: tokens,
      );

      await repo.verifyLoginCode(phone: '+243850000001', code: '123456', deviceName: 'customer-app');

      // Signing in on a second phone no longer signs the first one out.
      expect(posted?['device_name'], 'customer-app:test-install');
    });

    test('restoring without a token never reaches the network', () async {
      final repo = ApiAuthRepository(
        client: clientWith(respond(200, {'data': {}})),
        tokens: InMemoryTokenStore(),
      );

      final result = await repo.restore();

      expect(result.failureOrNull!.code, ApiErrorCode.unauthenticated);
      expect(sent, isEmpty);
    });

    test('a token the server no longer accepts is removed at launch (audit CA-37)', () async {
      final tokens = InMemoryTokenStore('dead-token');
      final repo = ApiAuthRepository(
        client: clientWith(
          respond(401, {
            'error': {'code': 'UNAUTHENTICATED', 'message': 'Sign in again.', 'details': {}},
          }),
          tokens: tokens,
        ),
        tokens: tokens,
      );

      await repo.restore();

      expect(await tokens.read(), isNull);
    });

    test('no signal at launch keeps the token (audit CA-05)', () async {
      final tokens = InMemoryTokenStore('good-token');
      final repo = ApiAuthRepository(
        client: clientWith(MockClient((_) => throw const SocketishException()), tokens: tokens),
        tokens: tokens,
      );

      await repo.restore();

      expect(await tokens.read(), 'good-token');
    });

    test('logging out clears the token even when the request fails', () async {
      final tokens = InMemoryTokenStore('secret-token');
      final repo = ApiAuthRepository(
        client: clientWith(
          MockClient((_) => throw const SocketishException()),
          tokens: tokens,
        ),
        tokens: tokens,
      );

      await repo.logout();

      // Keeping a working credential because a request timed out is how the
      // next person to pick up the phone is somebody else's account.
      expect(await tokens.read(), isNull);
    });

    test('a one-time code is only carried when the backend echoed one', () async {
      final repo = ApiAuthRepository(
        client: clientWith(respond(200, {
          'data': {'sent': true, 'simulated': true, 'code': '123456'},
        })),
        tokens: InMemoryTokenStore(),
      );

      final challenge = (await repo.requestLoginCode('+243850000001')).valueOrNull!;

      expect(challenge.simulated, isTrue);
      expect(challenge.code, '123456');
    });
  });

  group('discovery', () {
    test('maps restaurants including the slug the app matches artwork on', () async {
      final repo = ApiDiscoveryRepository(
        client: clientWith(respond(200, {
          'data': {
            'h3_cell': '88a0',
            'restaurants': [
              {
                'id': 'r1',
                'branch_id': 'b1',
                'slug': 'burger-lab',
                'name': 'Burger Lab',
                'branch': 'Gombe',
                'is_open': true,
                'orderable': true,
                'promoted': false,
                'eta': 25,
              },
            ],
          },
        })),
      );

      final list = (await repo.restaurants(lat: -4.3, lng: 15.3)).valueOrNull!;

      expect(list.single.slug, 'burger-lab');
      expect(list.single.orderable, isTrue);
      expect(list.single.etaMinutes, 25);
    });

    test('asks for the menu at a specific point, not in the abstract', () async {
      final repo = ApiDiscoveryRepository(client: clientWith(respond(200, {'data': {}})));

      await repo.menu(branchId: 'b1', lat: -4.3167, lng: 15.3);

      // Coverage is re-decided for the menu; a branch that cannot reach the
      // customer must not be orderable just because they held a link.
      expect(sent.single.url.path, endsWith('/customer/branches/b1/menu'));
      // Rounded to about 100 m: the address line ends up in logs (NF-092).
      expect(sent.single.url.queryParameters['lat'], '-4.317');
      expect(sent.single.url.queryParameters['lng'], '15.300');
    });
  });

  group('ordering', () {
    test('cart validation carries the structured changes through', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(respond(200, {
          'data': {
            'branch_id': 'b1',
            'lines': [],
            'subtotal_centimes': 850000,
            'delivery_fee_centimes': 150000,
            'total_centimes': 1000000,
            'delivery_fee_basis': 'h3_grid_rings_demo_placeholder',
            'orderable': false,
            'changes': [
              {
                'type': 'modifier_required',
                'item': 'Margherita',
                'group': 'Size',
                'detail': 'Choose an option from Size.',
              },
            ],
          },
        })),
      );

      final validation = (await repo.validateCart(
        branchId: 'b1',
        lines: const [CartLineRequest(itemId: 'i1', quantity: 1)],
        lat: -4.3,
        lng: 15.3,
      )).valueOrNull!;

      expect(validation.orderable, isFalse);
      expect(validation.changes.single.group, 'Size');
      expect(validation.changes.single.isModifierProblem, isTrue);
      // So the UI can label the fee rather than implying a road-distance fare.
      expect(validation.deliveryFeeIsPlaceholder, isTrue);
    });

    test('placing an order sends the caller key and no money', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(respond(201, {
          'data': {'id': 'o1', 'reference': 'TL-ABC123', 'status': 'placed', 'is_active': true},
        })),
      );

      await repo.placeOrder(
        branchId: 'b1',
        addressId: 'a1',
        lines: const [CartLineRequest(itemId: 'i1', quantity: 2)],
        idempotencyKey: 'key-1',
      );

      final body = jsonDecode(sent.single.body) as Map<String, dynamic>;

      expect(sent.single.headers['Idempotency-Key'], 'key-1');
      // Nothing about money travels in this direction.
      for (final forbidden in ['total_centimes', 'delivery_fee_centimes', 'discount_centimes']) {
        expect(body.containsKey(forbidden), isFalse, reason: 'sent $forbidden');
      }
    });

    test('points, a discount code and the way to pay go with the order (CA-14, G-127)', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(respond(201, {
          'data': {'id': 'o1', 'reference': 'TL-ABC123', 'status': 'placed', 'is_active': true},
        })),
      );

      await repo.validateCart(
        branchId: 'b1',
        lines: const [CartLineRequest(itemId: 'i1', quantity: 1)],
        addressId: 'a1',
        loyaltyPoints: 300,
        discountCode: ' WELCOME10 ',
      );
      await repo.placeOrder(
        branchId: 'b1',
        addressId: 'a1',
        lines: const [CartLineRequest(itemId: 'i1', quantity: 1)],
        idempotencyKey: 'key-1',
        loyaltyPoints: 300,
        paymentMethod: 'mpesa',
        discountCode: 'WELCOME10',
        clientTotalCentimes: 1000000,
        clientPayableCentimes: 885000,
      );

      final quote = jsonDecode(sent[0].body) as Map<String, dynamic>;
      expect(quote['loyalty_points'], 300);
      expect(quote['discount_code'], 'WELCOME10');

      final order = jsonDecode(sent[1].body) as Map<String, dynamic>;
      expect(order['payment_method'], 'mpesa');
      expect(order['discount_code'], 'WELCOME10');
      expect(order['loyalty_points'], 300);
      expect(order['client_payable_centimes'], 885000);
    });

    test('the cart answer carries the code, the points and the amount to pay', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(respond(200, {
          'data': {
            'branch_id': 'b1',
            'lines': [],
            'subtotal_centimes': 850000,
            'delivery_fee_centimes': 150000,
            'total_centimes': 1000000,
            'payable_total_centimes': 885000,
            'orderable': true,
            'changes': [],
            'discount': {'code': 'WELCOME10', 'valid': true, 'reason': null, 'message': null, 'amount_minor': 85000},
            'loyalty': {
              'balance': 500, 'value_centimes': 50000, 'requested_points': 300, 'points_applied': 300,
              'discount_centimes': 30000, 'valid': true, 'reason': null, 'message': null,
            },
          },
        })),
      );

      final quote = (await repo.validateCart(
        branchId: 'b1',
        lines: const [CartLineRequest(itemId: 'i1', quantity: 1)],
        lat: -4.3,
        lng: 15.3,
      )).valueOrNull!;

      expect(quote.payableCentimes, 885000);
      expect(quote.codeDiscountCentimes, 85000);
      expect(quote.pointsDiscountCentimes, 30000);
      expect(quote.loyalty!.balance, 500);
    });

    test('payment options and a payment are read as the API sends them', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(MockClient((request) async {
          sent.add(request);
          final body = request.url.path.endsWith('payment-options')
              ? {
                  'data': {
                    'methods': [
                      {'id': 'cash', 'label': 'Espèces', 'prepaid': false, 'available': true},
                      {'id': 'mpesa', 'label': 'M-Pesa', 'prepaid': true, 'available': false},
                    ],
                    'default_method': 'cash',
                    'simulated': false,
                    'payment_timeout_minutes': 15,
                  },
                }
              : {
                  'data': {
                    'id': 'p1', 'order_id': 'o1', 'status': 'processing', 'method': 'mpesa',
                    'payer': '••••1234', 'amount_centimes': 1000000, 'simulated': true,
                  },
                };
          return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json'});
        })),
      );

      final options = (await repo.paymentOptions()).valueOrNull!;
      expect(options.available.map((m) => m.id), ['cash']);
      expect(options.simulated, isFalse);
      expect(options.byId('cash')!.label, 'Espèces');

      final payment = (await repo.startPayment('o1', phone: ' 0890001234 ', idempotencyKey: 'pay-1')).valueOrNull!;
      expect(payment.status, 'processing');
      expect(payment.ended, isFalse);

      expect(sent[1].url.path, endsWith('/customer/orders/o1/payments'));
      expect(sent[1].headers['Idempotency-Key'], 'pay-1');
      // The network is the order's; only the number is sent.
      expect(jsonDecode(sent[1].body), {'phone': '0890001234'});
    });

    test('no active order is a normal answer, not a failure', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(respond(200, {'data': null})),
      );

      final result = await repo.activeOrder();

      expect(result.isSuccess, isTrue);
      expect(result.valueOrNull, isNull);
    });

    test('history reads its cursor from meta', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(respond(200, {
          'data': [
            {'id': 'o1', 'reference': 'TL-1', 'status': 'delivered', 'total_centimes': 100},
          ],
          'meta': {'page': 2, 'per_page': 20, 'total': 41},
        })),
      );

      final page = (await repo.history(page: 2)).valueOrNull!;

      expect(page.items.single.reference, 'TL-1');
      expect(page.total, 41);
      expect(page.hasMore, isTrue);
    });

    test('tracking exposes a driver position only when one was sent', () async {
      final repo = ApiOrderingRepository(
        client: clientWith(respond(200, {
          'data': {
            'order': {'id': 'o1', 'reference': 'TL-1', 'status': 'dispatched', 'is_active': true},
            'delivery': {'stage': 'toCustomer', 'stage_label': 'On the way'},
            'driver': {'first_name': 'Papy', 'location': null},
            'poll_after_seconds': 5,
          },
        })),
      );

      final tracking = (await repo.tracking('o1')).valueOrNull!;

      expect(tracking.hasDriver, isTrue);
      // No fix, no marker. A tracking map that guesses eventually tells
      // somebody their food is arriving when it is not.
      expect(tracking.hasDriverPosition, isFalse);
      expect(tracking.stageLabel, 'On the way');
    });
  });

  group('loyalty', () {
    test('reads the balance and the ledger that explains it', () async {
      final balanceRepo = ApiLoyaltyRepository(
        client: clientWith(respond(200, {
          'data': {'points': 420, 'value_centimes': 42000, 'centimes_per_point': 100},
        })),
      );

      final balance = (await balanceRepo.balance()).valueOrNull!;
      expect(balance.points, 420);

      final ledgerRepo = ApiLoyaltyRepository(
        client: clientWith(respond(200, {
          'data': [
            {'id': 'l1', 'reason': 'earned', 'points': 14, 'order_reference': 'TL-1'},
            {'id': 'l2', 'reason': 'redeemed', 'points': -200},
          ],
          'meta': {'page': 1, 'per_page': 20, 'total': 2},
        })),
      );

      final ledger = (await ledgerRepo.ledger()).valueOrNull!;
      expect(ledger.items.first.isCredit, isTrue);
      expect(ledger.items.last.isCredit, isFalse);
    });
  });
}

/// Stands in for whatever the platform throws when there is no route to host.
class SocketishException implements Exception {
  const SocketishException();
}
