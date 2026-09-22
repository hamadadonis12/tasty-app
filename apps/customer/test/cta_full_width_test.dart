import 'package:customer/gallery/screen_catalog.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// Guards the button-sizing refactor.
///
/// The global button themes no longer force an infinite minimum width (that
/// single line blanked the admin screens), so a page's primary CTA must ask to
/// stretch. This asserts the intended CTAs really do still span the page, and
/// would fail loudly if a future change silently shrank them to content width.
void main() {
  const width = 390.0;
  const page = TastySpacing.marginPage; // 24 each side

  /// Screens whose named button is a page-level CTA and must be full-width.
  const expectations = <String, List<String>>{
    'tastylife_splash_screen_2': ['Get Started'],
    'permissions_onboarding': ['Continue'],
    'delivery_address_setup': ['Update & deliver here'],
    // 'order_success_celebration' used to be listed here. The full-screen
    // Order Confirmed page is gone: checkout now replaces itself with live
    // tracking, so there is no Track Order / Back to Home pair to measure.
  };

  for (final entry in expectations.entries) {
    final slug = entry.key;
    for (final label in entry.value) {
      testWidgets('$slug CTA "$label" spans the page', (tester) async {
        await tester.binding.setSurfaceSize(const Size(width, 844));
        final screen = screenCatalog.firstWhere((e) => e.slug == slug);

        final prev = FlutterError.onError;
        FlutterError.onError = (_) {};

        Size? measured;
        var found = 0;
        await withFakeNetworkImages(() async {
          await tester.pumpWidget(MaterialApp(
            theme: TastyTheme.lightTheme,
            home: Builder(builder: screen.builder!),
          ));
          await tester.pump(const Duration(milliseconds: 500));

          final button = find.ancestor(
            of: find.text(label),
            matching: find.byWidgetPredicate(
              (w) => w is ElevatedButton ||
                  w is FilledButton ||
                  w is OutlinedButton ||
                  w is TextButton,
            ),
          );
          found = button.evaluate().length;
          if (found > 0) measured = tester.getSize(button.first);
        });

        FlutterError.onError = prev;
        while (tester.takeException() != null) {}

        expect(found, greaterThan(0), reason: 'no button labelled "$label"');
        expect(
          measured!.width,
          greaterThanOrEqualTo(width - (page * 2) - 1),
          reason: '"$label" on $slug should span the page but is '
              '${measured!.width.toStringAsFixed(0)}px wide — it likely needs '
              'TastyButtonStyles.fullWidth or a stretching parent.',
        );
        expect(measured!.height, greaterThanOrEqualTo(52 - 1));
      });
    }
  }
}
