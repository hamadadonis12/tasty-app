import 'package:driver/app/locale_controller.dart';
import 'package:driver/data/api_client.dart';
import 'package:driver/data/token_store.dart';
import 'package:driver/features/remote_config/remote_config_gate.dart';
import 'package:driver/services/remote_config.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Remote settings from GET /system/config (enterprise gaps A8): forced and
/// gentle updates and maintenance mode in the driver app, and a driver never
/// locked out when the server cannot be reached.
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
      app: 'driver',
      version: '2.0.1',
      platform: 'ios',
    );
  }

  Future<void> pumpGate(WidgetTester tester, RemoteConfigController? controller, {String locale = 'en'}) async {
    await tester.pumpWidget(MaterialApp(
      locale: Locale(locale),
      supportedLocales: LocaleController.supported,
      localizationsDelegates: LocaleController.delegates,
      home: RemoteConfigGate(controller: controller, child: const Scaffold(body: Text('The app'))),
    ));
    await tester.pumpAndSettle();
  }

  test('asks as the driver app, with the phone system and version', () async {
    final asked = <Uri>[];
    final controller = controllerAnswering('{"data":{"update":{"status":"none"}}}', asked: asked);
    await controller.refresh();
    expect(asked.single.queryParameters, {'app': 'driver', 'platform': 'ios', 'version': '2.0.1'});
    expect(controller.current?.update, UpdateStatus.none);
  });

  testWidgets('without remote settings, or when the server fails, the app is shown', (tester) async {
    await pumpGate(tester, null);
    expect(find.text('The app'), findsOneWidget);

    await pumpGate(tester, controllerAnswering('not json', status: 500));
    expect(find.text('The app'), findsOneWidget);
  });

  testWidgets('maintenance mode shows the French message to a French reader', (tester) async {
    await pumpGate(
      tester,
      controllerAnswering('{"data":{"maintenance":{"active":true,"message":{"en":"Back soon.","fr":"De retour bientôt."}},'
          '"support":{"phone":"+243800000000"}}}'),
      locale: 'fr',
    );
    expect(find.byKey(const Key('remote-config-maintenance')), findsOneWidget);
    expect(find.text('De retour bientôt.'), findsOneWidget);
    expect(find.text('Support : +243800000000'), findsOneWidget);
    expect(find.text('The app'), findsNothing);
  });

  testWidgets('a forced update stops the app; an iPhone without a store link gets no button', (tester) async {
    await pumpGate(tester, controllerAnswering('{"data":{"update":{"status":"force"}}}'));
    expect(find.byKey(const Key('remote-config-force-update')), findsOneWidget);
    expect(find.text('The app'), findsNothing);
    expect(find.byKey(const Key('remote-config-open-store')), findsNothing);
  });

  testWidgets('a gentle update can be put off', (tester) async {
    await pumpGate(tester, controllerAnswering('{"data":{"update":{"status":"soft","store_url":"https://apps.apple.com/app/id1"}}}'));
    expect(find.byKey(const Key('remote-config-soft-update')), findsOneWidget);
    await tester.tap(find.byKey(const Key('remote-config-later')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('remote-config-soft-update')), findsNothing);
    expect(find.text('The app'), findsOneWidget);
  });
}
