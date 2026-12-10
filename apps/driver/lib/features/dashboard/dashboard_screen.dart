import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../domain/models/delivery_models.dart';
import '../../domain/models/driver_models.dart';
import '../../services/location_service.dart';
import '../../services/offer_alert_settings.dart';
import '../../services/realtime_synchroniser.dart';
import '../../ui/driver_map.dart';
import '../../ui/driver_ui.dart';
import '../../ui/map_sheet.dart';
import '../session/driver_session.dart';
import '../agreement/agreement_screen.dart';
import '../earnings/earnings_screen.dart';
import '../shell/driver_menu.dart';
import '../signup/documents_screen.dart';
import '../../l10n/app_localizations.dart';

/// Home, when the driver is not on a delivery: the map, map first.
///
/// The map fills the screen with the driver's position. On top: the menu, a
/// large Online/Offline switch and what has been earned. At the bottom, a
/// sheet with the driver's status, anything that needs their attention, and
/// the location details.
///
/// It covers four backend states - KYC blocked, offline, idle, and waiting on
/// a location - and none of them is decided here: the session reports what
/// the server said and this chooses a layout for it.
class DriverDashboardScreen extends StatefulWidget {
  const DriverDashboardScreen({super.key});

  @override
  State<DriverDashboardScreen> createState() => _DriverDashboardScreenState();
}

class _DriverDashboardScreenState extends State<DriverDashboardScreen> {
  bool _expanded = true;

