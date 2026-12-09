import 'dart:convert';

import 'package:customer/api/api_client.dart';
import 'package:customer/data/api_customer_repositories.dart';
import 'package:customer/data/token_store.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:tastylife_push/tastylife_push.dart';

class _Huawei implements DeviceInfoReader {
  @override
  Future<({String platform, String? model, String? osVersion})> read() async =>
      (platform: 'huawei', model: 'HUAWEI NOH-NX9', osVersion: 'Android 12');
}

class _Push extends NoPushProvider {
  const _Push();

  @override
  String? get service => 'hms';

  @override
  Future<String?> token() async => 'hms-token';
}

/// Every sign-up and sign-in tells the API which phone it is (audit: device
/// token and system at sign-up), and signing out lets go of it.
void main() {
  late List<http.Request> sent;
  late InMemoryTokenStore tokens;
  late ApiClient client;

  setUp(() {
    sent = [];
    tokens = InMemoryTokenStore();
    client = ApiClient(
      baseUrl: 'https://example.test/api/v1',
      tokenStore: tokens,
      httpClient: MockClient((request) async {
        sent.add(request);
        return http.Response(
          jsonEncode({
            'data': {
              'customer': {'id': 'c1', 'first_name': 'Grâce', 'name': 'Grâce M'},
              'token': 't',
            },
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
  });

  DeviceRegistrar devices() => DeviceRegistrar(
        app: 'customer',
        installId: tokens.installId,
        appVersion: '1.0.0+5',
        info: _Huawei(),
        providerFor: (_) async => const _Push(),
        register: (body) async => (await client.post('/devices', body: body)).isSuccess,
        unregister: (id) async => client.delete('/devices', body: {'install_id': id}),
      );

  test('signing up sends the phone with its system and push token', () async {
    final repo = ApiAuthRepository(client: client, tokens: tokens, devices: devices());

    await repo.verifySignup(phone: '+243850000011', code: '123456', deviceName: 'customer-app', registrationId: 'r-1');

    final body = jsonDecode(sent.single.body) as Map<String, dynamic>;
    expect(body['device'], {
      'install_id': 'test-install',
      'platform': 'huawei',
      'app_version': '1.0.0+5',
      'model': 'HUAWEI NOH-NX9',
      'os_version': 'Android 12',
      'push_token': 'hms-token',
      'push_service': 'hms',
    });
  });

  test('signing in sends it too', () async {
    final repo = ApiAuthRepository(client: client, tokens: tokens, devices: devices());

    await repo.verifyLoginCode(phone: '+243850000011', code: '123456', deviceName: 'customer-app');

    final body = jsonDecode(sent.single.body) as Map<String, dynamic>;
    expect((body['device'] as Map)['platform'], 'huawei');
  });

  test('asking for a sign-in code names the phone, without its push token', () async {
    final repo = ApiAuthRepository(client: client, tokens: tokens, devices: devices());

    await repo.requestLoginCode('+243850000011');

    final body = jsonDecode(sent.single.body) as Map<String, dynamic>;
    expect(sent.single.url.path, '/api/v1/customer/auth/login/request');
    expect(body, {
      'phone': '+243850000011',
      'device': {'install_id': 'test-install', 'platform': 'huawei'},
    });
  });

  test('without a registrar the request is as before', () async {
    final repo = ApiAuthRepository(client: client, tokens: tokens);

    await repo.verifyLoginCode(phone: '+243850000011', code: '123456', deviceName: 'customer-app');
    await repo.requestLoginCode('+243850000011');

    expect(sent.map((r) => (jsonDecode(r.body) as Map).containsKey('device')), [false, false]);
  });

  test('signing out releases this phone before the token is dropped', () async {
    final registrar = devices();
    final repo = ApiAuthRepository(client: client, tokens: tokens, devices: registrar);
    await tokens.write('signed-in');
    await registrar.activate();

    await repo.logout();

    final calls = sent.map((r) => '${r.method} ${r.url.path}').toList();
    expect(calls, ['POST /api/v1/devices', 'DELETE /api/v1/devices', 'POST /api/v1/customer/logout']);
    expect(jsonDecode(sent[1].body), {'install_id': 'test-install'});
    expect(await tokens.read(), isNull);
  });
}
