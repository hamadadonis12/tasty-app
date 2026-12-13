import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';
import '../l10n/app_localizations.dart';

/// Shared Driver widgets.
///
/// Two rules run through all of them. Touch targets are never smaller than
/// 44dp, because this is used one-handed, at a kerb, often in the rain. And
/// text sizes come from the tokens rather than being fixed, so a driver who
/// has set their phone to large type gets a readable app instead of a broken
/// one.
class DriverMetrics {
  DriverMetrics._();

  /// The minimum comfortable tap area. Applied to every interactive widget
  /// here rather than trusted to each screen.
  static const double minTouchTarget = 48;

  static const double pagePadding = 20;

  /// The main buttons over the map: easy to hit one-handed, on the move.
  static const double largeTouchTarget = 64;
}

/// Colours the shared tokens do not have.
class DriverColors {
  DriverColors._();

  /// "Online": a dark green that stays readable in full sun, with white text.
  /// Kept for the dot beside "Online"; the controls themselves are orange.
  static const Color online = Color(0xFF17703A);

  /// The page behind cards: warm white, so white cards stand out in sun.
  static const Color page = Color(0xFFF7F5F2);
}

/// Shadows strong enough to lift a card off a bright map in daylight. The
/// shared tokens' shadows are made for an indoor screen and vanish outside.
class DriverShadows {
  DriverShadows._();

  static const List<BoxShadow> float = [
    BoxShadow(color: Color(0x2E000000), blurRadius: 18, offset: Offset(0, 6)),
  ];

  static const List<BoxShadow> card = [
    BoxShadow(color: Color(0x14000000), blurRadius: 12, offset: Offset(0, 3)),
  ];
}

/// Amounts arrive as integer centimes and are formatted once, here.
///
/// Doing it at each call site is how "8 500 CDF" and "8500CDF" end up on
/// adjacent screens.
String formatCdf(int centimes) => formatMoney(centimes, 'CDF');

/// An amount in the currency the API says it is in (RM-49): francs as whole
/// francs, dollars with their cents, the way the customer app shows them.
/// Nothing is converted. [signed] puts a plus on gains, for adjustments.
///
/// Francs read "FC", as on every other TastyLife screen: the API's currency
/// code "CDF" was shown as it was (staging report D13).
String formatMoney(int centimes, String currency, {bool signed = false}) {
  final sign = centimes < 0 ? '−' : (signed && centimes > 0 ? '+' : '');
  final amount = centimes.abs();
  final whole = _grouped(amount ~/ 100);

  if (currency == 'USD') {
    return '$sign\$$whole.${(amount % 100).toString().padLeft(2, '0')}';
  }

  return '$sign$whole ${currency == 'CDF' ? 'FC' : currency}';
}

String _grouped(int whole) {
  final text = whole.toString();
  final buffer = StringBuffer();

  for (var i = 0; i < text.length; i++) {
    if (i > 0 && (text.length - i) % 3 == 0) buffer.write(' ');
    buffer.write(text[i]);
  }

  return buffer.toString();
}

/// The one filled button on a screen.
///
/// Every stage has exactly one, so a rider glancing at the phone is never
/// asked to choose. Anything else on the screen is a [DriverSecondaryAction].
class DriverPrimaryAction extends StatelessWidget {
  const DriverPrimaryAction({
    super.key,
    required this.label,
    required this.onPressed,
    this.busy = false,
    this.icon,
    this.large = false,
  });

  final String label;

  /// Null disables it - used while a write is in flight, which is what stops a
  /// double tap becoming two requests.
  final VoidCallback? onPressed;

  final bool busy;
  final IconData? icon;

  /// Taller, with bigger words: the main button over the map (accepting an
  /// offer, the next delivery step), where it has to be hit in a hurry.
  final bool large;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      button: true,
      enabled: onPressed != null && !busy,
      label: label,
      child: SizedBox(
        width: double.infinity,
        child: ConstrainedBox(
          constraints: BoxConstraints(minHeight: large ? DriverMetrics.largeTouchTarget : DriverMetrics.minTouchTarget),
          child: FilledButton(
            onPressed: busy ? null : onPressed,
            style: FilledButton.styleFrom(
              backgroundColor: TastyColors.brandOrange,
              foregroundColor: TastyColors.brandInk,
              disabledBackgroundColor: TastyColors.brandOrange.withValues(alpha: 0.4),
              disabledForegroundColor: TastyColors.brandInk.withValues(alpha: 0.5),
              shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
              padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 14),
            ),
            child: busy
                ? const SizedBox(
                    height: 20,
                    width: 20,
                    child: CircularProgressIndicator(strokeWidth: 2.5),
                  )
                : Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      if (icon != null) ...[Icon(icon, size: 20), const SizedBox(width: 10)],
                      Flexible(
                        child: Text(
                          label,
                          textAlign: TextAlign.center,
                          style: TextStyle(fontWeight: FontWeight.w800, fontSize: large ? 19 : 16),
                        ),
                      ),
                    ],
                  ),
          ),
        ),
      ),
    );
  }
}

