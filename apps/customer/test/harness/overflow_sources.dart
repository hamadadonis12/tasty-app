import 'package:customer/gallery/screen_catalog.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../_fake_network_images.dart';

/// Attributes every layout error to the source location of the widget that
/// caused it, so shared patterns can be fixed once instead of screen by
/// screen. Prints: SRC|slug|WxH@scale|file:line|widget|message
void main() {
  const sizes = <Size>[
    Size(320, 568),
    Size(390, 844),
    Size(900, 720),
    Size(1024, 768),
    Size(1280, 720),
  ];
  const scales = <double>[1.0, 1.3, 2.0];
  final widgetRe = RegExp(r'The relevant error-causing widget was:\s*(\w+)');
  final srcRe = RegExp(r'([A-Za-z_0-9]+\.dart):(\d+):(\d+)');
  final msgRe = RegExp(r'(A RenderFlex overflowed by [\d.]+ pixels on the \w+|'
      r'BoxConstraints forces an infinite \w+|[^\n]{0,60})');

  for (final entry in productionScreens) {
    final builder = entry.builder;
    if (builder == null) continue;

    for (final size in sizes) {
      for (final scale in scales) {
      testWidgets('${entry.slug}@${size.width.toInt()}x$scale', (tester) async {
        await tester.binding.setSurfaceSize(size);
        final details = <String>[];
        final prev = FlutterError.onError;
        FlutterError.onError = (d) => details.add(d.toString());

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
        FlutterError.onError = prev;
        while (tester.takeException() != null) {}

        for (final d in details) {
          final w = widgetRe.firstMatch(d)?.group(1) ?? '?';
          final src = srcRe.firstMatch(d);
          final loc = src == null ? '?' : '${src.group(1)}:${src.group(2)}';
          final msg = msgRe.firstMatch(d.split('\n').firstWhere(
                  (l) => l.contains('overflowed') || l.contains('infinite'),
                  orElse: () => d.split('\n').first))
              ?.group(1)
              ?.trim();
          // ignore: avoid_print
          print('SRC|${entry.slug}|${size.width.toInt()}@$scale|$loc|$w|$msg');
        }
      });
      }
    }
  }
}
