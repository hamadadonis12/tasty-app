import 'package:customer/gallery/screen_catalog.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '../_fake_network_images.dart';

/// Focused diagnostic: set SLUG/W/H below, prints full error details.
const _slug = String.fromEnvironment('slug', defaultValue: '');
const _w = int.fromEnvironment('w', defaultValue: 320);
const _h = int.fromEnvironment('h', defaultValue: 568);
const _scale = String.fromEnvironment('scale', defaultValue: '1.0');

void main() {
  testWidgets('diagnose $_slug', (tester) async {
    await tester.binding.setSurfaceSize(Size(_w.toDouble(), _h.toDouble()));
    final entry = screenCatalog.firstWhere((e) => e.slug == _slug);

    final out = <String>[];
    final prev = FlutterError.onError;
    FlutterError.onError = (d) => out.add(d.toString());

    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        darkTheme: TastyTheme.darkTheme,
        home: MediaQuery(
          data: MediaQueryData(
              textScaler: TextScaler.linear(double.parse(_scale))),
          child: Builder(builder: entry.builder!),
        ),
      ));
      await tester.pump(const Duration(milliseconds: 700));
    });
    FlutterError.onError = prev;
    while (tester.takeException() != null) {}

    for (final o in out) {
      final lines = o.split('\n');
      final keep = lines.takeWhile((l) => !l.startsWith('When the exception'));
      // ignore: avoid_print
      print('ERR>>> ${keep.join(' | ')}');
    }
  });
}
