import 'package:flutter/material.dart';

/// How much room the text actually has, as a multiple of the base ramp.
double textScaleOf(BuildContext context) =>
    MediaQuery.textScalerOf(context).scale(16) / 16;

/// True when a surface is too narrow for its usual side-by-side layout once
/// the customer's text scaling is taken into account.
///
/// A 320px phone at 2.0x text fits roughly a quarter of the characters per row
/// that the same phone fits at 1.0x. Dense row layouts stop being *readable*
/// well before they start throwing overflow errors — a name breaks one letter
/// per line and still "passes" the layout matrix. Screens consult this and
/// stack instead.
///
/// This never caps or disables the user's text scaling. It only picks a layout
/// (and sometimes a smaller *base* type style) that the scaled text can
/// breathe in — the customer's setting still multiplies whatever base is
/// chosen.
bool isCompactLayout(BuildContext context, double width) {
  if (width < 300) return true;
  return textScaleOf(context) >= 1.5 && width < 500;
}