/// Visually quieter than the primary action, and still a full touch target.
///
/// Declining an offer lives here: it must be reachable without being as easy
/// to hit as accepting.
class DriverSecondaryAction extends StatelessWidget {
  const DriverSecondaryAction({
    super.key,
    required this.label,
    required this.onPressed,
    this.destructive = false,
  });

  final String label;
  final VoidCallback? onPressed;
  final bool destructive;

  @override
  Widget build(BuildContext context) {
    final colour = destructive ? TastyColors.error : TastyColors.brandMute;

    return Semantics(
      button: true,
      enabled: onPressed != null,
      label: label,
      child: SizedBox(
        width: double.infinity,
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: DriverMetrics.minTouchTarget),
          child: TextButton(
            onPressed: onPressed,
            style: TextButton.styleFrom(
              foregroundColor: colour,
              shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
            ),
            child: Text(label, style: const TextStyle(fontWeight: FontWeight.w600)),
          ),
        ),
      ),
    );
  }
}

/// A short explanation of something that just happened.
///
/// Always the backend's wording - it already writes these for the person
/// reading them, and a second set of phrasings here would drift.
class DriverBanner extends StatelessWidget {
  const DriverBanner({
    super.key,
    required this.message,
    this.onDismiss,
    this.tone = BannerTone.info,
  });

  final String message;
  final VoidCallback? onDismiss;
  final BannerTone tone;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final (background, foreground) = switch (tone) {
      BannerTone.info => (TastyColors.brandOrangeTint, TastyColors.onPrimaryFixed),
      BannerTone.warning => (TastyColors.warningContainer, TastyColors.onWarningContainer),
      BannerTone.error => (TastyColors.errorContainer, TastyColors.onErrorContainer),
    };

