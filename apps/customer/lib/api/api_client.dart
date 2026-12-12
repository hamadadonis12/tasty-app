import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

import '../data/token_store.dart';
import 'api_error.dart';
import 'result.dart';
import '../l10n/tr.dart';

/// The only place this app talks to the network.
///
/// It knows the envelope shape, the error vocabulary and the token; nothing
/// above it constructs a request or reads a status code. That is what lets the
/// repositories be tested against a fake transport rather than a live server.
class ApiClient {
  ApiClient({
    required this.baseUrl,
    required TokenStore tokenStore,
    http.Client? httpClient,
    this.timeout = const Duration(seconds: 15),
    this.onSessionEnded,
    this.onAccountSuspended,
    this.device,
  })  : _tokenStore = tokenStore,
        _http = httpClient ?? http.Client();

  final String baseUrl;
  final TokenStore _tokenStore;
  final http.Client _http;
  final Duration timeout;

  /// Called when the backend says the session is over.
  ///
  /// Centralised here so every caller does not have to remember to check: a
  /// customer whose token was revoked has to fall back to guest mode from
  /// whichever screen they happened to be on - without losing their cart.
  final void Function()? onSessionEnded;

  /// Called, as well, when the reason is a suspended account, so the customer
  /// can be told why rather than silently becoming a guest (audit NF-096).
  final void Function()? onAccountSuspended;

  /// This phone, for the server's trust and safety rules (enterprise gaps
  /// B4): its install id and system, sent with every request as
  /// X-Install-Id and X-Platform. Null in tests; a phone that cannot be
  /// read sends nothing.
  final Future<({String installId, String platform})?> Function()? device;

  ({String installId, String platform})? _device;

  /// A "confirm it is you" pass (STEP_UP_REQUIRED at checkout), sent once
  /// with the next order and then forgotten.
  String? _stepUpPass;

  /// Keep a pass for the next order (B4). Good for one order.
  void useStepUpPass(String pass) => _stepUpPass = pass;

  Future<Map<String, String>> _deviceHeaders(String method, String path) async {
    final headers = <String, String>{};
    try {
      final me = _device ??= await device?.call();
      if (me != null) {
        headers['X-Install-Id'] = me.installId;
        headers['X-Platform'] = me.platform;
      }
    } catch (_) {
      // Never holds up a request.
    }
    final pass = _stepUpPass;
    if (pass != null && method == 'POST' && path == '/customer/orders') {
      headers['X-Step-Up-Token'] = pass;
      _stepUpPass = null;
    }
    return headers;
  }

  Future<Result<Map<String, dynamic>>> get(String path, {Map<String, String>? query}) =>
      _send('GET', path, query: query);

  Future<Result<Map<String, dynamic>>> post(
    String path, {
    Map<String, dynamic>? body,
    String? idempotencyKey,
  }) =>
      _send('POST', path, body: body, idempotencyKey: idempotencyKey);

  Future<Result<Map<String, dynamic>>> put(String path, {Map<String, dynamic>? body}) =>
      _send('PUT', path, body: body);

  Future<Result<Map<String, dynamic>>> patch(String path, {Map<String, dynamic>? body}) =>
      _send('PATCH', path, body: body);

  Future<Result<Map<String, dynamic>>> delete(String path, {Map<String, dynamic>? body}) =>
      _send('DELETE', path, body: body);

