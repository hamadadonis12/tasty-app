import 'package:design_tokens/colors.dart';
import 'package:design_tokens/theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// The shared theme (audit NF-075: this package's test now runs in CI).
///
/// The old test expected `primaryColor` to be the legacy `brand` alias. Since
/// the 2026 brand refresh `brand` is the vivid orange `primaryContainer`, and
/// Material 3 derives `primaryColor` from the scheme's `primary`, so the test
/// had been failing unnoticed. These check what the apps rely on.
void main() {
  testWidgets('the light theme is built from the brand colour scheme', (tester) async {
    final theme = TastyTheme.lightTheme;

    expect(theme.useMaterial3, isTrue);
    expect(theme.brightness, Brightness.light);
    expect(theme.colorScheme.primary, TastyColors.primary);
    expect(theme.colorScheme.primaryContainer, TastyColors.primaryContainer);
    expect(theme.scaffoldBackgroundColor, theme.colorScheme.surface);
  });

  testWidgets('the dark theme uses the dark scheme', (tester) async {
    final theme = TastyTheme.darkTheme;

    expect(theme.brightness, Brightness.dark);
    expect(theme.colorScheme.primary, TastyColors.primaryDark);
  });

  testWidgets('defaultTheme is still the light theme for older callers', (tester) async {
    expect(TastyTheme.defaultTheme.colorScheme, TastyTheme.lightScheme);
  });
}
