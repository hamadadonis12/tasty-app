import 'dart:io';

import 'package:integration_test/integration_test_driver_extended.dart';

/// Writes the screenshots the acceptance pass takes.
///
/// `takeScreenshot` inside an integration test hands the bytes to the driver;
/// without a driver that writes them, the call succeeds and the image goes
/// nowhere. Run the journey through `flutter drive` with this file so the PNGs
/// land in docs/screenshots and can be reviewed.
Future<void> main() async {
  await integrationDriver(
    onScreenshot: (String name, List<int> bytes, [Map<String, Object?>? args]) async {
      final file = File('docs/screenshots/$name.png');

      await file.parent.create(recursive: true);
      await file.writeAsBytes(bytes);

      stdout.writeln('SCREENSHOT ${file.path} (${bytes.length} bytes)');

      return true;
    },
  );
}