  /// A form with files: a problem report with its photos (package "After
  /// ordering"). [fields] are sent as they are ("items[0][line_id]"); each
  /// file is read from the phone and sent under its field name. A minute
  /// rather than the usual limit: photos on a weak signal take a while.
  Future<Result<Map<String, dynamic>>> postMultipart(
    String path, {
    required Map<String, String> fields,
    List<({String field, String path})> files = const [],
    String? idempotencyKey,
  }) async {
    final uri = Uri.parse('$baseUrl$path');

    try {
      final token = await _tokenStore.read();
      final request = http.MultipartRequest('POST', uri)
        ..headers.addAll({
          'Accept': 'application/json',
          'Accept-Language': AppLocale.active,
          if (token != null) 'Authorization': 'Bearer $token',
          'Idempotency-Key': ?idempotencyKey,
        })
        ..fields.addAll(fields);
      for (final file in files) {
        request.files.add(await http.MultipartFile.fromPath(file.field, file.path));
      }

      final response = await _http.send(request).then(http.Response.fromStream).timeout(const Duration(seconds: 60));

      return _decode(response);
    } on TimeoutException {
      return Failure(
        ApiFailure(
          code: ApiErrorCode.network,
          message: tr('That took too long. Check your connection and try again.'),
        ),
      );
    } catch (_) {
      return Failure(
        ApiFailure(
          code: ApiErrorCode.network,
          message: tr('No connection. Check your signal and try again.'),
        ),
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
    final uri = Uri.parse('$baseUrl$path')
        .replace(queryParameters: query == null || query.isEmpty ? null : query);

    try {
      // Inside the error handling (audit CA-18): a secure-storage error used
      // to escape and leave the screen spinning.
      final token = await _tokenStore.read();

      final headers = <String, String>{
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        // The server's own messages - a refused code, a closed restaurant -
        // come back in the language on screen.
        'Accept-Language': AppLocale.active,
        if (token != null) 'Authorization': 'Bearer $token',
        'Idempotency-Key': ?idempotencyKey,
        ...await _deviceHeaders(method, path),
      };

      final request = http.Request(method, uri)..headers.addAll(headers);
      request.body = body == null ? '' : jsonEncode(body);

      // The limit covers the whole answer, body included (audit CA-18).
      final response = await _http
          .send(request)
          .then(http.Response.fromStream)
          .timeout(timeout);

      return _decode(response);
    } on TimeoutException {
      return Failure(
        ApiFailure(
          code: ApiErrorCode.network,
          message: tr('That took too long. Check your connection and try again.'),
        ),
      );
    } catch (_) {
      /*
       * Everything else - no route to host, DNS, a dropped socket - is the
       * same thing to a customer: no answer. The underlying exception is
       * deliberately not surfaced; nobody can act on a SocketException, and
       * showing one is how internal detail leaks onto a user-facing screen.
       */
      return Failure(
        ApiFailure(
          code: ApiErrorCode.network,
          message: tr('No connection. Check your signal and try again.'),
        ),
      );
    }
  }

  Result<Map<String, dynamic>> _decode(http.Response response) {
    Map<String, dynamic>? json;

    if (response.body.isNotEmpty) {
      try {
        final decoded = jsonDecode(response.body);
        if (decoded is Map<String, dynamic>) json = decoded;
      } catch (_) {
        // A body we cannot parse is not a body. Treated as no answer rather
        // than crashing on a proxy's HTML error page.
        json = null;
      }
    }

    if (response.statusCode >= 200 && response.statusCode < 300) {
      if (json == null && response.body.isNotEmpty) {
        // A 200 carrying something that is not our envelope means we are
        // talking to something that is not our API - a captive portal, a
        // misconfigured proxy. Treated as no answer rather than as success.
        return Failure(
          ApiFailure(
            code: ApiErrorCode.network,
            message: tr('We could not read the response. Please try again.'),
          ),
        );
      }

      return Success(json ?? const <String, dynamic>{});
    }

    final error = json?['error'] as Map<String, dynamic>?;
    final code = ApiErrorCode.fromWire(error?['code'] as String?);

    if (code.endsSession) onSessionEnded?.call();
    if (code == ApiErrorCode.accountSuspended) onAccountSuspended?.call();

    return Failure(
      ApiFailure(
        code: code,
        message: error?['message'] as String? ?? tr('Something went wrong. Please try again.'),
        details: (error?['details'] as Map<String, dynamic>?) ?? const {},
        status: response.statusCode,
      ),
    );
  }

  void close() => _http.close();
}
