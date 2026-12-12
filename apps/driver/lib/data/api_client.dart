import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

import '../app/locale_controller.dart';

import '../core/api_error.dart';
import '../core/result.dart';
import 'token_store.dart';

/// The only place this app talks to the network.
///
/// It knows the envelope shape, the error vocabulary and the token; nothing
/// above it constructs a request or reads a status code.
class ApiClient {
  ApiClient({
    required this.baseUrl,
    required TokenStore tokenStore,
    http.Client? httpClient,
    this.timeout = const Duration(seconds: 15),
    this.retryDelays = const [Duration(seconds: 1), Duration(seconds: 3)],
    this.onSessionEnded,
  }) : _tokenStore = tokenStore,
       _http = httpClient ?? http.Client();

  final String baseUrl;
  final TokenStore _tokenStore;
  final http.Client _http;
  final Duration timeout;

  /// The waits before asking again when no answer came back (RM-49).
  ///
  /// Only for a request that is safe to repeat - a read, or a write with an
  /// idempotency key, which the server answers once however often it is
  /// sent - and only while the whole exchange still fits in [timeout]. On a
  /// weak signal a request often fails at once, moving between masts, and
  /// goes through a second later; one that already waited out the timeout is
  /// not made to wait again.
  final List<Duration> retryDelays;

  /// Called when the backend says the session is over.
  ///
  /// Centralised here so every caller does not have to remember to check: a
  /// suspended driver must land on the login screen from whichever screen they
  /// happened to be on.
  final void Function()? onSessionEnded;

  Future<Result<Map<String, dynamic>>> get(String path, {Map<String, String>? query}) =>
      _send('GET', path, query: query);

  Future<Result<Map<String, dynamic>>> post(
    String path, {
    Map<String, dynamic>? body,
    String? idempotencyKey,
  }) => _send('POST', path, body: body, idempotencyKey: idempotencyKey);

  // Privacy choices are saved with PUT (close-out A6).
  Future<Result<Map<String, dynamic>>> put(String path, {Map<String, dynamic>? body}) =>
      _send('PUT', path, body: body);

  Future<Result<Map<String, dynamic>>> delete(String path, {Map<String, dynamic>? body}) =>
      _send('DELETE', path, body: body);

  /// Sends a file as a form upload - an ID photo (audit DA-20).
  Future<Result<Map<String, dynamic>>> upload(
    String path, {
    required Map<String, String> fields,
    required String fileField,
    required List<int> bytes,
    required String filename,
  }) async {
    final token = await _tokenStore.read();

    try {
      final request = http.MultipartRequest('POST', Uri.parse('$baseUrl$path'))
        ..headers.addAll({
          'Accept': 'application/json',
          'Accept-Language': LocaleController.current?.languageCode ?? 'fr',
          if (token != null) 'Authorization': 'Bearer $token',
        })
        ..fields.addAll(fields)
        ..files.add(http.MultipartFile.fromBytes(fileField, bytes, filename: filename));

      final response = await _http
          .send(request)
          .then(http.Response.fromStream)
          .timeout(const Duration(seconds: 60));
      return _decode(response);
    } on TimeoutException {
      return Failure(
        ApiFailure(code: ApiErrorCode.network, message: LocaleController.strings().networkTimeout),
      );
    } catch (_) {
      return Failure(
        ApiFailure(code: ApiErrorCode.network, message: LocaleController.strings().networkOffline),
      );
    }
  }

  Future<Result<Map<String, dynamic>>> _send(
    String method,
    String path, {
    Map<String, dynamic>? body,
    Map<String, String>? query,
    String? idempotencyKey,
  }) async {
    final repeatable = method == 'GET' || idempotencyKey != null;
    final started = DateTime.now();

    for (var attempt = 0; ; attempt++) {
      final result = await _sendOnce(method, path, body: body, query: query, idempotencyKey: idempotencyKey);
      final failure = result.failureOrNull;

      if (failure == null || !repeatable || attempt >= retryDelays.length || !_noAnswer(failure)) return result;
      if (DateTime.now().difference(started) + retryDelays[attempt] >= timeout) return result;

      await Future<void>.delayed(retryDelays[attempt]);
    }
  }

