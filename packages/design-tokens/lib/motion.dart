import 'package:flutter/animation.dart';

/// Motion tokens — durations and easing curves used across the apps.
///
/// Three everyday speeds (UI audit, Dec 2026), so movement feels the same
/// everywhere: quick ([durationSm], 150) for presses and small state
/// changes, normal ([durationMd], 250) for things that change on screen,
/// slow ([durationLg], 400) for sheets, pages and carousels. One easing,
/// [standard]. [durationXs] and [durationXl] are for the rare tick or long
/// glide.
class TastyMotion {
  TastyMotion._();

  // ---------- Duration tokens ----------
  static const Duration durationXs = Duration(milliseconds: 100);
  static const Duration durationSm = Duration(milliseconds: 150);
  static const Duration durationMd = Duration(milliseconds: 250);
  static const Duration durationLg = Duration(milliseconds: 400);
  static const Duration durationXl = Duration(milliseconds: 700);

  // ---------- Easing tokens ----------

  /// Default easing for symmetric state changes (hover, ripple).
  static const Curve standard = Cubic(0.2, 0, 0, 1);

  /// Decelerated — for elements arriving on screen.
  static const Curve decelerate = Cubic(0, 0, 0, 1);

  /// Accelerated — for elements leaving the screen.
  static const Curve accelerate = Cubic(0.3, 0, 1, 1);

  /// Emphasized — for hero / brand-defining transitions.
  static const Curve emphasized = Cubic(0.2, 0, 0, 1);

  /// Emphasized decelerate — entrance of a hero element.
  static const Curve emphasizedDecelerate = Cubic(0.05, 0.7, 0.1, 1);

  /// Emphasized accelerate — exit of a hero element.
  static const Curve emphasizedAccelerate = Cubic(0.3, 0, 0.8, 0.15);
}
