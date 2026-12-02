import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

/// A guard against the simulation coming back.
///
/// The Customer app used to place orders on the device: a locally generated
/// reference, a handover PIN made up in Dart, a driver name taken from a list
/// of five, an ETA from a counter, and delivery stages advanced by a periodic
/// timer. A customer could be told their food was two minutes away while it
/// sat on a counter, and the "order" existed nowhere but their phone.
///
/// All of it is the backend's now. The simulation still exists, in one file,
/// under lib/gallery, so the design of those states can be reviewed - and this
/// test is what stops it being wired back into a screen a customer reaches.
void main() {
  /// Everything a customer can actually get to.
  List<File> productionSources() {
    final roots = ['lib/screens/customer', 'lib/features', 'lib/widgets', 'lib/state'];
    final files = <File>[];

    for (final root in roots) {
      final directory = Directory(root);
      if (!directory.existsSync()) continue;

      for (final entity in directory.listSync(recursive: true)) {
        if (entity is File && entity.path.endsWith('.dart')) files.add(entity);
      }
    }

    // main.dart is reachable by definition.
    files.add(File('lib/main.dart'));

    return files;
  }

  /// The constructs that invent what only the backend can know.
  ///
  /// Keyed by what goes wrong if one comes back, because a bare list of
  /// identifiers tells whoever trips this test nothing about why.
  const forbidden = <String, String>{
    '_startOrderSimulation':
        'advances delivery stages on a device timer, so the screen can claim '
            'an order moved when it did not',
    'CartController.instance.placeOrder':
        "records an order in memory with a reference the restaurant and the "
            'driver have never heard of',
    'cart.placeOrder':
        'records an order in memory rather than on the server',
    '_driverFirstNames': 'invents a driver who does not exist',
    '_driverLastNames': 'invents a driver who does not exist',
    'verificationPin':
        'a handover code generated on the device - the one credential that '
            'must come from the server, and must never be held by the app '
            'doing the verifying',
    '_earnLoyaltyFromOrder':
        'awards points locally, so a balance can disagree with the ledger '
            'that is supposed to explain it',
  };

  test('no production Customer source invents what the backend knows', () {
    final offences = <String>[];

    for (final file in productionSources()) {
      // The cart controller still holds the simulation for the gallery to
      // drive; what matters is that no screen calls into it.
      if (file.path.endsWith('lib/state/cart_controller.dart')) continue;

      final contents = file.readAsStringSync();

      for (final entry in forbidden.entries) {
        if (contents.contains(entry.key)) {
          offences.add('${file.path} uses ${entry.key} — which ${entry.value}');
        }
      }
    }

    expect(offences, isEmpty, reason: offences.join('\n'));
  });

  test('the simulated tracker lives only in the gallery', () {
    final simulated = File('lib/gallery/showcase/simulated_order_tracking_screen.dart');

    expect(
      simulated.existsSync(),
      isTrue,
      reason: 'the simulated tracker should be kept for the gallery, not deleted',
    );

    // And nothing a customer reaches imports it.
    for (final file in productionSources()) {
      expect(
        file.readAsStringSync(),
        isNot(contains('simulated_order_tracking_screen')),
        reason: '${file.path} imports the simulated tracker',
      );
    }
  });

  test('nothing claims an order lives only on this device', () {
    for (final file in productionSources()) {
      final contents = file.readAsStringSync().toLowerCase();

      /*
       * The notice was true while orders existed nowhere else.
       *
       * It is not any more, and a stale reassurance is worse than none: it
       * teaches people to disbelieve the notices that are still true. Scoped
       * to claims about orders - a rating really does stay on the device,
       * because there is no endpoint for one.
       */
      for (final claim in [
        'this order exists only on this device',
        'no database, no network',
        'order kept in memory',
        'recording order #',
      ]) {
        expect(
          contents,
          isNot(contains(claim)),
          reason: '${file.path} still says "$claim"',
        );
      }
    }
  });

  test('the real tracking screen is what production navigates to', () {
    for (final path in [
      'lib/main.dart',
      'lib/screens/customer/home_shell.dart',
      'lib/screens/customer/checkout_payment_screen.dart',
    ]) {
      final contents = File(path).readAsStringSync();

      expect(
        contents,
        contains('LiveTrackingScreen'),
        reason: '$path should open the backend-driven tracker',
      );
      expect(
        contents,
        isNot(contains('LiveOrderTrackingScreen')),
        reason: '$path still opens the simulated tracker',
      );
    }
  });
}
