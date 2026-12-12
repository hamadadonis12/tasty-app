import 'package:flutter/foundation.dart';

/// Where the app talks to, and what it is allowed to pretend.
///
/// Everything here comes from `--dart-define` at build time. Nothing is
/// hard-coded to a developer's machine: a private IP in committed source stops
/// working the moment anyone else checks it out, and tends to survive into a
/// release build where it points at nothing.
class AppConfig {
  const AppConfig({
    required this.apiBaseUrl,
    required this.developmentTools,
    required this.simulateLocation,
    this.developmentIdentifier = '',
    this.developmentPassword = '',
    this.liveUpdates = true,
    this.googleMapsConfigured = false,
  });

  /// Built from the environment.
  ///
  /// The default is the iOS Simulator's view of the host machine, because that
  /// is the target this was developed against. Every other target passes its
  /// own value:
  ///
  ///   iOS Simulator     --dart-define=API_BASE_URL=http://127.0.0.1:8000/api/v1
  ///   Android Emulator  --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1
  ///   Physical phone    --dart-define=API_BASE_URL=http://`your-lan-ip`:8000/api/v1
  ///   Staging           --dart-define=API_BASE_URL=https://api.staging.2-25-17-109.sslip.io/api/v1 --dart-define=APP_ENVIRONMENT=staging
  ///
  /// 10.0.2.2 is not a typo: the Android emulator maps it to the host's
  /// loopback, and `localhost` inside the emulator is the emulator itself.
  factory AppConfig.fromEnvironment() {
    return const AppConfig(
      apiBaseUrl: String.fromEnvironment(
        'API_BASE_URL',
        defaultValue: 'http://127.0.0.1:8000/api/v1',
      ),
      developmentTools: bool.fromEnvironment('DRIVER_DEV_TOOLS'),
      simulateLocation: bool.fromEnvironment('DRIVER_SIMULATE_LOCATION'),
      developmentIdentifier: String.fromEnvironment('DRIVER_DEV_IDENTIFIER'),
      developmentPassword: String.fromEnvironment('DRIVER_DEV_PASSWORD'),
      liveUpdates: bool.fromEnvironment('LIVE_UPDATES', defaultValue: true),
      googleMapsConfigured: bool.fromEnvironment('GOOGLE_MAPS_CONFIGURED'),
    );
  }

  final String apiBaseUrl;

  /// Whether the app opens the live-update socket the server offers (G-20).
  ///
  /// On by default; nothing else to set - the server says where the socket
  /// is, and a server that offers none leaves the app checking the feed as
  /// before. --dart-define=LIVE_UPDATES=false turns it off, for a build that
  /// should only ever check.
  final bool liveUpdates;

  /// Forces the Google street map on (map-first layout).
  ///
  /// No longer needed: at launch the app asks the native side whether the
  /// build carries a Maps key (lib/services/maps_key.dart), and shows the
  /// street map whenever it does. The key itself lives in native
  /// configuration that is not committed (android/local.properties,
  /// ios/Flutter/Maps.xcconfig). Without a key the screens show a "Map
  /// unavailable" card, because a map view with no key is a grey rectangle
  /// with a watermark, which looks like a bug.
  ///
  /// Still accepted at build time:
  ///   --dart-define=GOOGLE_MAPS_CONFIGURED=true
  final bool googleMapsConfigured;

  /// Unlocks the component gallery and other developer-only surfaces.
  ///
  /// Off unless a build asks for it, so gallery routes cannot be reached in a
  /// release build even by deep link.
  final bool developmentTools;

  /// Allows the location provider to fall back to a fixed coordinate.
  ///
  /// This exists because the iOS Simulator often reports no location at all,
  /// which makes the whole dispatch flow untestable on a laptop. It is a
  /// build-time flag rather than a runtime setting on purpose: a release build
  /// must not be able to invent a position, and a toggle buried in a settings
  /// screen is exactly how that ends up happening.
  ///
  /// When it is on, the UI says so - a driver should never be shown a location
  /// the device did not report without being told.
  final bool simulateLocation;

  bool get allowsSimulatedLocation => simulateLocation;

  /// Credentials for signing in automatically on launch.
  ///
  /// This exists for one reason: the iOS Simulator cannot be driven by tap -
  /// `simctl` has no tap command - so without it no screen past the login
  /// form can be reached, photographed or checked on a device at all.
  ///
  /// Both halves must be supplied at build time *and* developmentTools must be
  /// on, so it cannot be switched on by configuration or by a runtime setting.
  /// A release build has none of these defines and the getter is false.
  final String developmentIdentifier;
  final String developmentPassword;

  /// Never in a release build, whatever was passed at build time (audit
  /// NF-116): credentials compiled into a store build are readable by anyone
  /// who unpacks it.
  bool get hasDevelopmentSignIn =>
      !kReleaseMode &&
      developmentTools &&
      developmentIdentifier.isNotEmpty &&
      developmentPassword.isNotEmpty;

  /// Why this build must not run, or null (audits CA-12, DA-02): a store
  /// build that talks to its server over plain http, or to this machine,
  /// would send passwords and codes in the clear - or reach nothing.
  static String? releaseProblem(String apiBaseUrl, {bool release = kReleaseMode}) {
    if (!release) return null;
    if (!apiBaseUrl.startsWith('https://')) {
      return 'This build has no secure server address. Rebuild with --dart-define=API_BASE_URL=https://...';
    }
    return null;
  }
}
