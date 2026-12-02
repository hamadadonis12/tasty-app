import 'dart:convert';

import 'package:driver/core/api_error.dart';
import 'package:driver/data/api_client.dart';
import 'package:driver/data/token_store.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  late InMemoryTokenStore tokens;
  late List<http.BaseRequest> sent;

  setUp(() {
    tokens = InMemoryTokenStore();
    sent = [];
  });

  ApiClient clientReturning(int status, Object body, {void Function()? onSessionEnded}) {
    return ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: tokens,
      onSessionEnded: onSessionEnded,
      httpClient: MockClient((request) async {
        sent.add(request);
        return http.Response(
          body is String ? body : jsonEncode(body),
          status,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
  }

  group('requests', () {
    test('a stored token is sent as a bearer credential', () async {
      await tokens.write('secret-token');

      await clientReturning(200, {'data': {}}).get('/driver/profile');

      expect(sent.single.headers['Authorization'], 'Bearer secret-token');
    });

    test('no token means no Authorization header at all', () async {
      await clientReturning(200, {'data': {}}).get('/driver/profile');

      // An empty or malformed header is worse than none: it invites a server
      // to treat it as a failed credential rather than an anonymous call.
      expect(sent.single.headers.containsKey('Authorization'), isFalse);
    });

    test('an idempotency key is sent when given', () async {
      await clientReturning(200, {
        'data': {},
      }).post('/driver/offers/x/accept', idempotencyKey: 'abc-123');

      expect(sent.single.headers['Idempotency-Key'], 'abc-123');
    });

    test('no key is sent when none is given', () async {
      await clientReturning(200, {'data': {}}).post('/driver/availability');

      expect(sent.single.headers.containsKey('Idempotency-Key'), isFalse);
    });
  });

  group('error mapping', () {
    test('a known code is mapped and the message is kept', () async {
      final result = await clientReturning(409, {
        'error': {
          'code': 'OFFER_TAKEN_BY_ANOTHER_DRIVER',
          'message': 'Another driver took this order.',
          'details': {},
        },
      }).post('/driver/offers/x/accept');

      final failure = result.failureOrNull!;

      expect(failure.code, ApiErrorCode.offerTakenByAnotherDriver);
      // The backend's own wording reaches the driver unchanged.
      expect(failure.message, 'Another driver took this order.');
      expect(failure.status, 409);
    });

    test('details survive for the client to act on', () async {
      final result = await clientReturning(422, {
        'error': {
          'code': 'HANDOVER_CODE_INVALID',
          'message': 'That code is not correct.',
          'details': {'attempts_remaining': 3},
        },
      }).post('/driver/delivery/x/handover');

      expect(result.failureOrNull!.attemptsRemaining, 3);
    });

    test('an unknown code is retryable rather than fatal', () async {
      final result = await clientReturning(500, {
        'error': {'code': 'SOMETHING_NEW', 'message': 'Hmm.'},
      }).get('/driver/profile');

      final failure = result.failureOrNull!;

      // A backend that adds a code must not brick an older app in the field.
      expect(failure.code, ApiErrorCode.unknown);
      expect(failure.code.isRetryable, isTrue);
    });

    test('an unparseable body is treated as no answer', () async {
      final result = await clientReturning(502, '<html>Bad Gateway</html>').get('/driver/profile');

      final failure = result.failureOrNull!;

      // A proxy's HTML error page is not a response; showing its contents to a
      // driver would be meaningless and would leak infrastructure detail.
      expect(failure.code, ApiErrorCode.unknown);
      expect(failure.message, isNot(contains('html')));
    });

    test('a network failure is reported as such', () async {
      final client = ApiClient(
        baseUrl: 'https://api.test/api/v1',
        tokenStore: tokens,
        httpClient: MockClient((_) async => throw const SocketExceptionStub()),
      );

      final result = await client.get('/driver/profile');

      expect(result.failureOrNull!.code, ApiErrorCode.network);
      // No exception text: a rider in traffic cannot act on a SocketException.
      expect(result.failureOrNull!.message, isNot(contains('Socket')));
    });
  });

  group('session endings', () {
    test('an unauthenticated response notifies once', () async {
      var notified = 0;

      await clientReturning(401, {
        'error': {'code': 'UNAUTHENTICATED', 'message': 'Please sign in to continue.'},
      }, onSessionEnded: () => notified++).get('/driver/profile');

      expect(notified, 1);
    });

    test('a suspended account notifies too', () async {
      var notified = 0;

      await clientReturning(401, {
        'error': {'code': 'ACCOUNT_SUSPENDED', 'message': 'This account has been suspended.'},
      }, onSessionEnded: () => notified++).get('/driver/profile');

      expect(notified, 1);
    });

    test('an ordinary failure does not end the session', () async {
      var notified = 0;

      await clientReturning(409, {
        'error': {'code': 'OFFER_EXPIRED', 'message': 'This offer has expired.'},
      }, onSessionEnded: () => notified++).post('/driver/offers/x/accept');

      expect(notified, 0);
    });
  });

  group('error code semantics', () {
    test('session-ending codes are identified', () {
      for (final code in [
        ApiErrorCode.unauthenticated,
        ApiErrorCode.sessionExpired,
        ApiErrorCode.accountSuspended,
      ]) {
        expect(code.endsSession, isTrue, reason: code.wireValue);
      }

      expect(ApiErrorCode.offerExpired.endsSession, isFalse);
    });

    test('offer-ending codes are identified', () {
      for (final code in [
        ApiErrorCode.offerExpired,
        ApiErrorCode.offerTakenByAnotherDriver,
        ApiErrorCode.offerNoLongerEligible,
      ]) {
        expect(code.endsOffer, isTrue, reason: code.wireValue);
      }

      // A dropped connection is not the offer being taken - the driver may
      // still get it when signal returns.
      expect(ApiErrorCode.network.endsOffer, isFalse);
    });
  });
}

/// A stand-in for a socket failure, so the test does not depend on dart:io.
class SocketExceptionStub implements Exception {
  const SocketExceptionStub();
}
