import 'package:flutter/material.dart';

import '../l10n/tr.dart';
import '../features/catalogue/city_clock.dart';

/// Arrival times as a window, never a bare number (HungerStation plan F2).
///
/// The only place a window is worked out: the restaurant rows, the menu
/// header, checkout, the order card, tracking and the lock screen all ask
/// here, so the promise reads the same from one screen to the next.
class EtaWindow {
  const EtaWindow._();

  /// Half the width of a window, in minutes: an estimate of 30 reads
  /// "25–35 min".
  static const spread = 5;

  static int _toFive(num minutes) => (minutes / 5).round() * 5;

  /// The two ends of the window for an estimate in minutes, rounded to five,
  /// or null when there is no estimate.
  static ({int low, int high})? bounds(int? etaMinutes) {
    if (etaMinutes == null || etaMinutes <= 0) return null;
    var low = _toFive(etaMinutes - spread);
    if (low < 5) low = 5;
    var high = _toFive(etaMinutes + spread);
    if (high <= low) high = low + 5;
    return (low: low, high: high);
  }

  /// "25–35 min", or null when there is no estimate.
  static String? minutes(int? etaMinutes) {
    final b = bounds(etaMinutes);
    if (b == null) return null;
    return tr('{low}–{high} min', {'low': b.low, 'high': b.high});
  }

  /// "19:10–19:20" around an expected arrival, on the city's clock (P10).
  static String clock(DateTime at) {
    final local = CityClock.wall(at);
    final rounded = DateTime(local.year, local.month, local.day, local.hour, _toFive(local.minute));
    String hhmm(DateTime t) => '${t.hour.toString().padLeft(2, '0')}:${t.minute.toString().padLeft(2, '0')}';
    return '${hhmm(rounded.subtract(const Duration(minutes: spread)))}–${hhmm(rounded.add(const Duration(minutes: spread)))}';
  }
}

/// A time window as text: "25–35 min" from an estimate in minutes, or
/// "19:10–19:20" from an expected arrival. Shows [fallback] (or nothing)
/// when there is neither.
class EtaWindowText extends StatelessWidget {
  const EtaWindowText({super.key, required this.etaMinutes, this.style, this.fallback})
      : at = null;

  const EtaWindowText.at({super.key, required this.at, this.style, this.fallback})
      : etaMinutes = null;

  final int? etaMinutes;
  final DateTime? at;
  final TextStyle? style;

  /// What to say when there is no estimate; nothing when null.
  final String? fallback;

  @override
  Widget build(BuildContext context) {
    final when = at;
    final text = when != null ? EtaWindow.clock(when) : EtaWindow.minutes(etaMinutes) ?? fallback;
    if (text == null) return const SizedBox.shrink();
    return Text(text, style: style, maxLines: 1, overflow: TextOverflow.ellipsis);
  }
}
