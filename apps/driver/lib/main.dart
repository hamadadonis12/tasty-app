import 'package:flutter/material.dart';

import 'app/app_config.dart';
import 'app/driver_app.dart';
import 'app/locale_controller.dart';
import 'data/api_client.dart';
import 'data/api_driver_repository.dart';
import 'data/pending_action_store.dart';
import 'data/token_store.dart';
import 'features/session/driver_session.dart';
import 'services/location_service.dart';

/// Entry point and the only place dependencies are constructed.
///
/// Everything below takes what it needs through a constructor, which is what
/// lets the tests run the whole app against a fake repository without a
/// network, a keychain or a GPS.
void main() {
  WidgetsFlutterBinding.ensureInitialized();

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

  session = DriverSession(
    repository: ApiDriverRepository(client: client, tokenStore: tokenStore),
    locationService: GeolocatorLocationService(config: config),
    config: config,
    // Actions tapped with no signal survive the app closing (audit DA-17).
    pendingActionStore: SecurePendingActionStore(),
  );

  runApp(DriverApp(session: session, config: config, locale: locale));
}
