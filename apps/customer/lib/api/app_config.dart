import 'package:flutter/foundation.dart';

import '../config/company_details.dart';

/// Where the app talks to, and what a build is allowed to reveal.
///
/// Everything here comes from `--dart-define` at build time. Nothing is
/// hard-coded to a developer's machine: a private IP in committed source stops
/// working the moment anyone else checks it out, and tends to survive into a
/// release build pointing at nothing.
class AppConfig {
  const AppConfig({
    required this.apiBaseUrl,
    required this.showSimulatedOtp,
    required this.developmentTools,
    this.googleMapsConfigured = false,
    this.keyFreeMap = false,
    this.simulateLocation = false,
    this.liveUpdates = true,
  });

  /// Built from the environment.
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
      showSimulatedOtp: bool.fromEnvironment('CUSTOMER_SHOW_SIMULATED_OTP'),
      developmentTools: bool.fromEnvironment('CUSTOMER_DEV_TOOLS'),
      // Either flag, or the key itself in the build's settings file, which
      // Android's Gradle build also reads (QA TL-016).
      googleMapsConfigured: bool.fromEnvironment('GOOGLE_MAPS_CONFIGURED') ||
          String.fromEnvironment('GOOGLE_MAPS_API_KEY') != '',
      simulateLocation: bool.fromEnvironment('CUSTOMER_SIMULATE_LOCATION'),
      keyFreeMap: bool.fromEnvironment('KEY_FREE_MAP', defaultValue: true),
      liveUpdates: bool.fromEnvironment('LIVE_UPDATES', defaultValue: true),
    );
  }

  final String apiBaseUrl;

  /// Whether the app opens the live-update socket the server offers (G-20).
  ///
  /// On by default; nothing else to set - the server says where the socket
  /// is, and a server that offers none leaves the app checking on its own as
  /// before. --dart-define=LIVE_UPDATES=false turns it off.
  final bool liveUpdates;

  /// Whether this build may display a one-time code the backend echoed back.
  ///
  /// The backend only echoes a code in local and testing, and only when its
  /// own configuration allows it - so this flag cannot conjure one. It exists
  /// so that a build which *could* show one has to say so at compile time,
  /// and so the screen can label it as simulated rather than letting anyone
  /// believe an SMS arrived.
  ///
  /// A release build passes no define and this is false, so there is no path
  /// through the UI that renders a code.
  final bool showSimulatedOtp;

  /// Unlocks the component gallery and other developer-only surfaces.
  final bool developmentTools;

  /// Whether this build was given a Google Maps key.
  ///
  /// The key itself lives in native configuration that is not committed - the
  /// Dart side only needs to know whether one is there, so the tracking screen
  /// can render a real map or say plainly that it cannot. A map widget with no
  /// key renders a grey rectangle with a watermark, which looks like a bug
  /// rather than a missing setup step.
  ///
  /// Passed at build time:
  ///   --dart-define=GOOGLE_MAPS_CONFIGURED=true
  /// or GOOGLE_MAPS_API_KEY in the --dart-define-from-file settings, which
  /// Android's build also uses as the key. iPhones still read the key from
  /// ios/Flutter/Maps.xcconfig (docs/ops/mobile-release.md).
  final bool googleMapsConfigured;

  /// Whether a build with no Google key shows an OpenStreetMap map, which
  /// needs no key, instead of the places as words. On unless a build passes
  /// --dart-define=KEY_FREE_MAP=false; off in tests (the plain constructor).
  final bool keyFreeMap;

  /// Whether this build stands in a fixed test point (Gombe, Kinshasa) for
  /// the phone's location, and starts there.
  ///
  /// For test builds only: a tester outside Kinshasa would otherwise see no
  /// restaurant that delivers to them. A build-time flag, like the Driver
  /// app's DRIVER_SIMULATE_LOCATION, so no setting can switch it on in a
  /// store build; and the delivery point says it is a test location.
  ///
  /// Passed at build time:
  ///   --dart-define=CUSTOMER_SIMULATE_LOCATION=true
  final bool simulateLocation;

  /// Why this build must not run, or null (audits CA-12, DA-02): a store
  /// build that talks to its server over plain http, or to this machine,
  /// would send passwords and codes in the clear - or reach nothing.
  ///
  /// A production release that would show sign-in codes on screen is
  /// refused too (QA TL-059): anyone could sign in to any phone number.
  static String? releaseProblem(
    String apiBaseUrl, {
    bool release = kReleaseMode,
    bool showSimulatedOtp = const bool.fromEnvironment('CUSTOMER_SHOW_SIMULATED_OTP'),
    String environment = const String.fromEnvironment('APP_ENVIRONMENT', defaultValue: 'production'),
  }) {
    if (!release) return null;
    if (!apiBaseUrl.startsWith('https://')) {
      return 'This build has no secure server address. Rebuild with --dart-define=API_BASE_URL=https://...';
    }
    if (showSimulatedOtp && environment == 'production') {
      return 'This build would show sign-in codes on screen. Rebuild without --dart-define=CUSTOMER_SHOW_SIMULATED_OTP=true.';
    }
    // No template text may reach a customer (TL-025).
    return CompanyDetails.placeholderProblem();
  }
}