    return Semantics(
      liveRegion: true,
      child: Container(
        width: double.infinity,
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
        decoration: BoxDecoration(color: background, borderRadius: TastyRadii.mdRadius),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Expanded(
              child: Text(message, style: TextStyle(color: foreground, height: 1.35)),
            ),
            if (onDismiss != null)
              GestureDetector(
                onTap: onDismiss,
                child: Semantics(
                  button: true,
                  label: l.dismiss,
                  child: const SizedBox(
                    width: DriverMetrics.minTouchTarget,
                    height: DriverMetrics.minTouchTarget,
                    child: Icon(Icons.close, size: 18),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

enum BannerTone { info, warning, error }

/// A countdown rendered from an absolute deadline.
///
/// It reads the clock; it never writes to the deadline. There is no path here
/// that could extend an offer - the widget does not even hold a mutable copy
/// of the expiry.
class OfferCountdown extends StatefulWidget {
  const OfferCountdown({super.key, required this.expiresAt, required this.onExpired, this.clock, this.ring = false});

  final DateTime expiresAt;
  final VoidCallback onExpired;

  /// Drawn as a ring that empties as time runs out (the offer card over the
  /// map), rather than a small pill. Same clock, same deadline.
  final bool ring;

  /// Injectable so tests can be exact rather than sleeping.
  final DateTime Function()? clock;

  @override
  State<OfferCountdown> createState() => _OfferCountdownState();
}

class _OfferCountdownState extends State<OfferCountdown> {
  Timer? _timer;
  bool _notified = false;

  /// The time there was when this offer first showed: the full ring.
  late Duration _total;

  DateTime get _now => (widget.clock ?? DateTime.now)();

  @override
  void initState() {
    super.initState();
    _total = _remaining;
    _timer = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted) setState(() {});
      _notifyIfExpired();
    });
    _notifyIfExpired();
  }

  /*
   * A second offer can replace the first in the same place on screen, and
   * Flutter then keeps this state. Without resetting, the "already told"
   * flag from the first offer stopped the second from ever reporting that it
   * ran out, so it sat at 0 s (audit DA-10).
   */
  @override
  void didUpdateWidget(covariant OfferCountdown oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.expiresAt != widget.expiresAt) {
      _notified = false;
      _total = _remaining;
      _notifyIfExpired();
    }
  }

  void _notifyIfExpired() {
    if (_notified) return;
    if (_remaining.inSeconds > 0) return;

    _notified = true;
    // Reported once. The offer is already gone server-side; this only tells
    // the screen to stop showing a card that cannot be accepted.
    WidgetsBinding.instance.addPostFrameCallback((_) => widget.onExpired());
  }

  Duration get _remaining {
    final left = widget.expiresAt.difference(_now.toUtc());
    return left.isNegative ? Duration.zero : left;
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final seconds = _remaining.inSeconds;
    final urgent = seconds <= 10;

    if (widget.ring) {
      final total = _total.inMilliseconds;
      final left = total <= 0 ? 0.0 : (_remaining.inMilliseconds / total).clamp(0.0, 1.0);

      return Semantics(
        liveRegion: true,
        label: AppLocalizations.of(context).secondsToRespond(seconds),
        excludeSemantics: true,
        child: SizedBox(
          width: 72,
          height: 72,
          child: Stack(
            fit: StackFit.expand,
            children: [
              // A fixed value, redrawn once a second by the timer: no
              // animation runs between ticks.
              CircularProgressIndicator(
                value: left,
                strokeWidth: 7,
                strokeCap: StrokeCap.round,
                backgroundColor: TastyColors.brandOrangeSoft,
                color: urgent ? TastyColors.error : TastyColors.brandOrange,
              ),
              Padding(
                padding: const EdgeInsets.all(14),
                child: FittedBox(
                  child: Text(
                    '${seconds}s',
                    style: TextStyle(
                      fontWeight: FontWeight.w900,
                      color: urgent ? TastyColors.error : TastyColors.brandInk,
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
      );
    }

    return Semantics(
      liveRegion: true,
      label: AppLocalizations.of(context).secondsToRespond(seconds),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
        decoration: BoxDecoration(
          color: urgent ? TastyColors.errorContainer : TastyColors.brandOrangeSoft,
          borderRadius: TastyRadii.pillRadius,
        ),
        child: Text(
          '${seconds}s',
          style: TextStyle(
            fontWeight: FontWeight.w700,
            color: urgent ? TastyColors.onErrorContainer : TastyColors.onPrimaryFixed,
          ),
        ),
      ),
    );
  }
}

/// A labelled block of detail. Wraps rather than truncating, so a long
/// Kinshasa address is readable at 2.0 text scale instead of clipped.
class DriverDetailRow extends StatelessWidget {
  const DriverDetailRow({super.key, required this.label, required this.value, this.icon});

  final String label;
  final String value;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: '$label: $value',
      excludeSemantics: true,
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: 6),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (icon != null) ...[
              Padding(
                padding: const EdgeInsets.only(top: 2),
                child: Icon(icon, size: 18, color: TastyColors.brandMute),
              ),
              const SizedBox(width: 10),
            ],
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    label,
                    style: const TextStyle(
                      fontSize: 12,
                      color: TastyColors.brandMute,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(value, style: const TextStyle(fontSize: 15, height: 1.35)),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Marks a value the system estimated rather than measured.
///
/// Used on every ETA and distance while route estimation is H3 grid
/// arithmetic. Presenting those as road-routing numbers would be a quiet lie
/// to someone deciding whether they can make it.
class SimulatedEstimateNote extends StatelessWidget {
  const SimulatedEstimateNote({super.key, this.detail});

  final String? detail;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    return Semantics(
      label: l.estimateOnly(detail ?? l.travelApproximate),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.info_outline, size: 14, color: TastyColors.brandMute),
          const SizedBox(width: 6),
          Expanded(
            child: Text(
              detail ?? l.estimatedNotRouting,
              style: const TextStyle(fontSize: 12, color: TastyColors.brandMute, height: 1.3),
            ),
          ),
        ],
      ),
    );
  }
}

/// Empty, loading and error states, so screens do not each invent one.
class DriverPlaceholder extends StatelessWidget {
  const DriverPlaceholder({
    super.key,
    required this.icon,
    required this.title,
    this.body,
    this.action,
  });

  final IconData icon;
  final String title;
  final String? body;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(28),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            DriverIllustration(icon: icon),
            const SizedBox(height: 18),
            Text(
              title,
              textAlign: TextAlign.center,
              style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700, height: 1.3),
            ),
            if (body != null) ...[
              const SizedBox(height: 8),
              Text(
                body!,
                textAlign: TextAlign.center,
                style: const TextStyle(color: TastyColors.brandMute, height: 1.4),
              ),
            ],
            if (action != null) ...[const SizedBox(height: 20), action!],
          ],
        ),
      ),
    );
  }
}

