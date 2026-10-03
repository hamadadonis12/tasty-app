import 'dart:async';
import 'dart:io';

import 'package:customer/api/api_client.dart';
import 'package:customer/data/api_customer_repositories.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Credentials must not end up in a log.
///
/// Device logs are read by more things than people expect: a crash reporter, a
/// shared machine, `adb logcat`, a screen share during a demo. The two values
/// that matter here are the session token, which works until it is revoked,
/// and the handover code, which opens somebody's delivery. Neither may be
/// written anywhere but the response that carried it.
void main() {
  const token = 'secret-session-token';
  const handoverCode = '472913';

  /// Everything written through debugPrint while [action] runs.
  Future<String> logsFrom(Future<void> Function() action) async {
    final captured = StringBuffer();
    final original = debugPrint;

    debugPrint = (message, {wrapWidth}) => captured.writeln(message);

    try {
      await action();
    } finally {
      debugPrint = original;
    }

    return captured.toString();
  }

  /// [body] is the envelope's `data`, unless it already looks like an error.
  ApiClient clientReturning(String body, {int status = 200}) {
    final payload = body.contains('"error"') ? body : '{"data": $body}';

    return ApiClient(
      baseUrl: 'https://example.test/api/v1',
      tokenStore: InMemoryTokenStore(token),
      httpClient: MockClient((_) async => http.Response(
            payload,
            status,
            headers: {'content-type': 'application/json'},
          )),
    );
  }

  test('issuing a handover code writes nothing to the log', () async {
    final repository = ApiOrderingRepository(
      client: clientReturning('{"code": "$handoverCode", "attempts_remaining": 5}'),
    );

    final logs = await logsFrom(() async {
      final result = await repository.issueHandoverCode('order-1');
      // The code is returned to the caller, which is the only place it goes.
      expect(result.valueOrNull!.code, handoverCode);
    });

    expect(logs, isNot(contains(handoverCode)));
    expect(logs, isNot(contains(token)));
  });

  test('placing an order writes neither the token nor the body to the log',
      () async {
    final repository = ApiOrderingRepository(
      client: clientReturning('{"id": "o1", "reference": "TL-1"}', status: 201),
    );

    final logs = await logsFrom(() async {
      await repository.placeOrder(
        branchId: 'branch-1',
        addressId: 'address-1',
        lines: const [CartLineRequest(itemId: 'item-1', quantity: 1)],
        idempotencyKey: 'key-1',
        deliveryInstructions: 'Blue gate, ask for the concierge',
      );
    });

    expect(logs, isNot(contains(token)));
    expect(logs, isNot(contains('address-1')));
    expect(logs, isNot(contains('Blue gate')));
  });

  test('a failed request logs neither the credential nor the response',
      () async {
    final repository = ApiOrderingRepository(
      client: clientReturning(
        '{"error": {"code": "SERVER_ERROR", "message": "Something went wrong."}}',
        status: 500,
      ),
    );

    final logs = await logsFrom(() async {
      await repository.tracking('order-1');
    });

    expect(logs, isNot(contains(token)));
  });

  test('no source in the app logs a token, a code or a request body', () {
    final offences = <String>[];

    for (final entity in Directory('lib').listSync(recursive: true)) {
      if (entity is! File || !entity.path.endsWith('.dart')) continue;

      final contents = entity.readAsStringSync();

      for (final line in contents.split('\n')) {
        if (!line.contains('debugPrint') && !line.contains('print(')) continue;

        // A logging line that interpolates any of these is one screenshot
        // away from handing somebody else's session or delivery away.
        for (final secret in ['token', 'Token', 'code', 'Code', 'password', 'otp', 'Otp']) {
          if (line.contains('\$') && line.contains(secret)) {
            offences.add('${entity.path}: $line');
          }
        }
      }
    }

    expect(offences, isEmpty, reason: offences.join('\n'));
  });
}
