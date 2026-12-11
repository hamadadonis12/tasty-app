import 'dart:async';
import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/api/api_error.dart';
import 'package:customer/data/api_customer_repositories.dart';
import 'package:customer/data/token_store.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import '../support/fake_backend.dart';

/// Staying signed in (RM-41).
///
/// A customer who signed in once should not find themselves signed out
/// because they opened the app with no signal, or because thirty days went
/// by while they kept ordering.
void main() {
  group('no signal at launch', () {
    late FakeBackend backend;

    setUp(() {
      backend = FakeBackend()..token = 'token-abc';
      backend.addresses.add(FakeBackend.home);
    });

    tearDown(teardownFakeBackend);

    test('the sign-in comes back when the app returns to the foreground', () async {
      // The launch and both of its quick retries find no signal.
      backend.restoreNetworkFailures = 3;
      final session = installFakeBackend(backend, restoreRetryDelays: const []);

      await session.bootstrap();

      expect(session.isGuest, isTrue);
      expect(session.restorePending, isTrue);
      expect(backend.token, 'token-abc', reason: 'the token is never dropped for want of signal');

      await session.onAppResumed();

      expect(session.isAuthenticated, isTrue);
      expect(session.restorePending, isFalse);
      expect(session.profile, isNotNull);
      expect(session.addresses, isNotEmpty);
      // The order on its way is shown again too.
      expect(backend.calls, contains('activeOrders'));
    });

    testWidgets('it is tried again on a timer, without the customer doing anything', (tester) async {
      backend.restoreNetworkFailures = 4;
      final session = installFakeBackend(
        backend,
        restoreRetryDelays: const [Duration(seconds: 10), Duration(seconds: 30)],
      );

      unawaited(session.bootstrap());
      // The launch's own retries, one and three seconds apart.
      await tester.pump(const Duration(seconds: 5));
      expect(session.isGuest, isTrue);
      expect(session.restorePending, isTrue);

      // Ten seconds on: still no signal. Thirty more: the server answers.
      await tester.pump(const Duration(seconds: 10));
      expect(session.restorePending, isTrue);
      await tester.pump(const Duration(seconds: 30));

      expect(session.isAuthenticated, isTrue);
      expect(session.restorePending, isFalse);
      session.dispose();
    });

    test('a token the server refuses afterwards leaves a guest, and stops asking', () async {
      backend.restoreNetworkFailures = 3;
      final session = installFakeBackend(backend, restoreRetryDelays: const []);
      await session.bootstrap();

      backend.token = null;
      await session.onAppResumed();

      expect(session.isGuest, isTrue);
      expect(session.restorePending, isFalse);

      final asked = backend.calls.where((c) => c == 'restore').length;
      await session.onAppResumed();
      expect(backend.calls.where((c) => c == 'restore').length, asked);
    });

    test('signing in by hand meanwhile ends the waiting', () async {
      backend.restoreNetworkFailures = 3;
      final session = installFakeBackend(backend, restoreRetryDelays: const []);
      await session.bootstrap();

      await session.verifyLoginCode(phone: '+243850000001', code: backend.otp);

      expect(session.isAuthenticated, isTrue);
      expect(session.restorePending, isFalse);
    });
  });

  group('the thirty days', () {
    late FakeBackend backend;

    tearDown(teardownFakeBackend);

    test('an old token is swapped for a new one at launch', () async {
      backend = FakeBackend()..tokenRefreshDue = true;
      final session = await signedInSession(backend);
      await pumpEventQueue();

      expect(session.isAuthenticated, isTrue);
      expect(backend.calls, contains('refreshToken'));
      expect(backend.token, 'token-refreshed');
    });

    test('a recent token is left alone', () async {
      backend = FakeBackend();
      await signedInSession(backend);
      await pumpEventQueue();

      expect(backend.calls, isNot(contains('refreshToken')));
    });

    test('a guest asks for nothing', () async {
      backend = FakeBackend()..tokenRefreshDue = true;
      final session = installFakeBackend(backend);
      await session.bootstrap();
      await session.onAppResumed();

      expect(backend.calls, isNot(contains('refreshToken')));
    });
  });

  group('the refresh request', () {
    late List<http.Request> sent;

    setUp(() => sent = []);

    ApiAuthRepository repoWith(MockClient transport, TokenStore tokens, {void Function()? onSessionEnded}) =>
        ApiAuthRepository(
          client: ApiClient(
            baseUrl: 'https://example.test/api/v1',
            tokenStore: tokens,
            httpClient: transport,
            onSessionEnded: onSessionEnded,
          ),
          tokens: tokens,
        );

    MockClient answer(int status, Object body) => MockClient((request) async {
          sent.add(request);
          return http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json'});
        });

    final issued = {
      'data': {'token': 'new-token', 'expires_at': '2027-01-04T10:00:00+00:00'},
    };

    test('a token written a week ago is swapped, and the new one kept', () async {
      final tokens = InMemoryTokenStore('old-token', DateTime.now().subtract(const Duration(days: 8)));
      final repo = repoWith(answer(200, issued), tokens);

      final result = await repo.refreshTokenIfDue();

      expect(result.valueOrNull, isTrue);
      expect(sent.single.method, 'POST');
      expect(sent.single.url.path, '/api/v1/customer/auth/refresh');
      expect(sent.single.headers['Authorization'], 'Bearer old-token');
      expect(await tokens.read(), 'new-token');
      expect(await tokens.writtenAt(), isNotNull);
    });

    test('a token from an older version, with no date, is swapped', () async {
      final tokens = InMemoryTokenStore('old-token');
      final repo = repoWith(answer(200, issued), tokens);

      expect((await repo.refreshTokenIfDue()).valueOrNull, isTrue);
      expect(await tokens.read(), 'new-token');
    });

    test('a token written yesterday is left alone', () async {
      final tokens = InMemoryTokenStore('recent-token', DateTime.now().subtract(const Duration(days: 1)));
      final repo = repoWith(answer(200, issued), tokens);

      expect((await repo.refreshTokenIfDue()).valueOrNull, isFalse);
      expect(sent, isEmpty);
      expect(await tokens.read(), 'recent-token');
    });

    test('no signal keeps the old token, which still works', () async {
      final tokens = InMemoryTokenStore('old-token', DateTime.now().subtract(const Duration(days: 8)));
      final repo = repoWith(MockClient((_) => throw Exception('no route to host')), tokens);

      final result = await repo.refreshTokenIfDue();

      expect(result.failureOrNull!.code, ApiErrorCode.network);
      expect(await tokens.read(), 'old-token');
    });

    test('two refreshes at once send one request and both get its answer', () async {
      // PR #53 review, finding 4: launch and a return to the app asked at
      // the same moment with the same old token.
      final tokens = InMemoryTokenStore('old-token', DateTime.now().subtract(const Duration(days: 8)));
      final reply = Completer<http.Response>();
      final repo = repoWith(
        MockClient((request) {
          sent.add(request);
          return reply.future;
        }),
        tokens,
      );

      final first = repo.refreshTokenIfDue();
      final second = repo.refreshTokenIfDue();
      await pumpEventQueue();
      reply.complete(http.Response(jsonEncode(issued), 200, headers: {'content-type': 'application/json'}));

      expect((await first).valueOrNull, isTrue);
      expect((await second).valueOrNull, isTrue);
      expect(sent, hasLength(1));
      expect(await tokens.read(), 'new-token');

      // Once it is over, a later call is a new request (here: not due).
      expect((await repo.refreshTokenIfDue()).valueOrNull, isFalse);
      expect(sent, hasLength(1));
    });

    test('a token the server no longer accepts ends the session', () async {
      var ended = false;
      final tokens = InMemoryTokenStore('dead-token', DateTime.now().subtract(const Duration(days: 40)));
      final repo = repoWith(
        answer(401, {
          'error': {'code': 'UNAUTHENTICATED', 'message': 'Sign in again.', 'details': {}},
        }),
        tokens,
        onSessionEnded: () => ended = true,
      );

      await repo.refreshTokenIfDue();

      expect(ended, isTrue);
    });
  });
}
