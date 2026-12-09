import 'dart:convert';
import 'dart:io';

import 'package:driver/data/api_client.dart';
import 'package:driver/data/api_driver_repository.dart';
import 'package:driver/data/token_store.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:tastylife_push/tastylife_push.dart';

class _Android implements DeviceInfoReader {
  @override
  Future<({String platform, String? model, String? osVersion})> read() async =>
      (platform: 'android', model: 'TECNO KI5k', osVersion: 'Android 13');
}

class _Push extends NoPushProvider {
  const _Push();

  @override
  String? get service => 'fcm';

  @override
  Future<String?> token() async => 'fcm-driver-token';
}

/// Every driver sign-in and sign-up tells the API which phone it is, so
/// offers can be pushed to it; signing out lets go of it.
void main() {
  late List<http.Request> sent;
  late InMemoryTokenStore tokens;
  late ApiClient client;

  setUp(() {
    sent = [];
    tokens = InMemoryTokenStore();
    client = ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: tokens,
      httpClient: MockClient((request) async {
        sent.add(request);
        final body = request.url.path.endsWith('/auth/login')
            ? {'data': {'token': 'driver-token', 'user': {}}}
            : {'data': {}};
        return http.Response(jsonEncode(body), 200, headers: {'content-type': 'application/json'});
      }),
    );
  });

  DeviceRegistrar devices() => DeviceRegistrar(
        app: 'driver',
        installId: tokens.installId,
        appVersion: '1.0.0',
        info: _Android(),
        providerFor: (_) async => const _Push(),
        register: (body) async => (await client.post('/devices', body: body)).isSuccess,
        unregister: (id) async => client.delete('/devices', body: {'install_id': id}),
      );

  test('signing in sends the phone with its system and push token', () async {
    final repo = ApiDriverRepository(client: client, tokenStore: tokens, devices: devices());

    // Only the sign-in request matters here; the profile that follows is
    // not part of this test.
    try {
      await repo.login(identifier: '+243850000042', password: 'secret', deviceName: 'tastylife-driver');
    } catch (_) {}

    final body = jsonDecode(sent.first.body) as Map<String, dynamic>;
    expect(body['device'], {
      'install_id': 'test-install',
      'platform': 'android',
      'app_version': '1.0.0',
      'model': 'TECNO KI5k',
      'os_version': 'Android 13',
      'push_token': 'fcm-driver-token',
      'push_service': 'fcm',
    });
  });

  test('signing up sends it too', () async {
    final repo = ApiDriverRepository(client: client, tokenStore: tokens, devices: devices());

    try {
      await repo.completeSignup(phone: '+243850000042', code: '123456', applicationId: 'a' * 40);
    } catch (_) {}

    expect((jsonDecode(sent.first.body) as Map)['device'], isA<Map<String, dynamic>>());
  });

  test('signing out releases the phone before the token is dropped', () async {
    final registrar = devices();
    final repo = ApiDriverRepository(client: client, tokenStore: tokens, devices: registrar);
    await tokens.write('driver-token');
    await registrar.activate();

    await repo.logout();

    expect(sent.map((r) => '${r.method} ${r.url.path}').toList(), [
      'POST /api/v1/devices',
      'DELETE /api/v1/devices',
      'POST /api/v1/auth/logout',
    ]);
    expect(await tokens.read(), isNull);
  });

  test('Huawei phones can receive Push Kit tokens', () {
    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();

    expect(manifest, contains('android.permission.POST_NOTIFICATIONS'));
    expect(manifest, contains('android:name=".TastyHmsService"'));
    expect(manifest, contains('com.huawei.push.action.MESSAGING_EVENT'));
  });
}
