import 'dart:convert';
import 'dart:io';

import 'package:driver/app/locale_controller.dart';
import 'package:driver/data/api_client.dart';
import 'package:driver/data/token_store.dart';
import 'package:driver/features/calls/driver_calls.dart';
import 'package:driver/l10n/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:tastylife_calls/tastylife_calls.dart';

/// In-app calls in the driver app (docs/ops/in-app-calls.md). The call
/// itself is tested in packages/tastylife_calls; here, the app's side: its
/// API client carries the calls API, and the screen speaks the driver's
/// language.
void main() {
  test("the app's API client carries the calls API, refusals included", () async {
    final sent = <http.Request>[];
    final client = ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: InMemoryTokenStore(),
      retryDelays: const [],
      httpClient: MockClient((request) async {
        sent.add(request);
        if (request.url.path.endsWith('/calls')) {
          return http.Response(
            jsonEncode({
              'error': {'code': 'CALL_NOT_ALLOWED', 'message': 'Busy.', 'details': {'reason': 'busy'}},
            }),
            409,
            headers: {'content-type': 'application/json'},
          );
        }
        return http.Response(
          jsonEncode({
            'data': {
              'id': 'c-1',
              'status': 'ringing',
              'direction': 'incoming',
              'me': 'driver',
              'other': {'role': 'customer', 'first_name': 'Jérôme'},
              'order_reference': 'TL-1',
            },
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
    final api = CallApi(DriverCalls.transportFor(client));

    final current = await api.current();
    expect(current!.otherFirstName, 'Jérôme');
    expect(sent.last.url.path, '/api/v1/calls/current');

    await expectLater(
      api.callCustomerOfDelivery('d-1'),
      throwsA(isA<CallApiException>().having((e) => e.response.reason, 'reason', 'busy').having((e) => e.response.message, 'message', 'Busy.')),
    );
    expect(sent.last.method, 'POST');
    expect(sent.last.url.path, '/api/v1/driver/delivery/d-1/calls');
  });

  for (final (language, answer, ended) in [
    ('en', 'Answer', 'No answer.'),
    ('fr', 'Répondre', 'Pas de réponse.'),
    ('ln', 'Yanola', 'Eyano te.'),
    ('sw', 'Jibu', 'Hakuna jibu.'),
    ('lua', 'Andamuna', 'Kakuena diandamuna to.'),
  ]) {
    testWidgets('the call screen speaks $language', (tester) async {
      late CallWords words;
      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: LocaleController.supported,
        localizationsDelegates: LocaleController.delegates,
        home: Builder(builder: (context) {
          words = driverCallWords(context);
          return const SizedBox();
        }),
      ));

      expect(words.answer, answer);
      expect(words.ended(CallEnd.noAnswer, null), ended);
      // The server's own sentence when it refused the call.
      expect(words.ended(CallEnd.notAllowed, 'Trop tard.'), 'Trop tard.');
      expect(words.calling('Jérôme'), contains('Jérôme'));
      expect(AppLocalizations.of(tester.element(find.byType(SizedBox))).callTheCustomer, isNotEmpty);
    });
  }

  testWidgets('without calls set up, the overlay is just the app', (tester) async {
    DriverCalls.current = null;
    await tester.pumpWidget(const MaterialApp(home: DriverCallOverlay(child: Text('the app'))));
    expect(find.text('the app'), findsOneWidget);
    expect(find.byKey(const Key('call-screen')), findsNothing);
  });

  test('the phone declarations a call needs are there', () {
    final plist = File('ios/Runner/Info.plist').readAsStringSync();
    // iOS ends the app the moment the microphone opens without this text.
    expect(RegExp('<key>NSMicrophoneUsageDescription</key>\\s*<string>[^<]*customer[^<]*</string>').hasMatch(plist), isTrue);
    for (final mode in ['voip', 'audio', 'remote-notification']) {
      expect(plist, contains('<string>$mode</string>'));
    }
    expect(File('ios/Runner/fr.lproj/InfoPlist.strings').readAsStringSync(), contains('NSMicrophoneUsageDescription'));
    expect(File('ios/Runner/AppDelegate.swift').readAsStringSync(), contains('PKPushRegistryDelegate'));

    final manifest = File('android/app/src/main/AndroidManifest.xml').readAsStringSync();
    for (final permission in ['RECORD_AUDIO', 'MODIFY_AUDIO_SETTINGS', 'USE_FULL_SCREEN_INTENT']) {
      expect(manifest, contains('<uses-permission android:name="android.permission.$permission"/>'));
    }
  });
}
