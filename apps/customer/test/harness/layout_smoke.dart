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
  const sizes = <Size>[Size(320, 568), Size(390, 844), Size(1280, 720)];
  const scales = <double>[1.0, 1.3];

  for (final entry in screenCatalog) {
    final builder = entry.builder;
    if (builder == null) continue;

    for (final size in sizes) {
      for (final scale in scales) {
        final label = '${size.width.toInt()}x${size.height.toInt()}@$scale';
        testWidgets('${entry.slug} $label', (tester) async {
          await tester.binding.setSurfaceSize(size);

          final errors = <String>[];
          final previous = FlutterError.onError;
          FlutterError.onError = (d) => errors.add(
                d.exception.toString().replaceAll(RegExp(r'\s+'), ' '),
              );

          await withFakeNetworkImages(() async {
            await tester.pumpWidget(MaterialApp(
              theme: TastyTheme.lightTheme,
              darkTheme: TastyTheme.darkTheme,
              home: MediaQuery(
                data: MediaQueryData(textScaler: TextScaler.linear(scale)),
                child: Builder(builder: builder),
              ),
            ));
            await tester.pump(const Duration(milliseconds: 700));
            await tester.pumpWidget(const SizedBox.shrink());
            await tester.pump();
          });

          FlutterError.onError = previous;
          while (tester.takeException() != null) {}

          final infinite =
              errors.where((e) => e.contains('forces an infinite')).length;
          final overflow =
              errors.where((e) => e.contains('overflowed')).length;
          // ignore: avoid_print
          print('LAYOUT|${errors.isEmpty ? 'PASS' : 'FAIL'}|'
              '${entry.surface.name}|${entry.slug}|$label|'
              'inf=$infinite|ovf=$overflow|total=${errors.length}');
        });
      }
    }
  }
}
