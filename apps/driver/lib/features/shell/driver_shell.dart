import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../ui/driver_ui.dart';
import '../auth/login_screen.dart';
import '../dashboard/dashboard_screen.dart';
import '../delivery/delivery_screen.dart';
import '../offers/offer_screen.dart';
import '../onboarding/location_permission_screen.dart';
import '../session/driver_session.dart';
import '../../l10n/app_localizations.dart';
import '../privacy/analytics_consent.dart';

/// Chooses the screen from the state the server reported.
///
/// This is the single place routing happens, and it is a pure function of
/// session state. There is no path where the app navigates itself somewhere
/// because it expects the backend to catch up - if the server says the driver
/// is idle, the driver sees idle, even if they tapped Accept a moment ago.
class DriverShell extends StatelessWidget {
  const DriverShell({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.watch<DriverSession>();

    if (session.updateRequired) return const _UpdateRequired();

    return switch (session.authState) {
      AuthState.unknown => session.waitingForSignal ? const _WaitingForSignal() : const _Splash(),
      AuthState.signedOut => const DriverLoginScreen(),
      AuthState.sessionExpired => const _SessionExpired(),
      AuthState.signedIn => _signedIn(session),
    };
  }

  Widget _signedIn(DriverSession session) {
    final delivery = session.delivery;
    final offer = session.pendingOffer;

    // A second order for the trip (grouped deliveries, G-124) is the one
    // offer shown over a delivery: it lasts seconds and is about this trip.
    if (delivery != null && !delivery.stage.isTerminal && offer != null && offer.isGrouped) {
      return OfferScreen(offer: offer);
    }

    // An active delivery outranks everything. A driver holding someone's
    // dinner should not be looking at an availability toggle.
    if (delivery != null && !delivery.stage.isTerminal) {
      return DeliveryScreen(delivery: delivery, alsoCarrying: session.activity?.alsoCarrying ?? const []);
    }

    if (offer != null && session.stage != DeliveryStage.offline) {
      return OfferScreen(offer: offer);
    }

    // First launch, location never allowed: say why before the phone asks.
    if (session.needsLocationExplainer) return const LocationPermissionScreen();

    // Asks "Help improve the app?" once, when the account has no answer (B3).
    return const AnalyticsConsentPrompt(child: DriverDashboardScreen());
  }
}

/// This version is no longer served (audit G-116).
class _UpdateRequired extends StatelessWidget {
  const _UpdateRequired();

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Scaffold(
      backgroundColor: TastyColors.paper,
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            key: const Key('update-required'),
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Center(child: DriverIllustration(icon: Icons.system_update)),
              const SizedBox(height: 20),
              Text(
                l.updateRequiredTitle,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 8),
              Text(l.updateRequiredBody, textAlign: TextAlign.center),
            ],
          ),
        ),
      ),
    );
  }
}

class _Splash extends StatelessWidget {
  const _Splash();

  @override
  Widget build(BuildContext context) {
    return const Scaffold(
      backgroundColor: TastyColors.surfaceContainerLowest,
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            DriverIllustration(icon: Icons.delivery_dining, size: 120),
            SizedBox(height: 28),
            SizedBox(
              width: 28,
              height: 28,
              child: CircularProgressIndicator(strokeWidth: 3, color: TastyColors.brandOrange),
            ),
          ],
        ),
      ),
    );
  }
}

/// Opened with no signal and a stored sign-in (RM-49): the driver is still
/// signed in, and the app says so rather than showing the sign-in screen.
/// The session tries again by itself; the button is for the impatient.
class _WaitingForSignal extends StatefulWidget {
  const _WaitingForSignal();

  @override
  State<_WaitingForSignal> createState() => _WaitingForSignalState();
}

class _WaitingForSignalState extends State<_WaitingForSignal> {
  bool _trying = false;

  Future<void> _tryAgain() async {
    setState(() => _trying = true);
    await context.read<DriverSession>().retryStoredSignIn();
    if (mounted) setState(() => _trying = false);
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Scaffold(
      backgroundColor: TastyColors.paper,
      body: SafeArea(
        child: DriverPlaceholder(
          key: const Key('waiting-for-signal'),
          icon: Icons.signal_cellular_connected_no_internet_4_bar,
          title: l.waitingForSignalTitle,
          body: l.waitingForSignalBody,
          action: SizedBox(
            width: 220,
            child: DriverPrimaryAction(
              key: const Key('waiting-for-signal-retry'),
              label: l.tryAgain,
              onPressed: _trying ? null : _tryAgain,
            ),
          ),
        ),
      ),
    );
  }
}

/// The session ended while the app was open.
///
/// A separate screen from the login form because the reason matters: a driver
/// who was suspended mid-shift, or whose token was revoked, is owed an
/// explanation rather than being silently returned to a blank sign-in.
class _SessionExpired extends StatelessWidget {
  const _SessionExpired();

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();

    return Scaffold(
      backgroundColor: TastyColors.paper,
      body: SafeArea(
        child: DriverPlaceholder(
          icon: Icons.lock_outline,
          title: l.sessionEnded,
          body: session.banner ?? l.signInAgain,
          action: SizedBox(
            width: 220,
            child: DriverPrimaryAction(
              key: const Key('session-expired-signin'),
              label: l.signIn,
              onPressed: session.signOut,
            ),
          ),
        ),
      ),
    );
  }
}
