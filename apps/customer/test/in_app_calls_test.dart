import 'dart:convert';
import 'dart:io';

import 'package:customer/api/api_client.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/features/calls/customer_calls.dart';
import 'package:customer/l10n/tr.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:tastylife_calls/tastylife_calls.dart';

/// In-app calls in the customer app (docs/ops/in-app-calls.md). The call
/// itself is tested in packages/tastylife_calls; here, the app's side.
void main() {
  tearDown(() {
    AppLocale.override = 'en';
    AppLocale.languageCode = 'fr';
  });

  test("the app's API client carries the calls API, refusals included", () async {
    final sent = <http.Request>[];
    final client = ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: InMemoryTokenStore(),
      httpClient: MockClient((request) async {
        sent.add(request);
        return http.Response(
          jsonEncode({
            'error': {
              'code': 'CALL_NOT_ALLOWED',
              'message': 'Calls are possible during the delivery and up to 30 minutes after it.',
              'details': {'reason': 'window_closed'},
            },
          }),
          409,
          headers: {'content-type': 'application/json'},
        );
      }),
    );

    await expectLater(
      CallApi(CustomerCalls.transportFor(client)).callDriverOfOrder('o-1'),
      throwsA(isA<CallApiException>().having((e) => e.response.reason, 'reason', 'window_closed')),
    );
    expect(sent.single.method, 'POST');
    expect(sent.single.url.path, '/api/v1/customer/orders/o-1/calls');
  });

  testWidgets('the call screen speaks French and English', (tester) async {
    late CallWords words;
    await tester.pumpWidget(MaterialApp(home: Builder(builder: (context) {
      words = customerCallWords(context);
      return const SizedBox();
    })));

    AppLocale.override = 'fr';
    words = customerCallWords(tester.element(find.byType(SizedBox)));
    expect(words.isCalling('Patrick'), 'Patrick vous appelle');
    expect(words.answer, 'Répondre');
    expect(words.ended(CallEnd.noAnswer, null), startsWith('Pas de réponse'));

    AppLocale.override = 'en';
    words = customerCallWords(tester.element(find.byType(SizedBox)));
    expect(words.calling('Patrick'), 'Calling Patrick…');
    expect(words.ended(CallEnd.notAllowed, 'Busy.'), 'Busy.');
  });

  testWidgets('without calls set up: no in-app call button, no call screen', (tester) async {
    CustomerCalls.current = null;
    await tester.pumpWidget(const MaterialApp(
      home: CustomerCallOverlay(child: Scaffold(body: CallDriverButton(orderId: 'o-1'))),
    ));
    expect(find.byKey(const Key('tracking-call-driver-in-app')), findsNothing);
    expect(find.byKey(const Key('call-screen')), findsNothing);
  });

  test('the phone declarations a call needs are there', () {
    final plist = File('ios/Runner/Info.plist').readAsStringSync();
    // iOS ends the app the moment the microphone opens without this text.
    expect(RegExp('<key>NSMicrophoneUsageDescription</key>\\s*<string>[^<]*driver[^<]*</string>').hasMatch(plist), isTrue);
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