/// The operations line, for a driver who is stuck (audit NF-102). Set per
/// build with --dart-define=SUPPORT_PHONE=...
const supportPhone = String.fromEnvironment('SUPPORT_PHONE', defaultValue: '+243897005500');

/// Opens the phone app on [number] (audits NF-102, DA-06). Says so when the
/// phone cannot place calls, rather than doing nothing.
Future<void> callNumber(BuildContext context, String number) async {
  final messenger = ScaffoldMessenger.maybeOf(context);
  final message = AppLocalizations.of(context).couldNotCall(number);
  var opened = false;
  try {
    opened = await launchUrl(Uri(scheme: 'tel', path: number.replaceAll(' ', '')));
  } catch (_) {
    opened = false;
  }
  if (!opened) {
    messenger?.showSnackBar(SnackBar(content: Text(message)));
  }
}

/// Opens the phone's messages app on [number], with [text] ready to send.
/// Says so when it could not.
Future<void> messageNumber(BuildContext context, String number, String text) async {
  final messenger = ScaffoldMessenger.maybeOf(context);
  final message = AppLocalizations.of(context).couldNotMessage(number);
  var opened = false;
  try {
    // The body is encoded by hand: Uri's own query encoding writes spaces as
    // "+", which some messages apps show as they are.
    opened = await launchUrl(
      Uri(scheme: 'sms', path: number.replaceAll(' ', ''), query: 'body=${Uri.encodeComponent(text)}'),
    );
  } catch (_) {
    opened = false;
  }
  if (!opened) {
    messenger?.showSnackBar(SnackBar(content: Text(message)));
  }
}

/// A small "Call" button beside a detail row.
class DriverCallButton extends StatelessWidget {
  const DriverCallButton({super.key, required this.label, required this.number});

  final String label;
  final String number;

  @override
  Widget build(BuildContext context) {
    return Align(
      alignment: Alignment.centerLeft,
      child: TextButton.icon(
        onPressed: () => callNumber(context, number),
        icon: const Icon(Icons.call),
        label: Text(label),
      ),
    );
  }
}

/// A friendly picture for empty states and explainers, drawn from simple
/// shapes in the brand colours: an icon on an orange disc, inside two soft
/// rings, with a couple of small dots. No image files, so it is sharp at
/// every size and costs nothing to ship.
class DriverIllustration extends StatelessWidget {
  const DriverIllustration({super.key, required this.icon, this.size = 132});

  final IconData icon;
  final double size;

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: SizedBox(
        width: size,
        height: size,
        child: Stack(
          alignment: Alignment.center,
          children: [
            Container(
              width: size,
              height: size,
              decoration: const BoxDecoration(color: TastyColors.brandOrangeTint, shape: BoxShape.circle),
            ),
            Container(
              width: size * 0.74,
              height: size * 0.74,
              decoration: const BoxDecoration(color: TastyColors.brandOrangeSoft, shape: BoxShape.circle),
            ),
            Container(
              width: size * 0.48,
              height: size * 0.48,
              decoration: const BoxDecoration(
                color: TastyColors.brandOrange,
                shape: BoxShape.circle,
                boxShadow: DriverShadows.card,
              ),
              child: Icon(icon, size: size * 0.24, color: TastyColors.brandInk),
            ),
            Positioned(top: size * 0.10, right: size * 0.14, child: _Dot(size: size * 0.07)),
            Positioned(bottom: size * 0.16, left: size * 0.08, child: _Dot(size: size * 0.05, ink: true)),
          ],
        ),
      ),
    );
  }
}

class _Dot extends StatelessWidget {
  const _Dot({required this.size, this.ink = false});

  final double size;
  final bool ink;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(color: ink ? TastyColors.brandInk : TastyColors.brandOrangeDeep, shape: BoxShape.circle),
    );
  }
}

