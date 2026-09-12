import 'package:customer/gallery/screen_catalog.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';

import '../_fake_network_images.dart';

/// Lists every button that currently spans (or nearly spans) the page, so the
/// full-width CTA inventory in cta_full_width_test.dart can be grounded in what
/// the app actually does rather than a guess.
///
/// Reads widgets and render boxes directly — finder traversal (find.descendant)
/// was pathologically slow across the whole catalog.
void main() {
  const width = 390.0;
  const pageWidth = width - (TastySpacing.marginPage * 2);

  String? labelOf(Widget w) {
    final child = switch (w) {
      FilledButton(:final child) => child,
      ElevatedButton(:final child) => child,
      OutlinedButton(:final child) => child,
      TextButton(:final child) => child,
      _ => null,
    };
    if (child is Text) return child.data;
    if (child is Row) {
      for (final c in child.children) {
        if (c is Text && (c.data?.isNotEmpty ?? false)) return c.data;
      }
    }
    return null;
  }

  for (final entry in productionScreens) {
    final builder = entry.builder;
    if (builder == null) continue;

    testWidgets('cta ${entry.slug}', (tester) async {
      await tester.binding.setSurfaceSize(const Size(width, 844));
      final prev = FlutterError.onError;
      FlutterError.onError = (_) {};

      final rows = <String>[];
      await withFakeNetworkImages(() async {
        await tester.pumpWidget(MaterialApp(
          theme: TastyTheme.lightTheme,
          darkTheme: TastyTheme.darkTheme,
          home: Builder(builder: builder),
        ));
        await tester.pump(const Duration(milliseconds: 500));

        for (final type in const [
          FilledButton,
          ElevatedButton,
          OutlinedButton,
          TextButton,
        ]) {
          for (final el in find.byType(type).evaluate()) {
            final ro = el.renderObject;
            if (ro is! RenderBox || !ro.hasSize) continue;
            final w = ro.size.width;
            if (w < pageWidth - 1) continue; // not full-width
            rows.add('CTA|${entry.slug}|$type|${w.toStringAsFixed(0)}|'
                '${labelOf(el.widget) ?? "?"}');
          }
        }
      });

      FlutterError.onError = prev;
      while (tester.takeException() != null) {}
      for (final r in rows) {
        // ignore: avoid_print
        print(r);
      }
    });
  }
}
