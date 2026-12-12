import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:tastylife_push/tastylife_push.dart';

import 'app/app_config.dart';
import 'app/app_version.dart';
import 'app/driver_app.dart';
import 'app/locale_controller.dart';
import 'data/api_client.dart';
import 'data/api_driver_repository.dart';
import 'data/pending_action_store.dart';
import 'data/token_store.dart';
import 'features/calls/driver_calls.dart';
import 'features/privacy/analytics_consent.dart';
import 'features/privacy/driver_privacy.dart';
import 'features/chat/delivery_chat_screen.dart';
import 'features/session/driver_session.dart';
import 'services/analytics.dart';
import 'services/crash_reporting.dart';
import 'services/location_service.dart';
import 'services/remote_config.dart';

/// Entry point and the only place dependencies are constructed.
///
/// Everything below takes what it needs through a constructor, which is what
/// lets the tests run the whole app against a fake repository without a
/// network, a keychain or a GPS.
///
/// Everything runs inside one guarded zone, so an error that escapes every
/// other handler still reaches the crash reports (close-out B3).
void main() {
  runZonedGuarded(_start, CrashReporting.recordZoneError);
}

Future<void> _start() async {
  WidgetsFlutterBinding.ensureInitialized();

  // Crashes to Sentry, only when the build has --dart-define=SENTRY_DSN
  // (audits CA-41, RM-46).
  CrashReporter.install(
    dsn: const String.fromEnvironment('SENTRY_DSN'),
    release: 'driver@$appVersion',
    environment: const String.fromEnvironment('APP_ENVIRONMENT', defaultValue: 'production'),
  );
  // And to Firebase Crashlytics, from release builds with Firebase settings
  // only (close-out B3).
  await CrashReporting.start();
  // Product analytics, only once the driver said yes to "Help improve the
  // app" (close-out B3, docs/events/client-events.md).
  await Analytics.start(consent: AnalyticsConsent.stored);
  Analytics.instance.track(AnalyticsEvent.appOpen);

  final config = AppConfig.fromEnvironment();

  final problem = AppConfig.releaseProblem(config.apiBaseUrl);
  if (problem != null) {
    runApp(MaterialApp(home: Scaffold(body: Center(child: Padding(padding: const EdgeInsets.all(24), child: Text(problem))))));
    return;
  }

  // Before anything talks to the API, so the first request already carries
  // the driver's language.
  final locale = LocaleController();
  locale.restore();
  final tokenStore = SecureTokenStore();

  late final DriverSession session;

  final client = ApiClient(
    baseUrl: config.apiBaseUrl,
    tokenStore: tokenStore,
    // One place decides what an ended session means, so a suspended driver
    // lands on the sign-in screen from wherever they happened to be.
    onSessionEnded: () => session.handleSessionEnded(),
  );

  // The phone's record with the API: sent with every sign-up and sign-in,
  // push token registered once signed in (tastylife_push).
  final devices = DeviceRegistrar(
    app: 'driver',
    installId: tokenStore.installId,
    appVersion: appVersion,
    register: (body) async => (await client.post('/devices', body: body)).isSuccess,
    unregister: (installId) async => client.delete('/devices', body: {'install_id': installId}),
  );

  session = DriverSession(
    repository: ApiDriverRepository(client: client, tokenStore: tokenStore, devices: devices),
    locationService: GeolocatorLocationService(config: config),
    config: config,
    // Actions tapped with no signal survive the app closing (audit DA-17).
    pendingActionStore: SecurePendingActionStore(),
  );

  // Signed in (including a session restored at launch): register for push.
  // Signed out some other way: stop, without calling an API that would refuse.
  session.addListener(() {
    switch (session.authState) {
      case AuthState.signedIn:
        unawaited(devices.activate());
      case AuthState.signedOut || AuthState.sessionExpired:
        unawaited(devices.forget());
      case AuthState.unknown:
        break;
    }
    _followDriver(session);
  });

  // A push while the app is open (a new offer, a cancelled delivery): ask
  // the server now rather than at the next poll. The dashboard's own offer
  // alert then sounds. With the app closed, the phone shows the push itself.
  void refreshNow() => unawaited(session.refreshFromPush());

  devices.notices.listen((_) => refreshNow());
  devices.opened.listen((_) => refreshNow());

  // In-app calls with the customer (docs/ops/in-app-calls.md). With the app
  // closed, an Android phone shows the incoming call from the push.
  DriverCalls.start(client: client, devices: devices, session: session);
  // Privacy choices (close-out A6).
  DriverPrivacy.start(client: client);
  // Messages with the customer (docs/ops/order-chat.md).
  DeliveryChatScreen.transport = driverChatTransport(client);
  if (defaultTargetPlatform == TargetPlatform.android) {
    FirebasePushProvider.onBackgroundMessage(driverBackgroundMessage);
  }

  // Maintenance mode and forced or gentle updates set by the team
  // (enterprise gaps A8; GET /system/config).
  final remoteConfig = RemoteConfigController(
    fetch: (query) => client.get('/system/config', query: query),
    app: 'driver',
    version: appVersion,
  );

  runApp(DriverApp(session: session, config: config, locale: locale, remoteConfig: remoteConfig));
}

/// The driver crash reports and analytics are tied to, by a code made from
/// their id, never the id itself; and, at each sign-in, the account's
/// analytics answer (close-out B3).
String? _followedDriver;
void _followDriver(DriverSession session) {
  final id = session.authState == AuthState.signedIn ? session.profile?.id : null;
  if (id == _followedDriver) return;
  _followedDriver = id;
  unawaited(CrashReporting.setDriver(id));
  unawaited(Analytics.instance.setUser(id == null ? null : CrashReporting.pseudonymousId(id)));
  if (id != null) unawaited(AnalyticsConsent.sync());
}
