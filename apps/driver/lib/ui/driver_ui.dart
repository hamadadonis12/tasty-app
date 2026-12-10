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
  static const Color online = Color(0xFF17703A);
}

/// Amounts arrive as integer centimes and are formatted once, here.
///
/// Doing it at each call site is how "8 500 CDF" and "8500CDF" end up on
/// adjacent screens.
String formatCdf(int centimes) => formatMoney(centimes, 'CDF');

/// An amount in the currency the API says it is in (RM-49): francs as whole
/// francs, dollars with their cents, the way the customer app shows them.
/// Nothing is converted. [signed] puts a plus on gains, for adjustments.
String formatMoney(int centimes, String currency, {bool signed = false}) {
  final sign = centimes < 0 ? '−' : (signed && centimes > 0 ? '+' : '');
  final amount = centimes.abs();
  final whole = _grouped(amount ~/ 100);

  if (currency == 'USD') {
    return '$sign\$$whole.${(amount % 100).toString().padLeft(2, '0')}';
  }

  return '$sign$whole $currency';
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
                backgroundColor: TastyColors.surfaceContainerHigh,
                color: urgent ? TastyColors.error : TastyColors.brandInk,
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
            Icon(icon, size: 44, color: TastyColors.brandMuteSoft),
            const SizedBox(height: 16),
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
