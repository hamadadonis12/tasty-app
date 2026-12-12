import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../features/calls/driver_calls.dart';
import '../features/earnings/earnings_screen.dart';
import '../features/remote_config/remote_config_gate.dart';
import '../features/session/driver_session.dart';
import '../features/shell/driver_shell.dart';
import '../l10n/app_localizations.dart';
import '../services/maps_key.dart';
import '../services/remote_config.dart';
import '../ui/driver_map.dart';
import 'app_config.dart';
import 'locale_controller.dart';

class DriverApp extends StatefulWidget {
  const DriverApp({
    super.key,
    required this.session,
    required this.config,
    required this.locale,
    this.mapsKey = const MapsKey(),
    this.remoteConfig,
  });

  final DriverSession session;
  final AppConfig config;
  final LocaleController locale;

  /// Asks the native side whether the build has a Google Maps key.
  final MapsKey mapsKey;

  /// Maintenance mode and updates set by the team (enterprise gaps A8);
  /// null in tests that do not install it.
  final RemoteConfigController? remoteConfig;

  @override
  State<DriverApp> createState() => _DriverAppState();
}

class _DriverAppState extends State<DriverApp> with WidgetsBindingObserver {
  /// The native side found a Maps key in this build.
  bool _mapsKeyPresent = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    // The key is in native configuration; ask there rather than trusting a
    // build switch someone may forget (docs/map-first.md, "How the app knows there is a key").
    if (!widget.config.googleMapsConfigured) {
      widget.mapsKey.present().then((present) {
        if (present && mounted) setState(() => _mapsKeyPresent = true);
      });
    }
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      await widget.session.restore();

      /*
       * Development builds may sign themselves in.
       *
       * Only when DRIVER_DEV_TOOLS is set and both credentials were supplied
       * at build time. It exists because the simulator cannot be driven by
       * tap, so no screen past this one is otherwise reachable for review.
       */
      if (widget.config.hasDevelopmentSignIn && widget.session.authState == AuthState.signedOut) {
        await widget.session.signIn(
          identifier: widget.config.developmentIdentifier,
          password: widget.config.developmentPassword,
        );
      }
    });
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    /*
     * Coming back to the foreground refetches everything.
     *
     * The app may have been backgrounded for an hour: an offer expired, a
     * delivery was reassigned by an administrator, the account was suspended.
     * Whatever is on screen is a photograph of a moment that has passed, and
     * the only safe move is to ask the server again rather than trust it.
     */
    if (state == AppLifecycleState.resumed && widget.session.authState == AuthState.signedIn) {
      widget.session.reconnect();
    }

    // Put away: the offline map stops following the phone until it is back.
    if (state == AppLifecycleState.paused || state == AppLifecycleState.hidden) {
      widget.session.appPaused();
    }

    // Opened without signal and still waiting: the signal may be back.
    if (state == AppLifecycleState.resumed && widget.session.waitingForSignal) {
      widget.session.retryStoredSignIn();
    }
  }

  @override
  Widget build(BuildContext context) {
    // A Google street map whenever this build has a Maps key; a "Map
    // unavailable" card otherwise (lib/ui/driver_map.dart).
    return StreetMapAvailability(
      enabled: widget.config.googleMapsConfigured || _mapsKeyPresent,
      child: MultiProvider(
      providers: [
        ChangeNotifierProvider<DriverSession>.value(value: widget.session),
        ChangeNotifierProvider<LocaleController>.value(value: widget.locale),
      ],
      child: ListenableBuilder(
        listenable: widget.locale,
        builder: (context, _) => MaterialApp(
          onGenerateTitle: (context) => AppLocalizations.of(context).appTitle,
          theme: TastyTheme.defaultTheme,
          debugShowCheckedModeBanner: false,
          locale: widget.locale.locale,
          supportedLocales: LocaleController.supported,
          localizationsDelegates: LocaleController.delegates,
          // The call screen over every page, when a call is on.
          builder: (context, child) => DriverCallOverlay(child: child ?? const SizedBox.shrink()),
          home: RemoteConfigGate(controller: widget.remoteConfig, child: const DriverShell()),
          routes: {'/earnings': (_) => const EarningsScreen()},
        ),
      ),
      ),
    );
  }
}
