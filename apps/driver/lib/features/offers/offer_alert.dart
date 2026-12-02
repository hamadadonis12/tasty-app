import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:wakelock_plus/wakelock_plus.dart';

/// Makes a waiting offer impossible to miss (audit DA-04): a sound and a
/// vibration every few seconds, and the screen kept on, until the offer is
/// answered or runs out. Offers used to arrive silently, so a driver with the
/// phone in a pocket missed them.
class OfferAlert extends StatefulWidget {
  const OfferAlert({super.key, required this.offerId, required this.child, this.interval = const Duration(seconds: 4)});

  /// A new offer starts the alert again.
  final String offerId;
  final Widget child;
  final Duration interval;

  @override
  State<OfferAlert> createState() => _OfferAlertState();
}

class _OfferAlertState extends State<OfferAlert> {
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _start();
  }

  @override
  void didUpdateWidget(covariant OfferAlert oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.offerId != widget.offerId) _start();
  }

  void _start() {
    _timer?.cancel();
    _ring();
    _timer = Timer.periodic(widget.interval, (_) => _ring());
    _keepAwake(true);
  }

  void _ring() {
    // Best effort: a phone in silent mode still vibrates.
    unawaited(SystemSound.play(SystemSoundType.alert).catchError((Object _) {}));
    unawaited(HapticFeedback.vibrate().catchError((Object _) {}));
  }

  void _keepAwake(bool on) {
    // Future.sync, not Future(): no timer is left behind when the screen closes.
    unawaited(Future.sync(() => on ? WakelockPlus.enable() : WakelockPlus.disable()).catchError((Object _) {}));
  }

  @override
  void dispose() {
    _timer?.cancel();
    _keepAwake(false);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => widget.child;
}
