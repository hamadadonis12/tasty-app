import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/delivery_models.dart';
import '../../domain/models/driver_models.dart';
import '../../services/location_service.dart';
import '../../services/offer_alert_settings.dart';
import '../../services/realtime_synchroniser.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';
import '../agreement/agreement_screen.dart';
import '../payout/payout_account_screen.dart';
import '../signup/documents_screen.dart';
import '../../l10n/app_localizations.dart';
import '../../app/locale_controller.dart';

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
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final profile = session.profile;

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(
        backgroundColor: TastyColors.paper,
        elevation: 0,
        title: Text(l.appTitle, style: const TextStyle(fontWeight: FontWeight.w700)),
        actions: [
          const _LanguageMenu(),
          IconButton(
            tooltip: l.earnings,
            constraints: const BoxConstraints(
              minWidth: DriverMetrics.minTouchTarget,
              minHeight: DriverMetrics.minTouchTarget,
            ),
            icon: const Icon(Icons.account_balance_wallet_outlined),
            onPressed: () => Navigator.of(context).pushNamed('/earnings'),
          ),
          IconButton(
            tooltip: l.signOut,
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
                DriverBanner(message: l.offlineBanner, tone: BannerTone.warning),
                const SizedBox(height: 16),
              ],

              if (session.banner != null) ...[
                DriverBanner(message: session.banner!, onDismiss: session.clearBanner),
                const SizedBox(height: 16),
              ],

              if (session.endedNotice != null) ...[
                _EndedNotice(ended: session.endedNotice!, onDismiss: session.dismissEnded),
                const SizedBox(height: 16),
              ],

              _Greeting(name: profile?.name ?? ''),
              const SizedBox(height: 20),

              // A document ran out or soon will (audit G-121). Only shown when
              // the server says so, so the screen is unchanged otherwise.
              if (profile != null && profile.kycStatus.permitsWork && profile.needsDocumentRenewal) ...[
                _DocumentRenewal(expired: profile.expiredDocuments.isNotEmpty),
                const SizedBox(height: 16),
              ],

              // Offers that could not ring on a locked phone (RM-47). Shown
              // only when Android says so.
              // New driver terms to accept before going online (G-121).
              if (profile != null && profile.kycStatus.permitsWork && profile.mustAcceptAgreement) ...[
                const _AgreementRequired(),
                const SizedBox(height: 16),
              ],

              if (profile != null && profile.kycStatus.permitsWork) const OfferAlertCheck(),

              if (profile != null && !profile.kycStatus.permitsWork)
                _KycBlocked(profile: profile)
              else
                _AvailabilityCard(session: session),

              const SizedBox(height: 20),
              _LocationCard(session: session),

              // Where earnings are paid, masked (G-121).
              if (profile != null) ...[
                const SizedBox(height: 12),
                _PayoutLink(label: profile.payoutAccount),
              ],
            ],
          ),
        ),
      ),
    );
  }
}

/// Why the delivery left this screen (audit DA-08), and what to do with
/// the food if the driver already has it.
class _EndedNotice extends StatelessWidget {
  const _EndedNotice({required this.ended, required this.onDismiss});

  final EndedDelivery ended;
  final VoidCallback onDismiss;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final reference = ended.orderReference ?? '';
    final headline = ended.reassigned ? l.deliveryReassigned(reference) : l.deliveryCancelled(reference);
    final reason = ended.reason;

    return Container(
      key: const Key('ended-notice'),
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(color: TastyColors.warningContainer, borderRadius: TastyRadii.mdRadius),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(headline, style: const TextStyle(fontWeight: FontWeight.w700, color: TastyColors.onWarningContainer)),
          if (reason != null && reason.isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(l.endedReason(reason), style: const TextStyle(color: TastyColors.onWarningContainer)),
          ],
          if (ended.hadFood) ...[
            const SizedBox(height: 8),
            Text(l.endedWithFood, style: const TextStyle(color: TastyColors.onWarningContainer)),
            DriverCallButton(label: l.callOperations, number: supportPhone),
          ],
          Align(
            alignment: Alignment.centerRight,
            child: TextButton(onPressed: onDismiss, child: Text(l.understood)),
          ),
        ],
      ),
    );
  }
}

