import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/api/api_error.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/features/trust/signed_in_devices_screen.dart';
import 'package:customer/features/trust/step_up_dialog.dart';
import 'package:customer/services/trust_safety.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Trust and safety in the customer app (enterprise gaps B4): the phone's
/// headers on every request, the step-up pass sent once with the next
/// order, the integrity check (off until the server wants it), and the
/// signed-in devices screen.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
  const channel = MethodChannel('tastylife/app_integrity');

  late List<http.Request> sent;
  late Map<String, Object?> Function(http.Request request) answer;

  ApiClient client({String platform = 'android'}) => ApiClient(
        baseUrl: 'https://example.test/api/v1',
        tokenStore: InMemoryTokenStore('t'),
        device: () async => (installId: 'install-1234abcd', platform: platform),
        httpClient: MockClient((request) async {
          sent.add(request);
          final body = answer(request);
          final status = body.remove('_status') as int? ?? 200;
          return http.Response(jsonEncode(body), status, headers: {'content-type': 'application/json'});
        }),
      );

  setUp(() {
    sent = [];
    answer = (_) => {'data': <String, Object?>{}};
  });

  tearDown(() => messenger.setMockMethodCallHandler(channel, null));

  test('every request says which phone it comes from; a step-up pass goes once, with the next order only', () async {
    final api = client();

    await api.get('/customer/me');
    expect(sent.last.headers['X-Install-Id'], 'install-1234abcd');
    expect(sent.last.headers['X-Platform'], 'android');
    expect(sent.last.headers.containsKey('X-Step-Up-Token'), isFalse);

    api.useStepUpPass('pass-abcdefghijklmnopqrstuvwxyz');
    await api.get('/customer/orders');
    expect(sent.last.headers.containsKey('X-Step-Up-Token'), isFalse, reason: 'Only placing an order carries it.');

    await api.post('/customer/orders', body: const {}, idempotencyKey: 'k1');
    expect(sent.last.headers['X-Step-Up-Token'], 'pass-abcdefghijklmnopqrstuvwxyz');

    await api.post('/customer/orders', body: const {}, idempotencyKey: 'k1');
    expect(sent.last.headers.containsKey('X-Step-Up-Token'), isFalse);
  });

  test('the new refusals are known codes', () {
    expect(ApiErrorCode.fromWire('STEP_UP_REQUIRED'), ApiErrorCode.stepUpRequired);
    expect(ApiErrorCode.fromWire('RISK_BLOCKED'), ApiErrorCode.riskBlocked);
    expect(ApiErrorCode.stepUpRequired.isRetryable, isFalse);
  });

  test('with no keys on the server, the integrity check asks for a challenge and stops', () async {
    var nativeCalls = 0;
    messenger.setMockMethodCallHandler(channel, (call) async {
      nativeCalls++;
      return null;
    });
    answer = (request) => {
          'data': {'wanted': false, 'methods': <String>[], 'challenge': null},
        };

    final api = client();
    await TrustSafety(client: api, device: () async => (installId: 'install-1234abcd', platform: 'android')).checkIntegrity();

    expect(sent.map((r) => r.url.path), ['/api/v1/integrity/challenge']);
    expect(nativeCalls, 0);
  });

  test('on Android, the Play Integrity token over the challenge goes to the server', () async {
    messenger.setMockMethodCallHandler(channel, (call) async {
      expect(call.method, 'playIntegrityToken');
      expect((call.arguments as Map)['nonce'], 'challenge-1');
      return 'play-token-1';
    });
    answer = (request) => request.url.path.endsWith('/challenge')
        ? {
            'data': {'wanted': true, 'methods': ['play_integrity'], 'challenge': 'challenge-1'},
          }
        : {
            'data': {'passed': true, 'method': 'play_integrity', 'reasons': <String>[]},
          };

    final api = client();
    await TrustSafety(client: api, device: () async => (installId: 'install-1234abcd', platform: 'android')).checkIntegrity();

    final verify = jsonDecode(sent.last.body) as Map<String, dynamic>;
    expect(sent.last.url.path, '/api/v1/integrity/verify');
    expect(verify['method'], 'play_integrity');
    expect(verify['challenge'], 'challenge-1');
    expect(verify['token'], 'play-token-1');
    expect(verify['app'], 'customer');
  });

  test('on an iPhone, the App Attest key is registered once, then each check is an assertion', () async {
    String? stored;
    messenger.setMockMethodCallHandler(channel, (call) async {
      final args = (call.arguments as Map?) ?? const {};
      return switch (call.method) {
        'appAttestSupported' => true,
        'storedAppAttestKey' => stored,
        'generateAppAttestKey' => 'key-1',
        'attestAppAttestKey' => 'attestation-for-${args['challenge']}',
        'storeAppAttestKey' => () {
            stored = args['keyId'] as String?;
            return null;
          }(),
        'assertAppAttestKey' => 'assertion-for-${args['challenge']}',
        _ => null,
      };
    });
    var n = 0;
    answer = (request) => request.url.path.endsWith('/challenge')
        ? {
            'data': {'wanted': true, 'methods': ['app_attest'], 'challenge': 'c${++n}'},
          }
        : {
            'data': {'passed': true, 'method': 'app_attest', 'reasons': <String>[]},
          };

    final api = client(platform: 'ios');
    final trust = TrustSafety(client: api, device: () async => (installId: 'install-1234abcd', platform: 'ios'));

    await trust.checkIntegrity();
    expect(sent.map((r) => r.url.path.split('/').last), ['challenge', 'attest', 'challenge', 'verify']);
    expect((jsonDecode(sent[1].body) as Map)['attestation'], 'attestation-for-c1');
    expect((jsonDecode(sent[3].body) as Map)['assertion'], 'assertion-for-c2');
    expect(stored, 'key-1');

    sent.clear();
    await trust.checkIntegrity();
    expect(sent.map((r) => r.url.path.split('/').last), ['challenge', 'verify']);
  });

  test('an app built before the native part exists sends no check and does not fail', () async {
    answer = (request) => {
          'data': {'wanted': true, 'methods': ['play_integrity'], 'challenge': 'challenge-1'},
        };

    final api = client();
    await TrustSafety(client: api, device: () async => (installId: 'install-1234abcd', platform: 'android')).checkIntegrity();

    expect(sent.map((r) => r.url.path), ['/api/v1/integrity/challenge']);
  });

  testWidgets('a wrong code is shown in the dialog; the right one closes it and the next order carries the pass', (tester) async {
    answer = (request) => switch (request.url.path) {
          '/api/v1/customer/step-up/request' => {
              'data': {'sent': true, 'phone': '••••4567', 'code': null},
            },
          '/api/v1/customer/step-up/verify' => (jsonDecode(request.body) as Map)['code'] == '123456'
              ? {
                  'data': {'step_up_token': 'pass-abcdefghijklmnopqrstuvwxyz'},
                }
              : {
                  '_status': 422,
                  'error': {'code': 'VALIDATION_FAILED', 'message': 'That code is not correct.', 'details': <String, Object?>{}},
                },
          _ => {'data': <String, Object?>{}},
        };
    final api = client();
    final trust = TrustSafety(client: api, device: () async => (installId: 'install-1234abcd', platform: 'android'));
    bool? confirmed;

    await tester.pumpWidget(MaterialApp(
      home: Scaffold(
        body: Builder(
          builder: (context) => TextButton(
            onPressed: () async => confirmed = await confirmItIsYou(context, trust),
            child: const Text('go'),
          ),
        ),
      ),
    ));

    await tester.tap(find.text('go'));
    await tester.pumpAndSettle();
    expect(find.textContaining('••••4567'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('step-up-code')), '000000');
    await tester.tap(find.byKey(const Key('confirm-step-up')));
    await tester.pumpAndSettle();
    expect(find.text('That code is not correct.'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('step-up-code')), '123456');
    await tester.tap(find.byKey(const Key('confirm-step-up')));
    await tester.pumpAndSettle();
    expect(confirmed, isTrue);

    await tester.runAsync(() => api.post('/customer/orders', body: const {}, idempotencyKey: 'k'));
    expect(sent.last.headers['X-Step-Up-Token'], 'pass-abcdefghijklmnopqrstuvwxyz');
  });

  testWidgets('the signed-in devices screen lists the phones and signs the others out', (tester) async {
    var devices = <Map<String, Object?>>[
      {'id': '2', 'name': 'iPhone 13', 'platform': 'ios', 'current': true, 'signed_in_at': '2026-12-12T09:00:00Z'},
      {'id': '1', 'name': 'Tecno Spark 10', 'platform': 'android', 'current': false, 'last_used_at': '2026-12-11T18:30:00Z'},
    ];
    answer = (request) {
      if (request.url.path.endsWith('/sign-out-others')) {
        devices = devices.where((d) => d['current'] == true).toList();
        return {
          'data': {'signed_out': 1},
        };
      }
      return {'data': devices};
    };
    final trust = TrustSafety(client: client(), device: () async => (installId: 'install-1234abcd', platform: 'ios'));

    await tester.pumpWidget(MaterialApp(home: SignedInDevicesScreen(trust: trust)));
    await tester.pumpAndSettle();

    expect(find.text('iPhone 13'), findsOneWidget);
    expect(find.text('This phone'), findsOneWidget);
    expect(find.text('Tecno Spark 10'), findsOneWidget);

    await tester.tap(find.byKey(const Key('sign-out-others')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('confirm-sign-out-others')));
    await tester.pumpAndSettle();

    expect(sent.any((r) => r.method == 'POST' && r.url.path == '/api/v1/customer/sessions/sign-out-others'), isTrue);
    expect(find.text('Tecno Spark 10'), findsNothing);
    expect(find.text('1 other devices signed out.'), findsOneWidget);
    expect(find.byKey(const Key('sign-out-others')), findsNothing);
  });
}
