import 'package:customer/api/api_client.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/services/remote_config.dart';
import 'package:customer/widgets/remote_config_gate.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Remote settings from GET /system/config (enterprise gaps A8): forced and
/// gentle updates, maintenance mode, and the app carrying on when the
/// server cannot be reached.
void main() {
  RemoteConfigController controllerAnswering(String body, {int status = 200, List<Uri>? asked}) {
    final client = ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: InMemoryTokenStore(),
      httpClient: MockClient((request) async {
        asked?.add(request.url);
        return http.Response(body, status, headers: {'content-type': 'application/json'});
      }),
    );
    return RemoteConfigController(
      fetch: (query) => client.get('/system/config', query: query),
      app: 'customer',
      version: '1.1.0',
      platform: 'android',
    );
  }

  Future<void> pumpGate(WidgetTester tester, RemoteConfigController controller) async {
    await tester.pumpWidget(MaterialApp(
      home: RemoteConfigGate(controller: controller, child: const Scaffold(body: Text('The app'))),
    ));
    await tester.pumpAndSettle();
  }

  group('the answer', () {
    test('asks with the app, phone system and version, and reads every part', () async {
      final asked = <Uri>[];
      final controller = controllerAnswering(
        '{"data":{"flags":{"in-app-calls":true,"other":"x"},'
        '"update":{"status":"soft","minimum":"1.0.0","latest":"1.2.0","store_url":"https://play.google.com/x"},'
        '"maintenance":{"active":false,"message":{"en":"Back soon.","fr":"Bientôt."},"until":null},'
        '"support":{"phone":"+243800000000","email":null,"whatsapp":null},"refresh_after_seconds":120}}',
        asked: asked,
      );

      await controller.refresh();

      expect(asked.single.path, '/api/v1/system/config');
      expect(asked.single.queryParameters, {'app': 'customer', 'platform': 'android', 'version': '1.1.0'});
      final config = controller.current!;
      expect(config.flag('in-app-calls'), isTrue);
      expect(config.flag('other'), isFalse);
      expect(config.update, UpdateStatus.soft);
      expect(config.storeUrl, Uri.parse('https://play.google.com/x'));
      expect(config.maintenanceMessage('ln'), 'Bientôt.');
      expect(config.maintenanceMessage('en'), 'Back soon.');
      expect(config.refreshAfter, const Duration(seconds: 120));
    });

    test('the Home rows come in the order the console set, and unknown types are dropped', () {
      final config = RemoteConfig.fromJson({
        'home': {
          'rows': ['order_again', 'banners', 3, 'cuisines'],
        },
      });
      expect(config.homeRows, ['order_again', 'banners', 'cuisines']);
      expect(RemoteConfig.fromJson(const {}).homeRows, isNull);
    });

    test('a store link that is not https is ignored', () {
      final config = RemoteConfig.fromJson({'update': {'status': 'force', 'store_url': 'http://evil.test'}});
      expect(config.update, UpdateStatus.force);
      expect(config.storeUrl, isNull);
    });

    test('a fresh answer is not asked for again, unless forced', () async {
      final asked = <Uri>[];
      final controller = controllerAnswering('{"data":{"update":{"status":"none"}}}', asked: asked);
      await controller.refresh();
      await controller.refresh();
      expect(asked, hasLength(1));
      await controller.refresh(force: true);
      expect(asked, hasLength(2));
    });
  });

  group('the gate', () {
    testWidgets('a server that cannot be reached leaves the app as it is', (tester) async {
      await pumpGate(tester, controllerAnswering('{"error":{"code":"SERVER_ERROR"}}', status: 500));
      expect(find.text('The app'), findsOneWidget);
    });

    testWidgets('maintenance mode shows the team\'s message instead of the app', (tester) async {
      await pumpGate(
        tester,
        controllerAnswering('{"data":{"maintenance":{"active":true,"message":{"en":"Back soon.","fr":"Bientôt."}}}}'),
      );
      expect(find.byKey(const Key('remote-config-maintenance')), findsOneWidget);
      expect(find.text('Back soon.'), findsOneWidget);
      expect(find.text('The app'), findsNothing);
    });

    testWidgets('a forced update stops the app at the update screen', (tester) async {
      await pumpGate(tester, controllerAnswering('{"data":{"update":{"status":"force","store_url":"https://play.google.com/x"}}}'));
      expect(find.byKey(const Key('remote-config-force-update')), findsOneWidget);
      expect(find.byKey(const Key('remote-config-open-store')), findsOneWidget);
      expect(find.text('The app'), findsNothing);
    });

    testWidgets('a gentle update can be put off', (tester) async {
      await pumpGate(tester, controllerAnswering('{"data":{"update":{"status":"soft"}}}'));
      expect(find.text('The app'), findsOneWidget);
      expect(find.byKey(const Key('remote-config-soft-update')), findsOneWidget);

      await tester.tap(find.byKey(const Key('remote-config-later')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('remote-config-soft-update')), findsNothing);
    });
  });
}
