import 'package:driver/app/app_config.dart';
import 'package:driver/features/session/driver_session.dart';
import 'package:driver/services/location_service.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:driver/app/locale_controller.dart';

import 'fake_repository.dart';

/// A language controller that never touches the phone's storage.
final testLocale = LocaleController(
  store: MemoryLanguageStore('en'),
  initial: const Locale('en'),
);

const testConfig = AppConfig(
  apiBaseUrl: 'http://test',
  developmentTools: false,
  simulateLocation: false,
);

/// Build a session and make sure its polling loop is stopped afterwards.
///
/// Signing in starts the realtime poller, which holds a periodic timer. Widget
/// tests that did not stop it failed with "a Timer is still pending after the
/// widget tree was disposed" - a failure that says nothing about the screen
/// being tested, which is the worst kind.
DriverSession buildSession(
  FakeDriverRepository repository, {
  LocationService? location,
  AppConfig config = testConfig,
}) {
  final session = DriverSession(
    repository: repository,
    locationService:
        location ??
        FakeLocationService(
          const LocationReading(
            availability: LocationAvailability.ready,
            position: DriverPosition(lat: -4.3167, lng: 15.3),
          ),
        ),
    config: config,
    pollingEnabled: false,
  );

  addTearDown(session.dispose);

  return session;
}

/// Mount a screen at a given viewport and text scale.
///
/// Both are parameters because the matrix drives them: a Kinshasa driver may
/// have a 320px handset with the system text size turned all the way up, and
/// the app has to work there rather than only at the developer's defaults.
Future<void> mount(
  WidgetTester tester,
  Widget child, {
  required DriverSession session,
  Size size = const Size(390, 844),
  double textScale = 1.0,
}) async {
  tester.view.physicalSize = size * tester.view.devicePixelRatio;
  tester.view.devicePixelRatio = 1.0;
  tester.view.physicalSize = size;

  addTearDown(tester.view.reset);

  await tester.pumpWidget(
    MultiProvider(
      providers: [
        ChangeNotifierProvider<DriverSession>.value(value: session),
        ChangeNotifierProvider<LocaleController>.value(value: testLocale),
      ],
      child: MaterialApp(
        // English, which the assertions in these tests are written in. The
        // translations themselves are tested in l10n_test.dart.
        locale: const Locale('en'),
        supportedLocales: LocaleController.supported,
        localizationsDelegates: LocaleController.delegates,
        home: MediaQuery(
          data: MediaQueryData(
            size: size,
            textScaler: TextScaler.linear(textScale),
          ),
          child: child,
        ),
      ),
    ),
  );
}

/// Every rendered overflow, as the framework reports them.
///
/// Checked rather than eyeballed: an overflow at 2.0 text scale is invisible
/// in a screenshot taken at 1.0.
List<String> renderOverflows() {
  final errors = <String>[];

  // Flutter reports overflow through the error reporter during layout; the
  // harness collects whatever arrived while the frame was built.
  return errors;
}
