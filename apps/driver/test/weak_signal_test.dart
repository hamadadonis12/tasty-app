import 'dart:async';
import 'dart:convert';

import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/data/api_client.dart';
import 'package:driver/data/api_driver_repository.dart';
import 'package:driver/data/token_store.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/features/shell/driver_shell.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// A weak signal never signs a driver out (RM-49).
///
/// Only the server saying the sign-in is no good does. Everything else - no
/// connection, a timeout, a Wi-Fi sign-in page, a proxy that could not reach
/// TastyLife - is "no answer": the request is tried again where that is
/// safe, and the driver stays signed in.
void main() {
  setUpAll(() => testLocale);

  group('the API client', () {
    late InMemoryTokenStore tokens;
    late List<http.BaseRequest> sent;
    late int sessionsEnded;

    setUp(() {
      tokens = InMemoryTokenStore('token');
      sent = [];
      sessionsEnded = 0;
    });

    /// A client whose answers come from [answers], one per request.
    ApiClient client(
      List<FutureOr<http.Response> Function()> answers, {
      Duration timeout = const Duration(seconds: 15),
    }) {
      return ApiClient(
        baseUrl: 'https://api.test/api/v1',
        tokenStore: tokens,
        timeout: timeout,
        retryDelays: const [Duration(milliseconds: 1), Duration(milliseconds: 1)],
        onSessionEnded: () => sessionsEnded++,
        httpClient: MockClient((request) async {
          sent.add(request);
          return answers.removeAt(0)();
        }),
      );
    }

    http.Response ok() => http.Response(
      jsonEncode({
        'data': {'ok': true},
      }),
      200,
      headers: {'content-type': 'application/json'},
    );
    http.Response dropped() => throw http.ClientException('Connection reset by peer');

    test('a read that got no answer is asked again, and the second answer counts', () async {
      final result = await client([dropped, ok]).get('/driver/offers');

      expect(result.isSuccess, isTrue);
      expect(sent, hasLength(2));
    });

    test('it gives up after the last wait, with "no connection", not a sign-out', () async {
      final result = await client([dropped, dropped, dropped]).get('/driver/profile');

      expect(result.failureOrNull!.code, ApiErrorCode.network);
      expect(sent, hasLength(3));
      expect(sessionsEnded, 0);
    });

    test('a write with an idempotency key is sent again with the same key', () async {
      final result = await client([dropped, ok]).post('/driver/offers/x/accept', idempotencyKey: 'key-1');

      expect(result.isSuccess, isTrue);
      expect(sent.map((r) => r.headers['Idempotency-Key']), ['key-1', 'key-1']);
    });

    test('a write without a key is not repeated: it might have gone through', () async {
      final result = await client([dropped, ok]).post('/driver/availability', body: {'online': true});

      expect(result.failureOrNull!.code, ApiErrorCode.network);
      expect(sent, hasLength(1));
    });

    test('a proxy that could not reach TastyLife (502, 503, 504) is asked again', () async {
      http.Response gateway() => http.Response('<html>Bad Gateway</html>', 502);

      final result = await client([gateway, ok]).get('/driver/delivery/current');

      expect(result.isSuccess, isTrue);
      expect(sent, hasLength(2));
    });

    test('a refusal is not asked again, and a real 401 ends the session once', () async {
      http.Response refused() => http.Response(
        jsonEncode({
          'error': {'code': 'UNAUTHENTICATED', 'message': 'Please sign in to continue.'},
        }),
        401,
        headers: {'content-type': 'application/json'},
      );

      final result = await client([refused]).get('/driver/profile');

      expect(result.failureOrNull!.code, ApiErrorCode.unauthenticated);
      expect(sent, hasLength(1));
      expect(sessionsEnded, 1);
    });

    test('a "success" that is not TastyLife (a Wi-Fi sign-in page) is no answer', () async {
      http.Response portal() => http.Response('<html>Welcome to Café Wi-Fi</html>', 200);

      final result = await client([portal, portal, portal]).get('/driver/profile');

      expect(result.failureOrNull!.code, ApiErrorCode.network);
      expect(sessionsEnded, 0);
    });

    test('one that already waited out the timeout is not made to wait again', () async {
      Future<http.Response> slow() => Future.delayed(const Duration(milliseconds: 200), ok);

      final result = await client([slow, ok], timeout: const Duration(milliseconds: 50)).get('/driver/offers');

      expect(result.failureOrNull!.code, ApiErrorCode.network);
      expect(sent, hasLength(1));
    });
  });

  group('the repository', () {
    test('with nothing stored it is signed out at once, without waiting for a signal', () async {
      var requests = 0;
      final repository = ApiDriverRepository(
        client: ApiClient(
          baseUrl: 'https://api.test/api/v1',
          tokenStore: InMemoryTokenStore(),
          httpClient: MockClient((_) async {
            requests++;
            throw http.ClientException('no signal');
          }),
        ),
        tokenStore: InMemoryTokenStore(),
      );

      final result = await repository.profile();

      expect(result.failureOrNull!.code, ApiErrorCode.unauthenticated);
      expect(requests, 0);
    });
  });

  group('the session', () {
    late FakeDriverRepository repository;

    setUp(() => repository = FakeDriverRepository());

    test('no signal at launch keeps the stored sign-in rather than showing the sign-in screen', () async {
      repository.profileResult = const Failure(ApiFailure(code: ApiErrorCode.network, message: 'No connection.'));
      final session = buildSession(repository);

      await session.restore();

      expect(session.authState, isNot(AuthState.signedOut));
      expect(session.waitingForSignal, isTrue);
    });

    test('when the signal returns the driver is straight back in', () async {
      repository.profileResult = const Failure(ApiFailure(code: ApiErrorCode.network, message: 'No connection.'));
      final session = buildSession(repository);
      await session.restore();

      repository.profileResult = Success(profileFixture());
      await session.retryStoredSignIn();

      expect(session.authState, AuthState.signedIn);
      expect(session.waitingForSignal, isFalse);
    });

    test('the server in trouble at launch is waited out too', () async {
      repository.profileResult = const Failure(
        ApiFailure(code: ApiErrorCode.serverError, message: 'Something went wrong.'),
      );
      final session = buildSession(repository);

      await session.restore();

      expect(session.waitingForSignal, isTrue);
    });

    test('a sign-in the server refuses is the sign-in screen, as before', () async {
      repository.profileResult = const Failure(
        ApiFailure(code: ApiErrorCode.unauthenticated, message: 'Please sign in.'),
      );
      final session = buildSession(repository);

      await session.restore();

      expect(session.authState, AuthState.signedOut);
      expect(session.waitingForSignal, isFalse);
    });

    test('losing the signal mid-shift keeps the driver signed in', () async {
      repository.profileResult = Success(profileFixture());
      final session = buildSession(repository);
      await session.restore();

      const none = ApiFailure(code: ApiErrorCode.network, message: 'No connection.');
      repository.profileResult = const Failure(none);
      repository.activityResult = const Failure(none);
      repository.offersResult = const Failure(none);
      repository.earningsResult = const Failure(none);
      await session.reconnect();
      await session.refreshEarnings();

      expect(session.authState, AuthState.signedIn);
      expect(session.profile, isNotNull);
    });
  });

  testWidgets('the screen says the driver is still signed in, with a way to try now', (tester) async {
    final repository = FakeDriverRepository()
      ..profileResult = const Failure(ApiFailure(code: ApiErrorCode.network, message: 'No connection.'));
    final session = buildSession(repository);

    await tester.runAsync(session.restore);
    await mount(tester, const DriverShell(), session: session);

    expect(find.byKey(const Key('waiting-for-signal')), findsOneWidget);
    expect(find.text('You are still signed in. Your account opens as soon as the signal returns.'), findsOneWidget);

    repository.profileResult = Success(profileFixture());
    await tester.tap(find.byKey(const Key('waiting-for-signal-retry')));
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 50)));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('waiting-for-signal')), findsNothing);
    expect(session.authState, AuthState.signedIn);
  });
}
