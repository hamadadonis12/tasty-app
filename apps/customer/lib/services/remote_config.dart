import 'package:flutter/foundation.dart';

import '../api/result.dart';

/// Settings the TastyLife team changes without a new app release
/// (enterprise gaps A8), read from GET /system/config at start and when the
/// app comes back to the screen.
///
/// - [update]: whether this copy of the app must update (stopped at an update
///   screen), may update (a prompt that can be closed), or is fine;
/// - [maintenance]: the app is switched off for a while, with a message in
///   English and French;
/// - [flags]: feature switches the server lets the app see;
/// - support contacts.
///
/// If the server cannot be reached, nothing changes: the app keeps working
/// as before. A settings call that fails must never lock people out.
enum UpdateStatus { none, soft, force }

@immutable
class RemoteConfig {
  const RemoteConfig({
    this.flags = const {},
    this.update = UpdateStatus.none,
    this.minimumVersion,
    this.latestVersion,
    this.storeUrl,
    this.maintenance = false,
    this.maintenanceMessageEn = '',
    this.maintenanceMessageFr = '',
    this.maintenanceUntil,
    this.supportPhone,
    this.supportEmail,
    this.supportWhatsapp,
    this.refreshAfter = const Duration(minutes: 5),
    this.homeRows,
  });

  /// Reads the `data` of the answer. Anything missing or of the wrong type
  /// is taken as "nothing to do", never as an error.
  factory RemoteConfig.fromJson(Map<String, dynamic> data) {
    final flags = <String, bool>{};
    final rawFlags = data['flags'];
    if (rawFlags is Map) {
      rawFlags.forEach((key, value) {
        if (key is String && value is bool) flags[key] = value;
      });
    }

    final update = data['update'] is Map ? data['update'] as Map : const {};
    final maintenance = data['maintenance'] is Map ? data['maintenance'] as Map : const {};
    final message = maintenance['message'] is Map ? maintenance['message'] as Map : const {};
    final support = data['support'] is Map ? data['support'] as Map : const {};
    final refresh = data['refresh_after_seconds'];
    final home = data['home'] is Map ? data['home'] as Map : const {};
    final rows = home['rows'] is List ? (home['rows'] as List).whereType<String>().toList() : null;

    return RemoteConfig(
      flags: Map.unmodifiable(flags),
      update: switch (update['status']) {
        'force' => UpdateStatus.force,
        'soft' => UpdateStatus.soft,
        _ => UpdateStatus.none,
      },
      minimumVersion: _text(update['minimum']),
      latestVersion: _text(update['latest']),
      storeUrl: _https(update['store_url']),
      maintenance: maintenance['active'] == true,
      maintenanceMessageEn: _text(message['en']) ?? '',
      maintenanceMessageFr: _text(message['fr']) ?? '',
      maintenanceUntil: _text(maintenance['until']) == null ? null : DateTime.tryParse(maintenance['until'] as String),
      supportPhone: _text(support['phone']),
      supportEmail: _text(support['email']),
      supportWhatsapp: _text(support['whatsapp']),
      refreshAfter: Duration(seconds: refresh is int && refresh >= 60 ? refresh : 300),
      homeRows: rows == null ? null : List.unmodifiable(rows),
    );
  }

  final Map<String, bool> flags;
  final UpdateStatus update;
  final String? minimumVersion;
  final String? latestVersion;

  /// The store page the team set, when it is an https link.
  final Uri? storeUrl;

  final bool maintenance;
  final String maintenanceMessageEn;
  final String maintenanceMessageFr;
  final DateTime? maintenanceUntil;
  final String? supportPhone;
  final String? supportEmail;
  final String? supportWhatsapp;

  /// How long an answer is good for before asking again.
  final Duration refreshAfter;

  /// The Home rows to show, in order, as the team set them on the console
  /// (Marketing); null when the server did not say, and the app keeps its
  /// own order.
  final List<String>? homeRows;

  /// Whether a feature switch the server shares is on. Unknown is off.
  bool flag(String name) => flags[name] ?? false;

  /// The maintenance message in [languageCode]: French for French and
  /// Lingala (the server writes English and French), English otherwise.
  String maintenanceMessage(String languageCode) {
    final french = const ['fr', 'ln', 'sw', 'lua'].contains(languageCode);
    final chosen = french ? maintenanceMessageFr : maintenanceMessageEn;
    if (chosen.isNotEmpty) return chosen;
    return french ? maintenanceMessageEn : maintenanceMessageFr;
  }

  static String? _text(Object? value) => value is String && value.trim().isNotEmpty ? value.trim() : null;

  static Uri? _https(Object? value) {
    final text = _text(value);
    final uri = text == null ? null : Uri.tryParse(text);
    return uri != null && uri.scheme == 'https' && uri.host.isNotEmpty ? uri : null;
  }
}

/// Asks the server for [RemoteConfig] and remembers the answer.
class RemoteConfigController extends ChangeNotifier {
  RemoteConfigController({
    required this.fetch,
    required this.app,
    required this.version,
    String? platform,
    DateTime Function()? clock,
  })  : platform = platform ?? platformName(defaultTargetPlatform),
        _clock = clock ?? DateTime.now;

  /// GET /system/config with these query parameters.
  final Future<Result<Map<String, dynamic>>> Function(Map<String, String> query) fetch;

  /// "customer" or "driver".
  final String app;

  /// This build's version, "1.4.0".
  final String version;

  /// "android", "ios", or null on anything else (no update check then).
  final String? platform;

  final DateTime Function() _clock;

  RemoteConfig? _current;
  DateTime? _fetchedAt;
  bool _softDismissed = false;
  bool _asking = false;

  /// The last answer, or null before the first one arrives.
  RemoteConfig? get current => _current;

  bool get maintenance => _current?.maintenance ?? false;

  bool get forceUpdate => _current?.update == UpdateStatus.force;

  /// A gentle update prompt is due (and was not closed this launch).
  bool get softUpdate => _current?.update == UpdateStatus.soft && !_softDismissed;

  void dismissSoftUpdate() {
    if (_softDismissed) return;
    _softDismissed = true;
    notifyListeners();
  }

  /// Ask again, unless the last answer is still fresh. [force] asks anyway
  /// (the "Try again" button on the maintenance screen).
  Future<void> refresh({bool force = false}) async {
    if (_asking) return;
    final fetched = _fetchedAt;
    final current = _current;
    if (!force && fetched != null && current != null && _clock().difference(fetched) < current.refreshAfter) return;

    _asking = true;
    try {
      final query = <String, String>{'app': app};
      final versionOk = RegExp(r'^\d+\.\d+\.\d+$').hasMatch(version);
      if (platform != null && versionOk) {
        query['platform'] = platform!;
        query['version'] = version;
      }

      final result = await fetch(query);
      final data = result.valueOrNull?['data'];
      if (data is Map<String, dynamic>) {
        _current = RemoteConfig.fromJson(data);
        _fetchedAt = _clock();
        notifyListeners();
      }
      // A failure keeps the last answer (or none): the app carries on.
    } catch (_) {
      // Same: never let a settings call break the app.
    } finally {
      _asking = false;
    }
  }

  @visibleForTesting
  void debugSet(RemoteConfig config) {
    _current = config;
    _fetchedAt = _clock();
    notifyListeners();
  }

  static String? platformName(TargetPlatform platform) => switch (platform) {
        TargetPlatform.android => 'android',
        TargetPlatform.iOS => 'ios',
        _ => null,
      };
}