/// The driver's photo when the server sends one, otherwise their initials
/// on an orange disc, the way rider apps do before a photo exists. A photo
/// that fails to load falls back to the initials too.
class DriverAvatar extends StatelessWidget {
  const DriverAvatar({super.key, required this.name, this.size = 48, this.photoUrl});

  final String name;
  final double size;
  final String? photoUrl;

  static String initialsOf(String name) {
    final parts = name.trim().split(RegExp(r'\s+')).where((p) => p.isNotEmpty).toList();
    if (parts.isEmpty) return '';
    final first = parts.first.characters.first;
    final last = parts.length > 1 ? parts.last.characters.first : '';
    return (first + last).toUpperCase();
  }

  @override
  Widget build(BuildContext context) {
    final initials = initialsOf(name);
    final fallback = initials.isEmpty
        ? Icon(Icons.person, color: TastyColors.brandInk, size: size * 0.55)
        : Text(
            initials,
            // Fixed: the initials must fit the disc at any text size.
            textScaler: TextScaler.noScaling,
            style: TextStyle(fontWeight: FontWeight.w900, fontSize: size * 0.38, color: TastyColors.brandInk),
          );
    final url = photoUrl;

    return Container(
      width: size,
      height: size,
      alignment: Alignment.center,
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: TastyColors.brandOrange,
        shape: BoxShape.circle,
        border: Border.all(color: Colors.white, width: size >= 56 ? 3 : 2),
      ),
      child: url == null
          ? fallback
          : Image.network(
              url,
              key: const Key('driver-photo'),
              width: size,
              height: size,
              fit: BoxFit.cover,
              errorBuilder: (context, error, stackTrace) => Center(child: fallback),
            ),
    );
  }
}

/// Where the driver stands, as rider apps show it at the top of the map.
enum DriverStatus { offline, online, onDelivery }

/// "Offline", "Online" or "On delivery", in a pill: grey, orange, black.
class DriverStatusPill extends StatelessWidget {
  const DriverStatusPill({super.key, required this.status});

  final DriverStatus status;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final (label, background, foreground, dot) = switch (status) {
      DriverStatus.offline => (l.statusOffline, TastyColors.surfaceContainerLowest, TastyColors.brandInk, TastyColors.brandMute),
      DriverStatus.online => (l.statusOnline, TastyColors.brandOrange, TastyColors.brandInk, TastyColors.brandInk),
      DriverStatus.onDelivery => (l.statusOnDelivery, TastyColors.brandInk, Colors.white, TastyColors.brandOrange),
    };

    return Semantics(
      label: label,
      excludeSemantics: true,
      child: Container(
        key: Key('status-pill-${status.name}'),
        constraints: const BoxConstraints(minHeight: DriverMetrics.minTouchTarget),
        padding: const EdgeInsets.symmetric(horizontal: 14),
        decoration: BoxDecoration(
          color: background,
          borderRadius: TastyRadii.pillRadius,
          boxShadow: DriverShadows.float,
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(width: 10, height: 10, decoration: BoxDecoration(color: dot, shape: BoxShape.circle)),
            const SizedBox(width: 8),
            Flexible(
              child: Text(
                label,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: foreground),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// White card with a soft edge: the one surface every screen builds on.
class DriverCard extends StatelessWidget {
  const DriverCard({super.key, required this.child, this.padding = const EdgeInsets.all(18), this.color});

  final Widget child;
  final EdgeInsetsGeometry padding;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    return Container(
      width: double.infinity,
      padding: padding,
      decoration: BoxDecoration(
        color: color ?? TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: TastyColors.brandLine),
        boxShadow: DriverShadows.card,
      ),
      child: child,
    );
  }
}

/// A small heading over a group of cards.
class DriverSectionTitle extends StatelessWidget {
  const DriverSectionTitle(this.text, {super.key, this.trailing});

  final String text;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Row(
        children: [
          Expanded(
            child: Semantics(
              header: true,
              child: Text(text, style: const TextStyle(fontSize: 17, fontWeight: FontWeight.w800, color: TastyColors.brandInk)),
            ),
          ),
          ?trailing,
        ],
      ),
    );
  }
}

/// One figure with its name under it ("5 300 CDF / Earned").
class DriverStatTile extends StatelessWidget {
  const DriverStatTile({super.key, required this.icon, required this.value, required this.label});