/// Says when this phone would not ring for an offer with the app closed, and
/// opens the settings page that fixes it (RM-47): notifications turned off,
/// or, on Android 14 and later, offers not allowed to open full screen.
///
/// Checked again whenever the app comes back, so the card goes away as soon
/// as the driver returns from the settings.
class OfferAlertCheck extends StatefulWidget {
  const OfferAlertCheck({super.key, this.settings = const OfferAlertSettings()});

  final OfferAlertSettings settings;

  @override
  State<OfferAlertCheck> createState() => _OfferAlertCheckState();
}

class _OfferAlertCheckState extends State<OfferAlertCheck> with WidgetsBindingObserver {
  OfferAlertStatus _status = OfferAlertStatus.ok;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _check();
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _check();
  }

  Future<void> _check() async {
    final status = await widget.settings.status();
    if (mounted) setState(() => _status = status);
  }

  @override
  Widget build(BuildContext context) {
    if (!_status.needsAttention) return const SizedBox.shrink();

    final l = AppLocalizations.of(context);
    final notificationsOff = !_status.notifications;

    return Padding(
      padding: const EdgeInsets.only(bottom: 16),
      child: Column(
        key: const Key('offer-alerts-check'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          DriverBanner(
            message: notificationsOff ? l.offerAlertsOff : l.offerAlertsNotFullScreen,
            tone: notificationsOff ? BannerTone.error : BannerTone.warning,
          ),
          const SizedBox(height: 8),
          OutlinedButton.icon(
            key: const Key('offer-alerts-settings'),
            onPressed: widget.settings.openSettings,
            icon: const Icon(Icons.notifications_active_outlined),
            label: Text(notificationsOff ? l.openSettings : l.offerAlertsAllow),
          ),
        ],
      ),
    );
  }
}

class _DocumentRenewal extends StatelessWidget {
  const _DocumentRenewal({required this.expired});

  /// A required document has already expired: the driver cannot go online.
  final bool expired;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Column(
      key: const Key('document-renewal'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        DriverBanner(
          message: expired ? l.documentsExpiredBanner : l.documentsExpiringBanner,
          tone: expired ? BannerTone.error : BannerTone.warning,
        ),
        const SizedBox(height: 8),
        OutlinedButton.icon(
          key: const Key('document-renew'),
          onPressed: () => Navigator.of(context).push(
            MaterialPageRoute<void>(builder: (_) => const DriverDocumentsScreen()),
          ),
          icon: const Icon(Icons.badge_outlined),
          label: Text(l.documentsRenew),
        ),
      ],
    );
  }
}

/// The driver terms in force are not accepted yet (tracker G-121): the server
/// will not put the driver online until they are.
class _AgreementRequired extends StatelessWidget {
  const _AgreementRequired();

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Column(
      key: const Key('agreement-required'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        DriverBanner(message: l.driverTermsBanner, tone: BannerTone.warning),
        const SizedBox(height: 8),
        OutlinedButton.icon(
          key: const Key('agreement-read'),
          onPressed: () => Navigator.of(context).push(
            MaterialPageRoute<bool>(builder: (_) => const DriverAgreementScreen()),
          ),
          icon: const Icon(Icons.description_outlined),
          label: Text(l.driverTermsRead),
        ),
      ],
    );
  }
}

/// Where the driver is paid, and the way to change it (tracker G-121).
class _PayoutLink extends StatelessWidget {
  const _PayoutLink({required this.label});

  /// Masked, or null while no account is checked.
  final String? label;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return OutlinedButton.icon(
      key: const Key('payout-link'),
      onPressed: () => Navigator.of(context).push(
        MaterialPageRoute<void>(builder: (_) => const PayoutAccountScreen()),
      ),
      icon: const Icon(Icons.account_balance_outlined),
      label: Text(label == null ? l.payoutTitle : '${l.payoutInUse} $label'),
    );
  }
}

class _Greeting extends StatelessWidget {
  const _Greeting({required this.name});

