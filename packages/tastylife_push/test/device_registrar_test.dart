import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tastylife_push/tastylife_push.dart';

class _FixedInfo implements DeviceInfoReader {
  _FixedInfo(this.platform);
  final String platform;

  @override
  Future<({String platform, String? model, String? osVersion})> read() async =>
      (platform: platform, model: 'Pixel 8', osVersion: 'Android 15');
}

class _FakePush implements PushProvider {
  _FakePush({this.currentToken = 'token-1', this.allow = true});

  @override
  String? get service => 'fcm';
  String? currentToken;
  final bool allow;
  int permissionRequests = 0;
  final refreshes = StreamController<String>.broadcast();
  final noticesController = StreamController<PushNotice>.broadcast();

  @override
  Future<bool> requestPermission() async {
    permissionRequests++;
    return allow;
  }

  @override
  Future<String?> token() async => currentToken;

  @override
  Stream<String> get tokenRefreshes => refreshes.stream;

  @override
  Stream<PushNotice> get notices => noticesController.stream;

  @override
  Stream<PushNotice> get opened => const Stream.empty();
}

void main() {
  late List<Map<String, dynamic>> registered;
  late List<String> unregistered;

  DeviceRegistrar registrar(PushProvider push, {String platform = 'android', bool accept = true}) => DeviceRegistrar(
        app: 'customer',
        installId: () async => 'install-abc-123',
        appVersion: '1.2.0+12',
        info: _FixedInfo(platform),
        providerFor: (_) async => push,
        register: (body) async {
          registered.add(body);
          return accept;
        },
        unregister: (id) async => unregistered.add(id),
        tokenWait: const Duration(milliseconds: 50),
      );

  setUp(() {
    registered = [];
    unregistered = [];
  });

  test('the sign-in device block names the phone, its system and its token', () async {
    final block = await registrar(_FakePush()).deviceBlock();

    expect(block, {
      'install_id': 'install-abc-123',
      'platform': 'android',
      'app_version': '1.2.0+12',
      'model': 'Pixel 8',
      'os_version': 'Android 15',
      'push_token': 'token-1',
      'push_service': 'fcm',
    });
  });

  test('a phone without push is still described, without a token', () async {
    final block = await registrar(const NoPushProvider(), platform: 'huawei').deviceBlock();

    expect(block!['platform'], 'huawei');
    expect(block.containsKey('push_token'), isFalse);
    expect(block.containsKey('push_service'), isFalse);
  });

  test('a slow token does not hold up sign-in', () async {
    final slow = _SlowPush();
    final started = DateTime.now();
    final block = await registrar(slow).deviceBlock();

    expect(block!.containsKey('push_token'), isFalse);
    expect(DateTime.now().difference(started), lessThan(const Duration(seconds: 2)));
  });

  test('after sign-in it asks once for permission and registers the token, then each new one', () async {
    final push = _FakePush();
    final r = registrar(push);

    await r.activate();
    await r.activate();

    expect(push.permissionRequests, 1);
    expect(registered.single, containsPair('push_token', 'token-1'));
    expect(registered.single, containsPair('app', 'customer'));
    expect(registered.single, containsPair('push_service', 'fcm'));

    push.refreshes.add('token-2');
    await Future<void>.delayed(Duration.zero);
    await Future<void>.delayed(Duration.zero);

    expect(registered.last, containsPair('push_token', 'token-2'));
    expect(registered, hasLength(2));
  });

  test('a refused permission still records the phone', () async {
    final push = _FakePush(allow: false, currentToken: null);
    await registrar(push).activate();

    expect(registered.single.containsKey('push_token'), isFalse);
    expect(registered.single['install_id'], 'install-abc-123');
  });

  test('sign-out lets go of this install and stops sending new tokens', () async {
    final push = _FakePush();
    final r = registrar(push);
    await r.activate();
    await r.deactivate();

    expect(unregistered, ['install-abc-123']);

    push.refreshes.add('token-after-sign-out');
    await Future<void>.delayed(Duration.zero);
    expect(registered, hasLength(1));
  });

  test('a token the API refused is sent again next time', () async {
    final push = _FakePush();
    final r = registrar(push, accept: false);
    await r.activate();
    push.refreshes.add('token-1');
    await Future<void>.delayed(Duration.zero);
    await Future<void>.delayed(Duration.zero);

    expect(registered, hasLength(2));
  });

  test('a provider that cannot start leaves the app without push, not broken', () async {
    final r = DeviceRegistrar(
      app: 'driver',
      installId: () async => 'install-xyz-789',
      appVersion: '1.0.0',
      info: _FixedInfo('ios'),
      providerFor: (_) async => throw StateError('no Firebase'),
      register: (body) async {
        registered.add(body);
        return true;
      },
      unregister: (_) async {},
    );

    expect((await r.deviceBlock())!['platform'], 'ios');
    await r.activate();
    expect(registered.single['app'], 'driver');
  });

  test('values the API caps are kept within its limits', () {
    const identity = DeviceIdentity(
      installId: 'install-abc-123',
      platform: 'android',
      appVersion: '1.2.3+45678901234567890',
      model: 'x',
    );
    expect((identity.toJson()['app_version'] as String).length, 20);
  });

  test('Huawei phones are recognised; Honor phones are not', () {
    expect(PluginDeviceInfoReader.isHuaweiBrand('HUAWEI', 'HUAWEI'), isTrue);
    expect(PluginDeviceInfoReader.isHuaweiBrand('Huawei', 'nova'), isTrue);
    expect(PluginDeviceInfoReader.isHuaweiBrand('HONOR', 'HONOR'), isFalse);
    expect(PluginDeviceInfoReader.isHuaweiBrand('samsung', 'samsung'), isFalse);
  });

  test('a build without Firebase settings has no Firebase options', () {
    expect(FirebaseSettings.fromEnvironment().optionsFor(TargetPlatform.android), isNull);
  });
}

class _SlowPush extends _FakePush {
  @override
  Future<String?> token() => Completer<String?>().future;

  group('says plainly whether push works (staging QA P13, S8)', () {
    late List<String> logged;
    late DebugPrintCallback previous;

    setUp(() {
      logged = [];
      previous = debugPrint;
      debugPrint = (String? message, {int? wrapWidth}) => logged.add(message ?? '');
    });

    tearDown(() => debugPrint = previous);

    test('a build without Firebase settings logs that push is off, and why', () async {
      final r = registrar(const NoPushProvider());
      await r.activate();

      expect(r.status, PushStatus.noSettings);
      expect(logged.where((l) => l.startsWith('[push] OFF')), hasLength(1));
      expect(logged.join('\n'), contains('no Firebase settings'));
    });

    test('a refusal is logged as such', () async {
      final r = registrar(_FakePush(allow: false));
      await r.activate();

      expect(r.status, PushStatus.refused);
    });

    test('no token after allowing points at the Apple key or Google services', () async {
      final r = registrar(_FakePush(currentToken: null));
      await r.activate();

      expect(r.status, PushStatus.noToken);
      expect(logged.join('\n'), contains('.p8'));
    });

    test('allowed with a token: on', () async {
      final r = registrar(_FakePush());
      await r.activate();

      expect(r.status, PushStatus.on);
      expect(logged.where((l) => l.startsWith('[push] ON')), hasLength(1));
    });
  });
}
