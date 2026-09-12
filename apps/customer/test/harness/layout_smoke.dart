import 'package:customer/gallery/screen_catalog.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../_fake_network_images.dart';

/// Layout smoke harness. Renders every catalog screen at each viewport and
/// text scale and reports the real exceptions (not the collapsed
/// "Multiple exceptions (N)" summary the QA harness produced).
///
/// Run:  flutter test test/_layout_smoke_test.dart
void main() {
  // 320/390 are phones; 900 is the operational minimum; 1024/1280 are the
  // laptop and desktop targets.
  const sizes = <Size>[
    Size(320, 568),
    Size(390, 844),
    Size(900, 720),
    Size(1024, 768),
    Size(1280, 720),
  ];
  const scales = <double>[1.0, 1.3, 2.0];

  for (final entry in productionScreens) {
    final builder = entry.builder;
    if (builder == null) continue;

    for (final size in sizes) {
      for (final scale in scales) {
        final label = '${size.width.toInt()}x${size.height.toInt()}@$scale';
        testWidgets('${entry.slug} $label', (tester) async {
          await tester.binding.setSurfaceSize(size);

          final errors = <String>[];
          var gateFound = false;
          final previous = FlutterError.onError;
          FlutterError.onError = (d) => errors.add(
            d.exception.toString().replaceAll(RegExp(r'\s+'), ' '),
          );

          await withFakeNetworkImages(() async {
            await tester.pumpWidget(
              MaterialApp(
                theme: TastyTheme.lightTheme,
                darkTheme: TastyTheme.darkTheme,
                home: MediaQuery(
                  data: MediaQueryData(textScaler: TextScaler.linear(scale)),
                  child: Builder(builder: builder),
                ),
              ),
            );
            await tester.pump(const Duration(milliseconds: 700));
            gateFound = find
                .byKey(SupportedViewportGate.gateKey)
                .evaluate()
                .isNotEmpty;
            await tester.pumpWidget(const SizedBox.shrink());
            await tester.pump();
          });

          FlutterError.onError = previous;
          while (tester.takeException() != null) {}

          final infinite = errors
              .where((e) => e.contains('forces an infinite'))
              .length;
          final overflow = errors.where((e) => e.contains('overflowed')).length;

          // An operational surface below its minimum width is expected to show
          // the supported-device screen — that is a correct result, not a
          // failure, and the interface behind it is never built.
          final status = gateFound
              ? (errors.isEmpty ? 'GATED' : 'GATED_BROKEN')
              : (errors.isEmpty ? 'PASS' : 'FAIL');

          // ignore: avoid_print
          print(
            'LAYOUT|$status|'
            '${entry.surface.name}|${entry.slug}|$label|'
            'inf=$infinite|ovf=$overflow|total=${errors.length}',
          );

          // Assert, don't just report. This harness previously computed the
          // status, printed it, and exited 0 — so a red matrix looked green.
          // A supported production screen must render clean, and a device
          // gate must never itself be broken.
          if (status == 'GATED_BROKEN') {
            fail(
              '${entry.slug} at $label: the supported-device screen is itself '
              'broken — ${errors.length} exception(s):\n'
              '${errors.take(5).join("\n")}',
            );
          }
          if (status == 'FAIL') {
            fail(
              '${entry.slug} (${entry.surface.name}) at $label: '
              '${errors.length} layout exception(s) '
              '[infinite-width: $infinite, overflow: $overflow]\n'
              '${errors.take(5).join("\n")}',
            );
          }
        });
      }
    }
  }
}