  final String name;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Semantics(
      header: true,
      child: Text(
        name.isEmpty ? l.welcome : l.hello(name.split(' ').first),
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
    final l = AppLocalizations.of(context);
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
                    pending ? l.verificationInProgress : l.accountOnHold,
                    style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 10),
          Text(profile.kycMessage, style: const TextStyle(height: 1.4)),
          const SizedBox(height: 14),
          Text(l.cannotGoOnline, style: TextStyle(fontSize: 12, color: TastyColors.brandMute)),
          // Where the documents are sent from (audit DA-20).
          if (profile.kycStatus == KycStatus.pending || profile.kycStatus == KycStatus.rejected) ...[
            const SizedBox(height: 12),
            OutlinedButton.icon(
              key: const Key('kyc-documents'),
              onPressed: () => Navigator.of(context).push(
                MaterialPageRoute<void>(builder: (_) => const DriverDocumentsScreen()),
              ),
              icon: const Icon(Icons.badge_outlined),
              label: Text(l.myDocuments),
            ),
          ],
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
    final l = AppLocalizations.of(context);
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
                  online ? l.statusOnlineWaiting : l.statusOffline,
                  style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w700),
                ),
              ),
            ],
          ),
          const SizedBox(height: 8),
          Text(
            online ? l.onlineHint : l.offlineHint,
            style: const TextStyle(color: TastyColors.brandMute, height: 1.4),
          ),
          const SizedBox(height: 18),
          DriverPrimaryAction(
            key: const Key('availability-toggle'),
            label: online ? l.goOffline : l.goOnline,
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
    final l = AppLocalizations.of(context);
    final reading = session.location;
    final availability = reading?.availability;
    final serverSaysFresh = session.hasFreshLocation;

    final (icon, title, body, tone) = switch (reading?.availability) {
      LocationAvailability.permissionDenied => (
        Icons.location_disabled,
        l.locationPermissionNeeded,
        l.locationPermissionNeededDetail,
        BannerTone.warning,
      ),
      LocationAvailability.permissionDeniedForever => (
        Icons.location_disabled,
        l.locationBlocked,
        l.locationBlockedDetail,
        BannerTone.error,
      ),
      LocationAvailability.serviceDisabled => (
        Icons.gps_off,
        l.locationOff,
        l.locationOffDetail,
        BannerTone.error,
      ),
      LocationAvailability.unavailable => (
        Icons.location_searching,
        l.locationSearching,
        l.locationSearchingDetail,
        BannerTone.warning,
      ),
      _ when !serverSaysFresh => (
        Icons.location_searching,
        l.locationStale,
        l.locationStaleDetail,
        BannerTone.warning,
      ),
      _ => (Icons.my_location, l.locationFresh, '', BannerTone.info),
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
            SimulatedEstimateNote(detail: l.simulatedLocation),
          ],

          if (needsAttention) ...[
            const SizedBox(height: 14),
            // Refused for good, or switched off: only the phone's settings
            // can fix it, so the button goes there (audit DA-14).
            if (availability == LocationAvailability.permissionDeniedForever ||
                availability == LocationAvailability.serviceDisabled) ...[
              DriverSecondaryAction(
                key: const Key('open-location-settings'),
                label: l.openSettings,
                onPressed: session.openLocationSettings,
              ),
              const SizedBox(height: 8),
            ],
            DriverSecondaryAction(
              label: l.refreshLocation,
              onPressed: session.isBusy ? null : session.updateLocation,
            ),
          ],
        ],
      ),
    );
  }
}

/// The three languages, each named in itself.
///
/// The choice is stored on the phone and sent with every request, so the
/// server's own messages follow it too.
class _LanguageMenu extends StatelessWidget {
  const _LanguageMenu();

  @override
  Widget build(BuildContext context) {
    final locale = context.watch<LocaleController>();

    return PopupMenuButton<Locale>(
      key: const Key('language-menu'),
      tooltip: AppLocalizations.of(context).language,
      icon: const Icon(Icons.translate),
      initialValue: locale.locale,
      onSelected: locale.choose,
      itemBuilder: (context) => [
        for (final option in LocaleController.supported)
          CheckedPopupMenuItem<Locale>(
            value: option,
            checked: option == locale.locale,
            child: Text(LocaleController.nativeName(option)),
          ),
      ],
    );
  }
}