  /// No answer from TastyLife itself: no connection, a timeout, or a proxy
  /// in between that could not reach it. Never a refusal from the server,
  /// which would only be refused again.
  static bool _noAnswer(ApiFailure failure) =>
      failure.code == ApiErrorCode.network || const {502, 503, 504}.contains(failure.status);

  Future<Result<Map<String, dynamic>>> _sendOnce(
    String method,
    String path, {
    Map<String, dynamic>? body,
    Map<String, String>? query,
    String? idempotencyKey,
  }) async {
    final uri = Uri.parse(
      '$baseUrl$path',
    ).replace(queryParameters: query == null || query.isEmpty ? null : query);

    final token = await _tokenStore.read();

    final headers = <String, String>{
      'Accept': 'application/json',
      // The server answers in the driver's language, so a refused code or an
      // expired offer reads in the same language as the screen around it.
      'Accept-Language': LocaleController.current?.languageCode ?? 'fr',
      'Content-Type': 'application/json',
      if (token != null) 'Authorization': 'Bearer $token',
      'Idempotency-Key': ?idempotencyKey,
    };

    try {
      final request = http.Request(method, uri)..headers.addAll(headers);

      request.body = body == null ? '' : jsonEncode(body);

      // The limit covers the whole answer, body included (audit NF-112): on
      // 2G a download that stalled after the headers left a button spinning.
      final response = await _http
          .send(request)
          .then(http.Response.fromStream)
          .timeout(timeout);

      return _decode(response);
    } on TimeoutException {
      return Failure(
        ApiFailure(code: ApiErrorCode.network, message: LocaleController.strings().networkTimeout),
      );
    } catch (_) {
      /*
       * Everything else - no route to host, DNS, a dropped socket - is the
       * same thing to a driver: no answer. The underlying exception is
       * deliberately not surfaced; a rider in traffic cannot act on a
       * SocketException, and showing one is how internal detail leaks into a
       * user-facing screen.
       */
      return Failure(
        ApiFailure(code: ApiErrorCode.network, message: LocaleController.strings().networkOffline),
      );
    }
  }

  Result<Map<String, dynamic>> _decode(http.Response response) {
    Map<String, dynamic>? json;
    var unreadable = false;

    if (response.body.isNotEmpty) {
      try {
        final decoded = jsonDecode(response.body);
        if (decoded is Map<String, dynamic>) json = decoded;
      } catch (_) {
        // A body we cannot parse is not a body. Treated as no answer rather
        // than crashing on a proxy's HTML error page.
        json = null;
        unreadable = true;
      }
    }

    if (response.statusCode >= 200 && response.statusCode < 300) {
      /*
       * A "success" whose body cannot be read is not TastyLife answering: a
       * café's Wi-Fi sign-in page, or an answer cut off when the signal
       * dropped (RM-49). It used to come through as an empty success, which
       * the screens could not read, and at launch that sent the driver to
       * the sign-in screen. It is no answer, and is tried again.
       */
      if (unreadable) {
        return Failure(
          ApiFailure(code: ApiErrorCode.network, message: LocaleController.strings().networkOffline),
        );
      }
      return Success(json ?? const <String, dynamic>{});
    }

    final error = json?['error'] as Map<String, dynamic>?;
    final code = ApiErrorCode.fromWire(error?['code'] as String?);

    if (code.endsSession) onSessionEnded?.call();

    return Failure(
      ApiFailure(
        code: code,
        // The backend writes these for the person reading them; re-wording here
        // would mean maintaining two voices for the same failure.
        message: error?['message'] as String? ?? LocaleController.strings().networkError,
        details: (error?['details'] as Map<String, dynamic>?) ?? const {},
        status: response.statusCode,
      ),
    );
  }

  void close() => _http.close();
}
