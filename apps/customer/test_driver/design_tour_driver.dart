import 'dart:io';

import 'package:integration_test/integration_test_driver_extended.dart';

/// Saves the design tour's screenshots to $TOUR_OUT (default build/design_tour).
Future<void> main() async {
  final out = Platform.environment['TOUR_OUT'] ?? 'build/design_tour';

  await integrationDriver(
    onScreenshot: (String name, List<int> bytes, [Map<String, Object?>? args]) async {
      final file = File('$out/$name.png');
      await file.parent.create(recursive: true);
      await file.writeAsBytes(bytes);
      stdout.writeln('SCREENSHOT ${file.path} (${bytes.length} bytes)');
      return true;
    },
  );
}
