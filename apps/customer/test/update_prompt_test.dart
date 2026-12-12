import 'package:customer/api/api_client.dart';
import 'package:customer/data/api_customer_repositories.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/repositories/customer_repositories.dart';
import 'package:customer/main.dart';
import 'package:customer/screens/customer/home_shell.dart';
import 'package:customer/services/store_link.dart';
import 'package:customer/state/cart_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// The app asks the API which versions it still serves (RM-42): below the
/// minimum it stops at "Please update", below the recommended version it
/// suggests the store once per launch and lets the customer carry on.
void main() {
  group('the API answer', () {
    Future<AppUpdate?> check(Map<String, Object?> data) async {
      Uri? asked;
      final client = ApiClient(
        baseUrl: 'https://api.test/api/v1',
        tokenStore: InMemoryTokenStore(),
        httpClient: MockClient((request) async {
          asked = request.url;
          return http.Response(
            '{"data":{"minimum":"1.0.0","latest":"1.2.0",'
            '"update_required":${data['update_required']},'
            '"update_available":${data['update_available']}}}',
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
      );

      final result = await ApiDiscoveryRepository(client: client).versionCheck('1.1.0');
      expect(asked?.path, '/api/v1/app/version');
      // Flutter tests run as Android unless told otherwise.
      expect(asked?.queryParameters, {'app': 'customer', 'version': '1.1.0', 'platform': 'android'});
      return result.valueOrNull;
    }

    test('below the minimum is required', () async {
      expect(await check({'update_required': true, 'update_available': true}), AppUpdate.required);
    });

    test('below the recommended version is suggested', () async {
      expect(await check({'update_required': false, 'update_available': true}), AppUpdate.available);
    });

    test('a current version is left alone', () async {
      expect(await check({'update_required': false, 'update_available': false}), AppUpdate.none);
    });
  });

  group('the store page', () {
    test('Android goes to Google Play by the application id', () {
      expect(
        StoreLink.forPlatform(TargetPlatform.android).toString(),
        'https://play.google.com/store/apps/details?id=com.tastylife.customer',
      );
    });

    test('an iPhone has no button until the App Store id is given', () {
      // APP_STORE_ID is not passed to tests.
      expect(StoreLink.forPlatform(TargetPlatform.iOS), isNull);
    });
  });

  group('on launch', () {
    late FakeBackend backend;
    late Future<bool> Function(Uri) launcher;
    final opened = <Uri>[];

    setUp(() {
      installFakeNetworkImages();
      backend = FakeBackend();
      CartController.instance.clear();
      launcher = StoreLink.launcher;
      opened.clear();
      StoreLink.launcher = (uri) async {
        opened.add(uri);
        return true;
      };
    });

    tearDown(() {
      StoreLink.launcher = launcher;
      teardownFakeBackend();
    });

    Future<void> launch(WidgetTester tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      final session = installFakeBackend(backend);
      await tester.pumpWidget(MaterialApp(home: CustomerBootstrap(session: session)));
      await tester.pump();
      await tester.pump(const Duration(seconds: 3));
      await tester.pumpAndSettle();
    }

    testWidgets('below the minimum, only "Please update", with the store', (tester) async {
      backend.updateRequired = true;
      await launch(tester);

      expect(find.text('Please update the app'), findsOneWidget);
      expect(find.byType(HomeShell), findsNothing);

      await tester.tap(find.byKey(const Key('update-open-store')));
      await tester.pump();
      expect(opened.single.host, 'play.google.com');
    });

    testWidgets('below the recommended version, a suggestion that Later puts away', (tester) async {
      backend.updateAvailable = true;
      await launch(tester);

      expect(find.byType(HomeShell), findsOneWidget);
      expect(find.text('A new version of TastyLife is available.'), findsOneWidget);

      await tester.tap(find.byKey(const Key('update-later')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('update-banner')), findsNothing);
      expect(find.byType(HomeShell), findsOneWidget);
    });

    testWidgets('Update opens the store and puts the suggestion away', (tester) async {
      backend.updateAvailable = true;
      await launch(tester);

      await tester.tap(find.byKey(const Key('update-now')));
      await tester.pumpAndSettle();

      expect(opened.single.toString(), contains('com.tastylife.customer'));
      expect(find.byKey(const Key('update-banner')), findsNothing);
    });

    testWidgets('a current version sees neither', (tester) async {
      await launch(tester);

      expect(find.byType(HomeShell), findsOneWidget);
      expect(find.byKey(const Key('update-banner')), findsNothing);
      expect(find.text('Please update the app'), findsNothing);
    });
  });
}
