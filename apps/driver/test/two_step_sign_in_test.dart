import 'dart:convert';

import 'package:driver/app/locale_controller.dart';
import 'package:driver/core/api_error.dart';
import 'package:driver/core/result.dart';
import 'package:driver/data/api_client.dart';
import 'package:driver/data/api_driver_repository.dart';
import 'package:driver/data/token_store.dart';
import 'package:driver/domain/models/driver_models.dart';
import 'package:driver/features/auth/login_screen.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'support/fake_repository.dart';
import 'support/fixtures.dart';
import 'support/harness.dart';

/// Audit DA-18: two-step sign-in in the driver app.
///
/// The API lets any signed-in account turn two-step sign-in on
/// (POST /auth/two-factor sits outside the driver-only routes), drivers
/// included, and then answers the password with a challenge instead of a
/// token. The app used to read that as a sign-in with no session.
void main() {
  setUpAll(
    () => LocaleController(store: MemoryLanguageStore('en'), initial: const Locale('en')),
  );

  Result<DriverProfile> challenge() => const Failure(
    ApiFailure(
      code: ApiErrorCode.twoFactorRequired,
      message: 'Enter the code from your authenticator app.',
      details: {'challenge': 'challenge-abc'},
    ),
  );

  group('the session', () {
    test('a challenge asks for the code instead of failing', () async {
      final repository = FakeDriverRepository()..loginResult = challenge();
      final session = buildSession(repository);

      final ok = await session.signIn(identifier: '+243900000001', password: 'secret');

      expect(ok, isFalse);
      expect(session.needsTwoStepCode, isTrue);
      expect(session.authState, isNot(AuthState.signedIn));
      // Not an error: the screen changes to the code step.
      expect(session.banner, isNull);
    });

    test('the right code signs the driver in with the same challenge', () async {
      final repository = FakeDriverRepository()
        ..loginResult = challenge()
        ..twoFactorResult = Success(profileFixture())
        ..profileResult = Success(profileFixture());
      final session = buildSession(repository);

      await session.signIn(identifier: '+243900000001', password: 'secret');
      final ok = await session.submitTwoStepCode(' 123456 ');

      expect(ok, isTrue);
      expect(repository.twoFactorAnswers, ['challenge-abc:123456']);
      expect(session.authState, AuthState.signedIn);
      expect(session.needsTwoStepCode, isFalse);
    });

    test('a wrong code says so and lets the driver try again', () async {
      final repository = FakeDriverRepository()
        ..loginResult = challenge()
        ..twoFactorResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.validationFailed,
            message: 'The given data was invalid.',
            details: {
              'code': ['That code is not correct.'],
            },
          ),
        );
      final session = buildSession(repository);

      await session.signIn(identifier: '+243900000001', password: 'secret');
      final ok = await session.submitTwoStepCode('000000');

      expect(ok, isFalse);
      expect(session.banner, 'That code is not correct.');
      expect(session.needsTwoStepCode, isTrue);
    });

    test('an expired challenge goes back to the password, with the reason', () async {
      final repository = FakeDriverRepository()
        ..loginResult = challenge()
        ..twoFactorResult = const Failure(
          ApiFailure(
            code: ApiErrorCode.unauthenticated,
            message: 'This sign-in has expired. Enter your password again.',
          ),
        );
      final session = buildSession(repository);

      await session.signIn(identifier: '+243900000001', password: 'secret');
      await session.submitTwoStepCode('123456');

      expect(session.needsTwoStepCode, isFalse);
      expect(session.banner, 'This sign-in has expired. Enter your password again.');
    });

    test('going back clears the challenge', () async {
      final repository = FakeDriverRepository()..loginResult = challenge();
      final session = buildSession(repository);

      await session.signIn(identifier: '+243900000001', password: 'secret');
      session.cancelTwoStep();

      expect(session.needsTwoStepCode, isFalse);
      expect(await session.submitTwoStepCode('123456'), isFalse);
      expect(repository.calls, isNot(contains('twoFactor')));
    });
  });

  group('the sign-in screen', () {
    testWidgets('asks for the code after the password, then signs in', (tester) async {
      final repository = FakeDriverRepository()
        ..loginResult = challenge()
        ..twoFactorResult = Success(profileFixture())
        ..profileResult = Success(profileFixture());
      final session = buildSession(repository);

      await mount(tester, const DriverLoginScreen(), session: session);
      await tester.enterText(find.byKey(const Key('login-identifier')), '+243900000001');
      await tester.enterText(find.byKey(const Key('login-password')), 'secret');
      await tester.tap(find.byKey(const Key('login-submit')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('login-two-step-code')), findsOneWidget);
      expect(find.byKey(const Key('login-password')), findsNothing);
      expect(find.text('Two-step sign-in'), findsOneWidget);

      // An empty code is not sent.
      await tester.tap(find.byKey(const Key('login-two-step-submit')));
      await tester.pumpAndSettle();
      expect(repository.calls, isNot(contains('twoFactor')));
      expect(find.text('Enter the code'), findsOneWidget);

      await tester.enterText(find.byKey(const Key('login-two-step-code')), '123456');
      await tester.tap(find.byKey(const Key('login-two-step-submit')));
      await tester.pumpAndSettle();

      expect(repository.twoFactorAnswers, ['challenge-abc:123456']);
      expect(session.authState, AuthState.signedIn);
    });

    testWidgets('a driver can go back to the password', (tester) async {
      final repository = FakeDriverRepository()..loginResult = challenge();
      final session = buildSession(repository);

      await mount(tester, const DriverLoginScreen(), session: session);
      await tester.enterText(find.byKey(const Key('login-identifier')), '+243900000001');
      await tester.enterText(find.byKey(const Key('login-password')), 'secret');
      await tester.tap(find.byKey(const Key('login-submit')));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('login-two-step-back')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('login-password')), findsOneWidget);
      expect(find.byKey(const Key('login-two-step-code')), findsNothing);
    });
  });

  group('over HTTP', () {
    test('the challenge and the code go to the endpoints the API documents', () async {
      final tokens = InMemoryTokenStore();
      final sent = <http.Request>[];

      final client = ApiClient(
        baseUrl: 'https://api.test/api/v1',
        tokenStore: tokens,
        httpClient: MockClient((request) async {
          sent.add(request);
          final body = switch (request.url.path) {
            '/api/v1/auth/login' => {
              'data': {'two_factor_required': true, 'challenge': 'challenge-xyz'},
            },
            '/api/v1/auth/login/two-factor' => {
              'data': {'token': 'token-1', 'user': {}},
            },
            _ => {
              'data': {
                'id': '11111111-1111-1111-1111-111111111111',
                'name': 'Patrick Mulumba',
                'kyc': {'status': 'approved', 'permits_work': true, 'message': 'ok'},
                'availability': 'offline',
                'is_online': false,
              },
            },
          };
          return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json'});
        }),
      );
      final repository = ApiDriverRepository(client: client, tokenStore: tokens);

      final first = await repository.login(identifier: '+243900000001', password: 'secret', deviceName: 'tastylife-driver');

      expect(first.failureOrNull?.code, ApiErrorCode.twoFactorRequired);
      expect(first.failureOrNull?.details['challenge'], 'challenge-xyz');
      // No token yet: the password alone is not a session.
      expect(await tokens.read(), isNull);

      final second = await repository.answerTwoFactor(challenge: 'challenge-xyz', code: '123456');

      expect(second.isSuccess, isTrue);
      expect(await tokens.read(), 'token-1');
      expect(sent[1].url.path, '/api/v1/auth/login/two-factor');
      expect(jsonDecode(sent[1].body), {'challenge': 'challenge-xyz', 'code': '123456'});
    });
  });
}
