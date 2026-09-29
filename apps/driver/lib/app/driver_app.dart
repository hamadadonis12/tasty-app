import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../features/earnings/earnings_screen.dart';
import '../features/session/driver_session.dart';
import '../features/shell/driver_shell.dart';
import 'app_config.dart';

class DriverApp extends StatefulWidget {
  const DriverApp({super.key, required this.session, required this.config});

  final DriverSession session;
  final AppConfig config;

  @override
  State<DriverApp> createState() => _DriverAppState();
}

class _DriverAppState extends State<DriverApp> with WidgetsBindingObserver {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) => widget.session.restore());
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
  }

  @override
  Widget build(BuildContext context) {
    return ChangeNotifierProvider<DriverSession>.value(
      value: widget.session,
      child: MaterialApp(
        title: 'TastyLife Driver',
        theme: TastyTheme.defaultTheme,
        debugShowCheckedModeBanner: false,
        home: const DriverShell(),
        routes: {'/earnings': (_) => const EarningsScreen()},
      ),
    );
  }
}