  final IconData icon;
  final String value;
  final String label;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: '$label: $value',
      excludeSemantics: true,
      child: Container(
        padding: const EdgeInsets.all(14),
        decoration: BoxDecoration(color: TastyColors.surfaceContainerLow, borderRadius: TastyRadii.lgRadius),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Icon(icon, size: 20, color: TastyColors.brandOrangeDeep),
            const SizedBox(height: 8),
            Text(
              value,
              style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w900, color: TastyColors.brandInk, height: 1.15),
            ),
            const SizedBox(height: 2),
            Text(label, style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant)),
          ],
        ),
      ),
    );
  }
}

/// How serious a [DriverTaskRow] is.
enum TaskTone { info, warning, error }

/// Something the driver has to do, as one tappable row: an icon, what is
/// wrong in a few words, and what tapping does ("Upload", "Allow"). Used for
/// whatever stands between the driver and going online, so each one is a
/// way to fix it rather than a sentence to read.
class DriverTaskRow extends StatelessWidget {
  const DriverTaskRow({
    super.key,
    required this.icon,
    required this.title,
    this.body,
    this.actionLabel,
    this.actionKey,
    this.onTap,
    this.tone = TaskTone.warning,
  });

  final IconData icon;
  final String title;
  final String? body;

  /// The word on the button at the right; the whole row is tappable.
  final String? actionLabel;

  /// Key on the tappable part, for tests.
  final Key? actionKey;
  final VoidCallback? onTap;
  final TaskTone tone;

  @override
  Widget build(BuildContext context) {
    final (tint, ink) = switch (tone) {
      TaskTone.info => (TastyColors.brandOrangeSoft, TastyColors.onPrimaryFixedVariant),
      TaskTone.warning => (TastyColors.warningContainer, TastyColors.onWarningContainer),
      TaskTone.error => (TastyColors.errorContainer, TastyColors.onErrorContainer),
    };

    return Semantics(
      container: true,
      liveRegion: tone == TaskTone.error,
      child: Material(
        color: TastyColors.surfaceContainerLowest,
        shape: RoundedRectangleBorder(
          borderRadius: TastyRadii.lgRadius,
          side: BorderSide(color: tone == TaskTone.error ? TastyColors.error : TastyColors.brandLine, width: 1.2),
        ),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          key: actionKey,
          onTap: onTap,
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: DriverMetrics.largeTouchTarget),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(14, 12, 12, 12),
              child: Row(
                children: [
                  Container(
                    width: 40,
                    height: 40,
                    decoration: BoxDecoration(color: tint, shape: BoxShape.circle),
                    child: Icon(icon, size: 22, color: ink),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          title,
                          style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 15, color: TastyColors.brandInk, height: 1.3),
                        ),
                        if (body != null && body!.isNotEmpty) ...[
                          const SizedBox(height: 2),
                          Text(body!, style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant, height: 1.35)),
                        ],
                        if (actionLabel != null && onTap != null) ...[
                          const SizedBox(height: 6),
                          Text(
                            actionLabel!,
                            style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14, color: TastyColors.brandOrangeDeep),
                          ),
                        ],
                      ],
                    ),
                  ),
                  if (onTap != null) ...[
                    const SizedBox(width: 6),
                    const Icon(Icons.chevron_right, color: TastyColors.brandMute),
                  ],
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// A small status chip ("Approved", "Missing"), coloured by meaning.
class DriverChip extends StatelessWidget {
  const DriverChip({super.key, required this.label, required this.background, required this.foreground, this.icon});

  final String label;
  final Color background;
  final Color foreground;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    return Container(
      // A width limit, so the label can shorten itself even inside a Row
      // that gives the chip all the room it asks for.
      constraints: const BoxConstraints(maxWidth: 260),
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(color: background, borderRadius: TastyRadii.pillRadius),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (icon != null) ...[Icon(icon, size: 14, color: foreground), const SizedBox(width: 4)],
          Flexible(
            child: Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(fontSize: 12, fontWeight: FontWeight.w800, color: foreground),
            ),
          ),
        ],
      ),
    );
  }
}

/// "45 min" or "3 h 20 min", from seconds.
String formatDuration(AppLocalizations l, int seconds) {
  final minutes = (seconds / 60).floor();
  if (minutes < 60) return l.durationMinutes(minutes);
  return l.durationHoursMinutes(minutes ~/ 60, minutes % 60);
}
