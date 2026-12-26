import 'dart:async';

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
import '../cash/hand_in_cash_banner.dart';
import '../shifts/shift_card.dart';
import '../shifts/shift_request_sheet.dart';
import '../earnings/earnings_screen.dart';
import '../heatmap/busy_areas.dart';
import '../shell/driver_menu.dart';
import '../signup/documents_screen.dart';
import '../../l10n/app_localizations.dart';

/// Home, when the driver is not on a delivery: the map, map first.
///
/// Laid out like the leading rider apps. The map fills the screen and is
/// centred on the driver. On top: the driver's initials (the menu), where
/// they stand (Offline / Online), and what they have earned today. At the
/// bottom, one sheet: offline, today's figures and anything that stops them
/// going online, each as a row that fixes it, then a slide-to-go-online
/// control; online, "Looking for orders…" and a Go offline button.
///
/// It covers four backend states - KYC blocked, offline, idle, and waiting on
/// a location - and none of them is decided here: the session reports what
/// the server said and this chooses a layout for it. See docs/map-first.md.
class DriverDashboardScreen extends StatefulWidget {
  const DriverDashboardScreen({super.key});

  @override
  State<DriverDashboardScreen> createState() => _DriverDashboardScreenState();
}

class _DriverDashboardScreenState extends State<DriverDashboardScreen> {
  @override
  void initState() {
    super.initState();
    // What has been earned, for the top of the screen and the sheet. Read
    // once here; the session reloads it after every completed delivery.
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
    final company = profile?.company;
    final size = MediaQuery.sizeOf(context);
    final blocked = profile != null && !profile.kycStatus.permitsWork;
    final online = session.isOnline;
    final me = session.location?.position;
    final locating = me == null && session.locationAccess == LocationAccess.granted;

    return Scaffold(
      backgroundColor: TastyColors.brandOrangeTint,
      drawer: const DriverMenu(),
      body: Stack(
        children: [
          Positioned.fill(
            child: DriverMap(
              markers: [
                if (me != null)
                  DriverMapMarker(kind: DriverMapMarkerKind.driver, point: DriverMapPoint(me.lat, me.lng), label: l.mapYou),
              ],
              padding: EdgeInsets.only(top: MediaQuery.paddingOf(context).top + 140, bottom: size.height * 0.5),
              // While the first fix is on its way; otherwise the sheet says
              // what is wrong with the location, with the button that fixes it.
              emptyMessage: locating ? l.mapLocating : null,
              // Busy areas, while the driver has the layer on (B2).
              areas: blocked ? const [] : demandAreasOnMap(session.demandMap),
            ),
          ),

          // The driver, where they stand, and today's earnings.
          Positioned(
            top: 0,
            left: 0,
            right: 0,
            child: SafeArea(
              bottom: false,
              child: Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      children: [
                        Builder(
                          builder: (context) => _AvatarButton(
                            name: profile?.name ?? '',
                            photoUrl: profile?.photoUrl,
                            onPressed: () => Scaffold.of(context).openDrawer(),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Flexible(
                          child: Align(
                            alignment: AlignmentDirectional.centerStart,
                            child: DriverStatusPill(status: online ? DriverStatus.online : DriverStatus.offline),
                          ),
                        ),
                        // No earnings while the account is blocked: there
                        // is nothing to earn yet.
                        if (!blocked && session.earnings != null) ...[
                          const SizedBox(width: 10),
                          Flexible(
                            child: Align(
                              alignment: AlignmentDirectional.centerEnd,
                              child: _EarningsChip(session: session),
                            ),
                          ),
                        ],
                      ],
                    ),
                    const SizedBox(height: 12),
                    Row(
                      children: [
                        /*
                         * Only in a test build, which may use a fixed
                         * position because a simulator often reports none.
                         * A driver must never be shown an invented position
                         * without being told, so it is marked on the map.
                         */
                        if (session.isUsingSimulatedLocation)
                          DriverChip(
                            key: const Key('test-location'),
                            label: l.simulatedLocation,
                            background: TastyColors.surfaceContainerLowest,
                            foreground: TastyColors.brandInk,
                            icon: Icons.science_outlined,
                          ),
                        const Spacer(),
                        // Busy areas of the city (B2); not while blocked.
                        if (!blocked) ...[
                          DemandToggleButton(session: session),
                          const SizedBox(width: 10),
                        ],
                        MapFloatingButton(
                          key: const Key('locate-me'),
                          icon: Icons.my_location,
                          tooltip: l.centreOnMe,
                          onPressed: session.isBusy ? null : session.locateOnMap,
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ),
          ),

          Align(
            alignment: Alignment.bottomCenter,
            child: DriverMapSheet(
              expanded: true,
              onExpandedChanged: null,
              onRefresh: session.reconnect,
              summary: [
                if (blocked) _KycBlocked(profile: profile) else _StatusHeader(online: online),

                if (session.syncStatus == SyncStatus.retrying || session.syncStatus == SyncStatus.offline) ...[
                  const SizedBox(height: 14),
                  DriverBanner(message: l.offlineBanner, tone: BannerTone.warning),
                ],

                if (session.banner != null) ...[
                  const SizedBox(height: 14),
                  DriverBanner(message: session.banner!, onDismiss: session.clearBanner),
                ],

                if (session.endedNotice != null) ...[
                  const SizedBox(height: 14),
                  _EndedNotice(ended: session.endedNotice!, onDismiss: session.dismissEnded),
                ],

                // The delivery company paused the driver: say so and why (logistics portal redesign).
                if (!blocked && company != null && company.paused) ...[
                  const SizedBox(height: 14),
                  DriverBanner(
                    key: const Key('company-paused'),
                    tone: BannerTone.warning,
                    message: (company.pausedReason ?? '').isEmpty
                        ? l.companyPaused(company.name)
                        : l.companyPausedBecause(company.name, company.pausedReason ?? ''),
                  ),
                ],

                // More cash held than the city's warning amount (B2).
                if (!blocked && session.cashStatus != null && session.cashStatus!.needsHandIn) ...[
                  const SizedBox(height: 14),
                  HandInCashBanner(status: session.cashStatus!),
                ],

                // The shift the driver's fleet booked (fleet partners).
                if (!blocked && ShiftCard.shows(session.shiftSchedule)) ...[
                  const SizedBox(height: 14),
                  ShiftCard(schedule: session.shiftSchedule!, onRequest: () => showShiftRequestSheet(context)),
                ],

                if (!blocked) ...[
                  const SizedBox(height: 16),
                  _Blockers(session: session),
                  if (session.earnings != null) _TodaySummary(session: session),
                  if (session.showDemand) ...[
                    const SizedBox(height: 16),
                    BusyAreasCard(session: session),
                  ],
                ],
              ],
              // No going online while the account is blocked: it would be a
              // control that does nothing.
              action: blocked ? null : (online ? _GoOffline(session: session) : _GoOnline(session: session)),
            ),
          ),
        ],
      ),
    );
  }
}

/// The driver's initials, top left: opens the menu.
class _AvatarButton extends StatelessWidget {
  const _AvatarButton({required this.name, required this.onPressed, this.photoUrl});

  final String name;
  final String? photoUrl;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Semantics(
      button: true,
      label: l.openMenu,
      excludeSemantics: true,
      child: Material(
        key: const Key('open-menu'),
        color: Colors.transparent,
        shape: const CircleBorder(),
        child: InkWell(
          customBorder: const CircleBorder(),
          onTap: onPressed,
          child: Container(
            decoration: const BoxDecoration(shape: BoxShape.circle, boxShadow: DriverShadows.float),
            child: DriverAvatar(name: name, size: 52, photoUrl: photoUrl),
          ),
        ),
      ),
    );
  }
}

/// Slide to go online, in brand orange.
///
/// A slide rather than a tap, as in the leading rider apps: going online
/// starts offers ringing, and a phone in a pocket should not do that by
/// itself. It says what it does ("Go online"), so a screen reader user hears
/// the outcome, and a double tap confirms it for them. With new driver terms
/// waiting (G-121) the server will not put the driver online, so it opens
/// the terms first and goes online once they are accepted.
class _GoOnline extends StatelessWidget {
  const _GoOnline({required this.session});

  final DriverSession session;

  Future<void> _goOnline(BuildContext context) async {
    if (session.profile?.mustAcceptAgreement ?? false) {
      final accepted = await Navigator.of(context).push<bool>(
        MaterialPageRoute<bool>(builder: (_) => const DriverAgreementScreen()),
      );
      if (accepted == true) await session.setOnline(true);
      return;
    }

    await session.setOnline(true);
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return SwipeToConfirm(
      key: const Key('availability-toggle'),
      label: l.goOnline,
      brand: true,
      icon: Icons.power_settings_new,
      busy: session.isBusy,
      onConfirmed: session.isBusy ? null : () => _goOnline(context),
    );
  }
}

/// Going offline is one tap: it only stops offers, and nothing is lost.
class _GoOffline extends StatelessWidget {
  const _GoOffline({required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final busy = session.isBusy;

    return Semantics(
      button: true,
      enabled: !busy,
      toggled: true,
      label: l.goOffline,
      excludeSemantics: true,
      child: SizedBox(
        width: double.infinity,
        child: OutlinedButton.icon(
          key: const Key('availability-toggle'),
          onPressed: busy ? null : () => session.setOnline(false),
          icon: busy
              ? const SizedBox(width: 20, height: 20, child: CircularProgressIndicator(strokeWidth: 2.5))
              : const Icon(Icons.power_settings_new),
          label: Text(l.goOffline, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800)),
          style: OutlinedButton.styleFrom(
            foregroundColor: TastyColors.brandInk,
            minimumSize: const Size.fromHeight(DriverMetrics.largeTouchTarget),
            side: const BorderSide(color: TastyColors.brandInk, width: 2),
            shape: const StadiumBorder(),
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
    final amount = _amountOf(session.earnings!);
    final period = _periodLabel(l, session.earningsPeriod);

    return Semantics(
      button: true,
      label: '${l.earnings}: $period, $amount',
      excludeSemantics: true,
      child: Material(
        key: const Key('earnings-chip'),
        color: TastyColors.brandInk,
        shape: const StadiumBorder(),
        elevation: 6,
        shadowColor: Colors.black54,
        child: InkWell(
          customBorder: const StadiumBorder(),
          onTap: () => _openEarnings(context, session),
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: DriverMetrics.minTouchTarget),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
              child: Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  const Icon(Icons.account_balance_wallet_outlined, size: 20, color: TastyColors.brandOrange),
                  const SizedBox(width: 8),
                  Flexible(
                    child: Text(
                      amount,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 16, color: Colors.white),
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

/// The earnings screen; back on the home screen, today's figures again,
/// whatever period was looked at there.
Future<void> _openEarnings(BuildContext context, DriverSession session) async {
  await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const EarningsScreen()));
  if (session.earningsPeriod != 'today') await session.refreshEarnings(period: 'today');
}

String _amountOf(EarningsSummary earnings) => earnings.totals.isEmpty
    // An empty list of totals from the server means nothing earned yet.
    ? formatMoney(earnings.totalCentimes, earnings.currency)
    : formatMoney(earnings.headline.totalCentimes, earnings.headline.currency);

String _periodLabel(AppLocalizations l, String period) => switch (period) {
  'week' => l.thisWeek,
  'month' => l.thisMonth,
  _ => l.today,
};

/// Offline, or online and looking for orders: the first lines of the sheet.
class _StatusHeader extends StatelessWidget {
  const _StatusHeader({required this.online});

  final bool online;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Semantics(
      liveRegion: true,
      child: Row(
        key: const Key('home-status'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (online) ...[const _Pulse(), const SizedBox(width: 14)],
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  online ? l.lookingForOrders : l.youAreOffline,
                  style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w900, color: TastyColors.brandInk, height: 1.2),
                ),
                const SizedBox(height: 4),
                Text(
                  online ? l.onlineHint : l.offlineHint,
                  style: const TextStyle(color: TastyColors.onSurfaceVariant, height: 1.4, fontSize: 15),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// A soft orange pulse while looking for orders: something is happening,
/// without anything to read.
///
/// Driven by a timer that starts one short ripple at a time, with a pause
/// between, rather than an endless animation: the screen is still at rest
/// between ripples. Still, when the phone asks for less motion.
class _Pulse extends StatefulWidget {
  const _Pulse();

  @override
  State<_Pulse> createState() => _PulseState();
}

class _PulseState extends State<_Pulse> {
  static const _size = 44.0;
  Timer? _timer;
  int _beat = 0;

  @override
  void initState() {
    super.initState();
    _timer = Timer.periodic(const Duration(milliseconds: 1800), (_) {
      if (mounted) setState(() => _beat++);
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final still = MediaQuery.disableAnimationsOf(context);
    const dot = DecoratedBox(
      decoration: BoxDecoration(color: TastyColors.brandOrange, shape: BoxShape.circle),
      child: SizedBox(width: 18, height: 18),
    );

    return ExcludeSemantics(
      child: SizedBox(
        width: _size,
        height: _size,
        child: Stack(
          alignment: Alignment.center,
          children: [
            if (!still)
              TweenAnimationBuilder<double>(
                key: ValueKey(_beat),
                tween: Tween(begin: 0, end: 1),
                duration: const Duration(milliseconds: 1200),
                curve: Curves.easeOut,
                builder: (context, t, _) => Container(
                  width: 18 + (_size - 18) * t,
                  height: 18 + (_size - 18) * t,
                  decoration: BoxDecoration(
                    color: TastyColors.brandOrange.withValues(alpha: 0.45 * (1 - t)),
                    shape: BoxShape.circle,
                  ),
                ),
              ),
            dot,
          ],
        ),
      ),
    );
  }
}

/// Today at a glance: what was earned and how many deliveries, then time
/// online, the share of offers accepted and the rating. Those last three
/// appear only when the server sends them: no figure is made up here.
class _TodaySummary extends StatelessWidget {
  const _TodaySummary({required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final earnings = session.earnings!;
    final deliveries = earnings.deliveryCount;
    final online = earnings.onlineSeconds;
    final acceptance = earnings.acceptanceRate;
    final rating = session.profile?.rating;
    final english = Localizations.localeOf(context).languageCode == 'en';

    final tiles = <Widget>[
      DriverStatTile(
        key: const Key('stat-earned'),
        icon: Icons.payments_outlined,
        value: _amountOf(earnings),
        label: l.earned,
      ),
      DriverStatTile(
        key: const Key('stat-deliveries'),
        icon: Icons.delivery_dining_outlined,
        value: '$deliveries',
        label: deliveries == 1 ? l.deliveryOne : l.deliveriesLabel,
      ),
      if (online != null)
        DriverStatTile(
          key: const Key('stat-online-time'),
          icon: Icons.timer_outlined,
          value: formatDuration(l, online),
          label: l.statOnlineTime,
        ),
      if (acceptance != null)
        DriverStatTile(
          key: const Key('stat-acceptance'),
          icon: Icons.task_alt,
          // "92%" in English, "92 %" in French and the Congolese languages.
          value: english ? '${acceptance.round()}%' : '${acceptance.round()} %',
          label: l.statAcceptance,
        ),
      if (rating != null)
        DriverStatTile(
          key: const Key('stat-rating'),
          icon: Icons.star_rounded,
          value: rating.average == null
              ? '–'
              : rating.average!.toStringAsFixed(1).replaceAll('.', english ? '.' : ','),
          label: rating.average == null ? l.ratingNone : l.statRating,
        ),
    ];

    return Column(
      key: const Key('home-today'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        DriverSectionTitle(
          _periodLabel(l, session.earningsPeriod),
          trailing: TextButton(
            onPressed: () => _openEarnings(context, session),
            child: Text(l.seeEarnings),
          ),
        ),
        // Two to a row.
        for (var i = 0; i < tiles.length; i += 2) ...[
          if (i > 0) const SizedBox(height: 10),
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Expanded(child: tiles[i]),
                const SizedBox(width: 10),
                Expanded(child: i + 1 < tiles.length ? tiles[i + 1] : const SizedBox.shrink()),
              ],
            ),
          ),
        ],
      ],
    );
  }
}

/// Everything that stands between the driver and going online (or that
/// will soon), each as a row that fixes it: allow or turn on the location,
/// accept new terms, renew a document, let offers ring.
class _Blockers extends StatelessWidget {
  const _Blockers({required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final profile = session.profile;
    final location = _locationTask(context, session);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        ?location,
        // New driver terms to accept before going online (G-121).
        if (profile != null && profile.mustAcceptAgreement) const _AgreementRequired(),
        // A document ran out or soon will (audit G-121). Only shown when the
        // server says so.
        if (profile != null && profile.needsDocumentRenewal)
          _DocumentRenewal(expired: profile.expiredDocuments.isNotEmpty),
        // Offers that could not ring on a locked phone (RM-47). Shown only
        // when Android says so.
        const OfferAlertCheck(),
      ],
    );
  }
}

/// What is wrong with the location, if anything, and the one way to fix it.
///
/// The phone's answer comes first (location switched off, permission
/// refused); then, while online, the server's view of freshness, which is
/// what dispatch uses. Offline, an old position is not a problem: going
/// online sends a new one.
Widget? _locationTask(BuildContext context, DriverSession session) {
    final l = AppLocalizations.of(context);
    final availability = session.location?.availability;
    final access = session.locationAccess;

    Widget row({
      required Key key,
      required IconData icon,
      required String title,
      required String body,
      required String action,
      required VoidCallback? onTap,
      TaskTone tone = TaskTone.warning,
    }) => Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: DriverTaskRow(
        actionKey: key,
        icon: icon,
        title: title,
        body: body,
        actionLabel: action,
        onTap: onTap,
        tone: tone,
      ),
    );

    if (availability == LocationAvailability.serviceDisabled || access == LocationAccess.serviceOff) {
      return row(
        key: const Key('open-location-settings'),
        icon: Icons.gps_off,
        title: l.locationOff,
        body: l.locationOffDetail,
        action: l.openSettings,
        onTap: session.fixLocation,
        tone: TaskTone.error,
      );
    }
    if (availability == LocationAvailability.permissionDeniedForever || access == LocationAccess.deniedForever) {
      // Refused for good: only the phone's settings can fix it (audit DA-14).
      return row(
        key: const Key('open-location-settings'),
        icon: Icons.location_disabled,
        title: l.locationBlocked,
        body: l.locationBlockedDetail,
        action: l.openSettings,
        onTap: session.fixLocation,
        tone: TaskTone.error,
      );
    }
    if (availability == LocationAvailability.permissionDenied || access == LocationAccess.notAsked) {
      return row(
        key: const Key('allow-location'),
        icon: Icons.location_on_outlined,
        title: l.locationPermissionNeeded,
        body: l.locationPermissionNeededDetail,
        action: l.allowLocation,
        onTap: session.isBusy ? null : session.fixLocation,
      );
    }
    if (availability == LocationAvailability.unavailable) {
      return row(
        key: const Key('refresh-location'),
        icon: Icons.location_searching,
        title: l.locationSearching,
        body: l.locationSearchingDetail,
        action: l.tryAgain,
        onTap: session.isBusy ? null : session.locateOnMap,
      );
    }
    if (session.isOnline && !session.hasFreshLocation) {
      return row(
        key: const Key('refresh-location'),
        icon: Icons.location_searching,
        title: l.locationStale,
        body: l.locationStaleDetail,
        action: l.refreshLocation,
        onTap: session.isBusy ? null : session.updateLocation,
      );
    }
    return null;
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
      padding: const EdgeInsets.fromLTRB(16, 14, 16, 6),
      decoration: BoxDecoration(color: TastyColors.warningContainer, borderRadius: TastyRadii.lgRadius),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Icon(Icons.info_outline, color: TastyColors.onWarningContainer),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  headline,
                  style: const TextStyle(fontWeight: FontWeight.w800, color: TastyColors.onWarningContainer, height: 1.3),
                ),
              ),
            ],
          ),
          if (reason != null && reason.isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(l.endedReason(reason), style: const TextStyle(color: TastyColors.onWarningContainer)),
          ],
          if (ended.hadFood) ...[
            const SizedBox(height: 8),
            Text(l.endedWithFood, style: const TextStyle(color: TastyColors.onWarningContainer)),
            DriverCallButton(label: l.callOperations, number: supportPhone),
          ],
          Align(
            alignment: AlignmentDirectional.centerEnd,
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
/// Checked again whenever the app comes back, so the row goes away as soon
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
      key: const Key('offer-alerts-check'),
      padding: const EdgeInsets.only(bottom: 10),
      child: DriverTaskRow(
        actionKey: const Key('offer-alerts-settings'),
        icon: Icons.notifications_active_outlined,
        title: notificationsOff ? l.offerAlertsOff : l.offerAlertsNotFullScreen,
        actionLabel: notificationsOff ? l.openSettings : l.offerAlertsAllow,
        onTap: widget.settings.openSettings,
        tone: notificationsOff ? TaskTone.error : TaskTone.warning,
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

    return Padding(
      key: const Key('document-renewal'),
      padding: const EdgeInsets.only(bottom: 10),
      child: DriverTaskRow(
        actionKey: const Key('document-renew'),
        icon: Icons.badge_outlined,
        title: expired ? l.documentsExpiredBanner : l.documentsExpiringBanner,
        actionLabel: l.documentsRenew,
        tone: expired ? TaskTone.error : TaskTone.warning,
        onTap: () => Navigator.of(context).push(
          MaterialPageRoute<void>(builder: (_) => const DriverDocumentsScreen()),
        ),
      ),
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

    return Padding(
      key: const Key('agreement-required'),
      padding: const EdgeInsets.only(bottom: 10),
      child: DriverTaskRow(
        actionKey: const Key('agreement-read'),
        icon: Icons.description_outlined,
        title: l.driverTermsBanner,
        actionLabel: l.driverTermsRead,
        onTap: () => Navigator.of(context).push(
          MaterialPageRoute<bool>(builder: (_) => const DriverAgreementScreen()),
        ),
      ),
    );
  }
}

/// KYC pending, rejected or suspended.
///
/// No going online, because there is nothing the driver can do about it from
/// the road - a control that does nothing would be worse than none. The
/// message is the backend's own, phrased for the driver; the documents are
/// one tap away when sending them is what helps.
class _KycBlocked extends StatelessWidget {
  const _KycBlocked({required this.profile});

  final DriverProfile profile;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final pending = profile.kycStatus == KycStatus.pending;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            DriverIllustration(icon: pending ? Icons.hourglass_top : Icons.block, size: 76),
            const SizedBox(width: 14),
            Expanded(
              child: Semantics(
                header: true,
                child: Text(
                  pending ? l.verificationInProgress : l.accountOnHold,
                  style: const TextStyle(fontSize: 21, fontWeight: FontWeight.w900, color: TastyColors.brandInk, height: 1.2),
                ),
              ),
            ),
          ],
        ),
        const SizedBox(height: 12),
        Text(profile.kycMessage, style: const TextStyle(height: 1.4, fontSize: 15)),
        const SizedBox(height: 8),
        Text(l.cannotGoOnline, style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant)),
        // Where the documents are sent from (audit DA-20).
        if (profile.kycStatus == KycStatus.pending || profile.kycStatus == KycStatus.rejected) ...[
          const SizedBox(height: 14),
          DriverTaskRow(
            actionKey: const Key('kyc-documents'),
            icon: Icons.badge_outlined,
            title: l.myDocuments,
            body: l.documentsCheckProgress,
            actionLabel: l.documentsOpen,
            tone: TaskTone.info,
            onTap: () => Navigator.of(context).push(
              MaterialPageRoute<void>(builder: (_) => const DriverDocumentsScreen()),
            ),
          ),
        ],
      ],
    );
  }
}