  @override
  void initState() {
    super.initState();
    // What has been earned, for the chip at the top. Read once here; the
    // session reloads it after every completed delivery.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final session = context.read<DriverSession>();
      if (session.canWork && session.earnings == null) session.refreshEarnings();
    });
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final session = context.watch<DriverSession>();
    final profile = session.profile;
    final size = MediaQuery.sizeOf(context);
    final blocked = profile != null && !profile.kycStatus.permitsWork;
    final me = session.location?.position;

    return Scaffold(
      backgroundColor: TastyColors.surfaceContainer,
      drawer: const DriverMenu(),
      body: Stack(
        children: [
          Positioned.fill(
            child: DriverMap(
              markers: [
                if (me != null)
                  DriverMapMarker(kind: DriverMapMarkerKind.driver, point: DriverMapPoint(me.lat, me.lng), label: l.mapYou),
              ],
              padding: EdgeInsets.only(
                top: MediaQuery.paddingOf(context).top + 150,
                bottom: size.height * (_expanded ? DriverMapSheet.openFraction : DriverMapSheet.closedFraction),
              ),
              emptyMessage: l.mapNoPosition,
            ),
          ),

          // The menu, the switch and the earnings, over the top of the map.
          Positioned(
            top: 0,
            left: 0,
            right: 0,
            child: SafeArea(
              bottom: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Builder(
                          builder: (context) => MapFloatingButton(
                            key: const Key('open-menu'),
                            icon: Icons.menu,
                            tooltip: l.openMenu,
                            onPressed: () => Scaffold.of(context).openDrawer(),
                          ),
                        ),
                        const SizedBox(width: 12),
                        // No switch while the account is blocked: it would
                        // be a button that does nothing.
                        if (!blocked) Expanded(child: _OnlineSwitch(session: session)),
                      ],
                    ),
                    if (!blocked && session.earnings != null) ...[
                      const SizedBox(height: 10),
                      _EarningsChip(session: session),
                    ],
                  ],
                ),
              ),
            ),
          ),

          Align(
            alignment: Alignment.bottomCenter,
            child: DriverMapSheet(
              expanded: _expanded,
              onExpandedChanged: (value) => setState(() => _expanded = value),
              onRefresh: session.reconnect,
              summary: [
                if (blocked) _KycBlocked(profile: profile!) else _StatusLine(online: session.isOnline),

                if (session.syncStatus == SyncStatus.retrying || session.syncStatus == SyncStatus.offline) ...[
                  const SizedBox(height: 12),
                  DriverBanner(message: l.offlineBanner, tone: BannerTone.warning),
                ],

                if (session.banner != null) ...[
                  const SizedBox(height: 12),
                  DriverBanner(message: session.banner!, onDismiss: session.clearBanner),
                ],

                if (session.endedNotice != null) ...[
                  const SizedBox(height: 12),
                  _EndedNotice(ended: session.endedNotice!, onDismiss: session.dismissEnded),
                ],

                // New driver terms to accept before going online (G-121).
                if (profile != null && profile.kycStatus.permitsWork && profile.mustAcceptAgreement) ...[
                  const SizedBox(height: 12),
                  const _AgreementRequired(),
                ],

                // A document ran out or soon will (audit G-121). Only shown
                // when the server says so.
                if (profile != null && profile.kycStatus.permitsWork && profile.needsDocumentRenewal) ...[
                  const SizedBox(height: 12),
                  _DocumentRenewal(expired: profile.expiredDocuments.isNotEmpty),
                ],

                // Offers that could not ring on a locked phone (RM-47). Shown
                // only when Android says so.
                if (profile != null && profile.kycStatus.permitsWork) ...[
                  const SizedBox(height: 12),
                  const OfferAlertCheck(),
                ],
              ],
              details: [
                _LocationCard(session: session),
                const SizedBox(height: 10),
                Text(
                  l.mapStraightLine,
                  textAlign: TextAlign.center,
                  style: const TextStyle(fontSize: 12, color: TastyColors.onSurfaceVariant, height: 1.35),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// The big switch at the top of the map.
///
/// It says what it does ("Go online", "Go offline") rather than what it is,
/// so a screen reader user hears the outcome. With new driver terms waiting
/// (G-121) the server will not put the driver online, so going online opens
/// the terms first and goes online once they are accepted.
class _OnlineSwitch extends StatelessWidget {
  const _OnlineSwitch({required this.session});

  final DriverSession session;

  Future<void> _toggle(BuildContext context) async {
    final online = session.isOnline;

    if (!online && (session.profile?.mustAcceptAgreement ?? false)) {
      final accepted = await Navigator.of(context).push<bool>(
        MaterialPageRoute<bool>(builder: (_) => const DriverAgreementScreen()),
      );
      if (accepted == true) await session.setOnline(true);
      return;
    }

    await session.setOnline(!online);
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final online = session.isOnline;
    final busy = session.isBusy;
    final label = online ? l.goOffline : l.goOnline;

    return Semantics(
      button: true,
      enabled: !busy,
      toggled: online,
      label: label,
      excludeSemantics: true,
      child: Material(
        key: const Key('availability-toggle'),
        color: online ? DriverColors.online : TastyColors.brandInk,
        shape: const StadiumBorder(side: BorderSide(color: Colors.white, width: 2)),
        elevation: 4,
        child: InkWell(
          customBorder: const StadiumBorder(),
          onTap: busy ? null : () => _toggle(context),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: DriverMetrics.largeTouchTarget),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(6, 6, 18, 6),
              child: Row(
                // The knob sits left when offline and right when online,
                // like a switch.
                textDirection: online ? TextDirection.rtl : TextDirection.ltr,
                children: [
                  Container(
                    width: 52,
                    height: 52,
                    decoration: const BoxDecoration(color: Colors.white, shape: BoxShape.circle),
                    child: busy
                        ? const Padding(
                            padding: EdgeInsets.all(14),
                            child: CircularProgressIndicator(strokeWidth: 3, color: TastyColors.brandInk),
                          )
                        : Icon(
                            Icons.power_settings_new,
                            size: 30,
                            color: online ? DriverColors.online : TastyColors.brandInk,
                          ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Text(
                      label,
                      textAlign: TextAlign.center,
                      textDirection: Directionality.of(context),
                      style: const TextStyle(color: Colors.white, fontSize: 19, fontWeight: FontWeight.w900),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// What has been earned in the period the earnings screen shows (today
/// unless the driver chose another), and the way into it.
class _EarningsChip extends StatelessWidget {
  const _EarningsChip({required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final earnings = session.earnings!;
    // An empty list of totals from the server means nothing earned yet.
    final amount = earnings.totals.isEmpty
        ? formatMoney(earnings.totalCentimes, earnings.currency)
        : formatMoney(earnings.headline.totalCentimes, earnings.headline.currency);
    final period = switch (session.earningsPeriod) {
      'week' => l.thisWeek,
      'month' => l.thisMonth,
      _ => l.today,
    };

    return Semantics(
      button: true,
      label: '${l.earnings}: $period, $amount',
      excludeSemantics: true,
      child: Material(
        key: const Key('earnings-chip'),
        color: TastyColors.surfaceContainerLowest,
        shape: const StadiumBorder(side: BorderSide(color: TastyColors.brandInk, width: 1.5)),
        elevation: 3,
        child: InkWell(
          customBorder: const StadiumBorder(),
          onTap: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const EarningsScreen())),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: DriverMetrics.minTouchTarget),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  const Icon(Icons.account_balance_wallet_outlined, size: 20, color: TastyColors.brandInk),
                  const SizedBox(width: 8),
                  Flexible(
                    child: Text(
                      '$period  $amount',
                      style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 16, color: TastyColors.brandInk),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Online and waiting, or offline: the first line of the sheet.
class _StatusLine extends StatelessWidget {
  const _StatusLine({required this.online});

  final bool online;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Semantics(
      liveRegion: true,
      child: Column(
        key: const Key('home-status'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Container(
                width: 14,
                height: 14,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: online ? DriverColors.online : TastyColors.brandMute,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  online ? l.statusOnlineWaiting : l.statusOffline,
                  style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900, color: TastyColors.brandInk),
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          Text(
            online ? l.onlineHint : l.offlineHint,
            style: const TextStyle(color: TastyColors.onSurfaceVariant, height: 1.4, fontSize: 15),
          ),
        ],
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
