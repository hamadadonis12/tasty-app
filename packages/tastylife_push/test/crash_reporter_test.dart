import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:tastylife_push/tastylife_push.dart';

void main() {
  group('SentryDsn', () {
    test('reads the key, host and project from a DSN', () {
      final dsn = SentryDsn.tryParse('https://abc123@o42.ingest.sentry.io/4507')!;

      expect(dsn.publicKey, 'abc123');
      expect(dsn.projectId, '4507');
      expect(dsn.envelopeUrl.toString(), 'https://o42.ingest.sentry.io/api/4507/envelope/');
      expect(dsn.authHeaders['X-Sentry-Auth'], contains('sentry_key=abc123'));
    });

    test('an empty or malformed DSN leaves reporting off', () {
      expect(SentryDsn.tryParse(''), isNull);
      expect(SentryDsn.tryParse('not a dsn'), isNull);
      expect(SentryDsn.tryParse('https://o42.ingest.sentry.io/4507'), isNull);
      expect(CrashReporter.install(dsn: '', release: '1.0.0', environment: 'production'), isNull);
    });
  });

  group('CrashReporter', () {
    test('sends one envelope with the error, release and environment', () async {
      final sent = <String>[];
      Uri? url;
      final reporter = CrashReporter.forTesting(
        dsn: 'https://abc123@o42.ingest.sentry.io/4507',
        release: 'customer@1.2.3+45',
        environment: 'staging',
        send: (u, headers, body) async {
          url = u;
          sent.add(body);
        },
      );

      await reporter.capture(StateError('basket lost'), StackTrace.current, fatal: true);

      expect(url.toString(), 'https://o42.ingest.sentry.io/api/4507/envelope/');
      expect(sent, hasLength(1));
      final lines = sent.single.split('\n');
      expect(lines, hasLength(3));
      expect(jsonDecode(lines[1]), {'type': 'event'});

      final event = jsonDecode(lines[2]) as Map<String, dynamic>;
      expect(event['level'], 'fatal');
      expect(event['release'], 'customer@1.2.3+45');
      expect(event['environment'], 'staging');
      final exception = (event['exception'] as Map)['values'][0] as Map;
      expect(exception['type'], 'StateError');
      expect(exception['value'], contains('basket lost'));
      expect((exception['stacktrace'] as Map)['frames'], isNotEmpty);
      // Nothing about the person.
      expect(event.containsKey('user'), isFalse);
    });

    test('a failed send never throws into the app', () async {
      final reporter = CrashReporter.forTesting(
        dsn: 'https://abc123@o42.ingest.sentry.io/4507',
        send: (u, headers, body) async => throw Exception('no signal'),
      );

      await reporter.capture(Exception('boom'), null);
    });

    test('stack frames are read oldest first', () {
      final frames = CrashReporter.frames(StackTrace.fromString(
        '#0      Basket.add (package:customer/state/cart_controller.dart:42:7)\n'
        '#1      main (package:customer/main.dart:10:3)',
      ));

      expect(frames.first['function'], 'main');
      expect(frames.last['lineno'], 42);
      expect(frames.last['in_app'], isTrue);
    });
  });
}
