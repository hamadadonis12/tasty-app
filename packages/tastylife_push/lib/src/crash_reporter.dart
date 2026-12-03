import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'dart:ui';

import 'package:flutter/foundation.dart';

/// Crash reporting for both apps, to Sentry (audits CA-41, RM-46).
///
/// Off unless the build passes a DSN: `--dart-define=SENTRY_DSN=https://...`.
/// With one, every uncaught Flutter and Dart error is sent to Sentry with the
/// app's version and environment, so a crash on a driver's phone in Kinshasa
/// is seen by the team the same hour instead of reported days later.
///
/// It speaks Sentry's own envelope protocol over HTTPS directly, rather than
/// through the sentry_flutter package, so it adds no dependency to either
/// app. It reports Dart and Flutter errors; native crashes (a Kotlin or
/// Swift fault) need sentry_flutter, which is the planned next step
/// (docs/ops/mobile-release.md). No personal data is sent: no user id, no
/// phone number, no request bodies - the error, its stack and the device's
/// system name.
class CrashReporter {
  CrashReporter._(this._dsn, this._release, this._environment, this._send);

  final SentryDsn _dsn;
  final String _release;
  final String _environment;
  final Future<void> Function(Uri url, Map<String, String> headers, String body) _send;

  static CrashReporter? _active;

  /// The reporter in use, or null when crash reporting is off.
  static CrashReporter? get active => _active;

  /// Install the handlers when [dsn] is set; otherwise do nothing.
  ///
  /// Call once, after `WidgetsFlutterBinding.ensureInitialized()` and before
  /// `runApp`. Earlier handlers are kept and still called.
  static CrashReporter? install({
    required String dsn,
    required String release,
    required String environment,
  }) {
    final parsed = SentryDsn.tryParse(dsn);
    if (parsed == null) return null;

    final reporter = CrashReporter._(parsed, release, environment, _httpSend);
    _active = reporter;

    final previousFlutter = FlutterError.onError;
    FlutterError.onError = (details) {
      previousFlutter?.call(details);
      unawaited(reporter.capture(details.exception, details.stack, fatal: !details.silent));
    };

    final previousPlatform = PlatformDispatcher.instance.onError;
    PlatformDispatcher.instance.onError = (error, stack) {
      unawaited(reporter.capture(error, stack, fatal: true));
      return previousPlatform?.call(error, stack) ?? false;
    };

    return reporter;
  }

  /// A reporter that hands envelopes to [send] instead of the network (tests).
  @visibleForTesting
  static CrashReporter forTesting({
    required String dsn,
    required Future<void> Function(Uri url, Map<String, String> headers, String body) send,
    String release = 'test',
    String environment = 'test',
  }) =>
      CrashReporter._(SentryDsn.tryParse(dsn)!, release, environment, send);

  /// Send one error. Never throws: a failed report must not crash the app.
  Future<void> capture(Object error, StackTrace? stack, {bool fatal = false}) async {
    try {
      final body = envelope(error, stack, fatal: fatal);
      await _send(_dsn.envelopeUrl, _dsn.authHeaders, body);
    } catch (_) {
      // No signal, or Sentry is down: the error is dropped, the app goes on.
    }
  }

  /// The Sentry envelope for one error (https://develop.sentry.dev/sdk/envelopes/).
  @visibleForTesting
  String envelope(Object error, StackTrace? stack, {bool fatal = false, DateTime? now}) {
    final at = (now ?? DateTime.now()).toUtc().toIso8601String();
    final id = _eventId();
    final event = <String, Object?>{
      'event_id': id,
      'timestamp': at,
      'platform': 'dart',
      'level': fatal ? 'fatal' : 'error',
      'release': _release,
      'environment': _environment,
      'exception': {
        'values': [
          {
            'type': error.runtimeType.toString(),
            'value': error.toString(),
            'mechanism': {'type': 'flutter', 'handled': !fatal},
            if (stack != null) 'stacktrace': {'frames': frames(stack)},
          },
        ],
      },
      'contexts': {
        'os': {'name': _osName()},
      },
    };

    return [
      jsonEncode({'event_id': id, 'sent_at': at}),
      jsonEncode({'type': 'event'}),
      jsonEncode(event),
    ].join('\n');
  }

  /// Stack frames, oldest first as Sentry expects.
  @visibleForTesting
  static List<Map<String, Object?>> frames(StackTrace stack) {
    final pattern = RegExp(r'^#\d+\s+(.+?) \((.+?):(\d+)(?::(\d+))?\)$');
    final result = <Map<String, Object?>>[];

    for (final line in stack.toString().split('\n')) {
      final match = pattern.firstMatch(line.trim());
      if (match == null) continue;
      final file = match.group(2)!;
      result.add({
        'function': match.group(1),
        'filename': file.split('/').last,
        'abs_path': file,
        'lineno': int.tryParse(match.group(3)!),
        if (match.group(4) != null) 'colno': int.tryParse(match.group(4)!),
        'in_app': file.startsWith('package:customer/') ||
            file.startsWith('package:driver/') ||
            file.startsWith('package:tastylife_push/'),
      });
    }

    return result.reversed.toList();
  }

  static String _eventId() {
    final random = Random.secure();
    return List<String>.generate(16, (_) => random.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
  }

  static String _osName() {
    try {
      return Platform.operatingSystem;
    } catch (_) {
      return 'unknown';
    }
  }

  static Future<void> _httpSend(Uri url, Map<String, String> headers, String body) async {
    final client = HttpClient()..connectionTimeout = const Duration(seconds: 10);
    try {
      final request = await client.postUrl(url);
      headers.forEach(request.headers.set);
      request.headers.contentType = ContentType('application', 'x-sentry-envelope', charset: 'utf-8');
      request.write(body);
      final response = await request.close().timeout(const Duration(seconds: 15));
      await response.drain<void>();
    } finally {
      client.close(force: true);
    }
  }
}

/// The parts of a Sentry DSN: `https://<key>@<host>/<project id>`.
class SentryDsn {
  const SentryDsn({required this.publicKey, required this.origin, required this.projectId});

  final String publicKey;
  final Uri origin;
  final String projectId;

  /// Null for an empty or malformed value, which leaves reporting off.
  static SentryDsn? tryParse(String value) {
    final dsn = Uri.tryParse(value.trim());
    if (dsn == null || dsn.userInfo.isEmpty || dsn.host.isEmpty) return null;
    if (dsn.scheme != 'https' && dsn.scheme != 'http') return null;
    final segments = dsn.pathSegments.where((s) => s.isNotEmpty).toList();
    if (segments.isEmpty) return null;

    return SentryDsn(
      publicKey: dsn.userInfo.split(':').first,
      origin: Uri(scheme: dsn.scheme, host: dsn.host, port: dsn.hasPort ? dsn.port : null),
      projectId: segments.last,
    );
  }

  Uri get envelopeUrl => origin.replace(path: '/api/$projectId/envelope/');

  Map<String, String> get authHeaders => {
        'X-Sentry-Auth': 'Sentry sentry_version=7, sentry_key=$publicKey, sentry_client=tastylife-flutter/1.0',
      };
}
