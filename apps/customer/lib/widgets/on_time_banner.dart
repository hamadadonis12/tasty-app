import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../features/catalogue/city_clock.dart';
import '../l10n/tr.dart';

/// The on-time promise, as a blue band (design benchmark, Dec 2026, as
/// HungerStation's "On-Time Delivery"): at checkout it states the rule, on
/// tracking the time after which the points come. Blue, not orange: it is
/// information, not an action.
class OnTimeBanner extends StatelessWidget {
  const OnTimeBanner.rule({super.key, required int lateMinutes, required this.points, this.joined = false})
      : _lateMinutes = lateMinutes,
        _lateAfter = null;

  const OnTimeBanner.order({super.key, required DateTime lateAfter, required this.points, this.joined = false})
      : _lateAfter = lateAfter,
        _lateMinutes = null;

  final int? _lateMinutes;
  final DateTime? _lateAfter;
  final int points;

  /// Joined under the tracking screen's time card: square top corners.
  final bool joined;

  /// On the restaurant's clock, like every other time on the screen; not
  /// the phone's.
  static String clock(DateTime at) {
    final local = CityClock.wall(at);
    return '${local.hour.toString().padLeft(2, '0')}:${local.minute.toString().padLeft(2, '0')}';
  }

  String get message => _lateAfter != null
      ? tr('If your order arrives after {time}, you get {points} points.', {'time': clock(_lateAfter), 'points': points})
      : tr('Late by more than {minutes} minutes? You get {points} points.', {'minutes': _lateMinutes ?? 15, 'points': points});

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final background = dark ? const Color(0xFF0C2A47) : const Color(0xFFE6F1FB);
    final ink = dark ? const Color(0xFFB5D4F4) : const Color(0xFF0C447C);
    final text = Theme.of(context).textTheme;
    return Semantics(
      container: true,
      label: '${tr('On-time promise')}. $message',
      excludeSemantics: true,
      child: Container(
        key: const Key('on-time-banner'),
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: background,
          borderRadius: joined ? const BorderRadius.vertical(bottom: Radius.circular(12)) : TastyRadii.mdRadius,
        ),
        child: Row(
          children: [
            Icon(Icons.verified_user_outlined, color: ink, size: 24),
            const SizedBox(width: 10),
            Expanded(
              child: Text.rich(
                TextSpan(children: [
                  TextSpan(text: '${tr('On-time promise')}. ', style: const TextStyle(fontWeight: FontWeight.w700)),
                  TextSpan(text: message),
                ]),
                style: text.bodySmall?.copyWith(color: ink),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
