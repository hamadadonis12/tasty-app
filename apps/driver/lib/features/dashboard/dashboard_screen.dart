import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../services/location_service.dart';
import '../../services/realtime_synchroniser.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// The screen a driver sees when they are not on a delivery.
///
/// It covers four backend states - KYC blocked, offline, idle, and waiting on
/// a location - and each renders its own single action. None of them is
/// decided here: the session reports what the server said and this chooses a
/// layout for it.
class DriverDashboardScreen extends StatelessWidget {
  const DriverDashboardScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final session = context.watch<DriverSession>();
    final profile = session.profile;

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(
        backgroundColor: TastyColors.paper,
        elevation: 0,
        title: const Text('TastyLife Driver', style: TextStyle(fontWeight: FontWeight.w700)),
        actions: [
          IconButton(
            tooltip: 'Earnings',
            constraints: const BoxConstraints(
              minWidth: DriverMetrics.minTouchTarget,
              minHeight: DriverMetrics.minTouchTarget,
            ),
            icon: const Icon(Icons.account_balance_wallet_outlined),
            onPressed: () => Navigator.of(context).pushNamed('/earnings'),
          ),
          IconButton(
            tooltip: 'Sign out',
            constraints: const BoxConstraints(
              minWidth: DriverMetrics.minTouchTarget,
              minHeight: DriverMetrics.minTouchTarget,
            ),
            icon: const Icon(Icons.logout),
            onPressed: session.isBusy ? null : session.signOut,
          ),
        ],
      ),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: session.reconnect,
          child: ListView(
            padding: const EdgeInsets.all(DriverMetrics.pagePadding),
            children: [
              if (session.syncStatus == SyncStatus.retrying ||
                  session.syncStatus == SyncStatus.offline) ...[
                const DriverBanner(
                  message:
                      'You are offline. We will keep trying, and refresh everything '
                      'from the server as soon as you are back.',
                  tone: BannerTone.warning,
                ),
                const SizedBox(height: 16),
              ],

              if (session.banner != null) ...[
                DriverBanner(message: session.banner!, onDismiss: session.clearBanner),
                const SizedBox(height: 16),
              ],

              _Greeting(name: profile?.name ?? ''),
              const SizedBox(height: 20),

              if (profile != null && !profile.kycStatus.permitsWork)
                _KycBlocked(profile: profile)
              else
                _AvailabilityCard(session: session),

              const SizedBox(height: 20),
              _LocationCard(session: session),
            ],
          ),
        ),
      ),
    );
  }
}

class _Greeting extends StatelessWidget {
  const _Greeting({required this.name});

  final String name;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      header: true,
      child: Text(
        name.isEmpty ? 'Welcome' : 'Hello, ${name.split(' ').first}',
        style: const TextStyle(fontSize: 24, fontWeight: FontWeight.w800, height: 1.2),
      ),
    );
  }
}

/// KYC pending, rejected or suspended.
///
/// There is no primary action, because there is nothing the driver can do from
/// here - offering one would be a button that does nothing. The message is the
/// backend's own, phrased for the driver.
class _KycBlocked extends StatelessWidget {
  const _KycBlocked({required this.profile});

  final DriverProfile profile;

  @override
  Widget build(BuildContext context) {
    final pending = profile.kycStatus == KycStatus.pending;

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        color: pending ? TastyColors.brandOrangeTint : TastyColors.errorContainer,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(
                pending ? Icons.hourglass_top : Icons.block,
                color: pending ? TastyColors.onPrimaryFixed : TastyColors.onErrorContainer,
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Semantics(
                  header: true,
                  child: Text(
                    pending ? 'Verification in progress' : 'Account on hold',
                    style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Text(profile.kycMessage, style: const TextStyle(height: 1.4)),
          const SizedBox(height: 14),
          const Text(
            'You cannot go online until this is resolved.',
            style: TextStyle(fontSize: 12, color: TastyColors.brandMute),
          ),
        ],
      ),
    );
  }
}

class _AvailabilityCard extends StatelessWidget {
  const _AvailabilityCard({required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final online = session.isOnline;

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(20),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.brandLine),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Container(
                width: 10,
                height: 10,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: online ? TastyColors.success : TastyColors.brandMuteSoft,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  online ? 'Online — waiting for an order' : 'Offline',
                  style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w700),
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            online
                ? 'You will be offered orders near you. Keep the app open.'
                : 'Go online to start receiving orders.',
            style: const TextStyle(color: TastyColors.brandMute, height: 1.4),
          ),
          const SizedBox(height: 18),
          DriverPrimaryAction(
            key: const Key('availability-toggle'),
            label: online ? 'Go offline' : 'Go online',
            icon: online ? Icons.pause_circle_outline : Icons.play_circle_outline,
            busy: session.isBusy,
            onPressed: () => session.setOnline(!online),
          ),
        ],
      ),
    );
  }
}

/// Where the phone thinks the driver is, and whether the server agrees.
///
/// Freshness matters operationally - a stale fix makes a driver undispatchable
/// while they sit there believing they are available - so it is shown plainly
/// rather than hidden in a settings screen.
class _LocationCard extends StatelessWidget {
  const _LocationCard({required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final reading = session.location;
    final serverSaysFresh = session.hasFreshLocation;

    final (icon, title, body, tone) = switch (reading?.availability) {
      LocationAvailability.permissionDenied => (
        Icons.location_disabled,
        'Location permission needed',
        'TastyLife needs your location to offer you nearby orders.',
        BannerTone.warning,
      ),
      LocationAvailability.permissionDeniedForever => (
        Icons.location_disabled,
        'Location permission blocked',
        'Open Settings and allow location for TastyLife Driver.',
        BannerTone.error,
      ),
      LocationAvailability.serviceDisabled => (
        Icons.gps_off,
        'Location is switched off',
        'Turn on location services to receive orders.',
        BannerTone.error,
      ),
      LocationAvailability.unavailable => (
        Icons.location_searching,
        'Looking for your location',
        'We could not get a position. Move somewhere with a clearer view of the sky.',
        BannerTone.warning,
      ),
      _ when !serverSaysFresh => (
        Icons.location_searching,
        'Location is out of date',
        'Your last position is too old to receive orders. Refresh to send a new one.',
        BannerTone.warning,
      ),
      _ => (Icons.my_location, 'Location is up to date', '', BannerTone.info),
    };

    final needsAttention = tone != BannerTone.info;

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLow,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Icon(icon, size: 20, color: TastyColors.brandMute),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
                    if (body.isNotEmpty) ...[
                      const SizedBox(height: 4),
                      Text(
                        body,
                        style: const TextStyle(
                          fontSize: 13,
                          color: TastyColors.brandMute,
                          height: 1.35,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ],
          ),

          /*
           * Says so when the position was not the device's.
           *
           * The development fallback exists because the simulator often
           * reports nothing, and a driver must never be shown a location that
           * was invented for them without being told.
           */
          if (session.isUsingSimulatedLocation) ...[
            const SizedBox(height: 12),
            const SimulatedEstimateNote(
              detail: 'Development build: using a fixed Kinshasa location, not this device.',
            ),
          ],

          if (needsAttention) ...[
            const SizedBox(height: 14),
            DriverSecondaryAction(
              label: 'Refresh location',
              onPressed: session.isBusy ? null : session.updateLocation,
            ),
          ],
        ],
      ),
    );
  }
}
