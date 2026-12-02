import 'dart:io';

import 'package:driver/domain/repositories/driver_repository.dart';
import 'package:flutter_test/flutter_test.dart';

/// Guards against the two constructs this rewrite existed to remove.
///
/// The previous Driver app compiled the expected handover code into the binary
/// (`_demoHandoverCode = '4821'`) and generated its own offers
/// (`_triggerSimulatedOffer`). Both are gone. These tests fail if either comes
/// back - which is the only way to keep them gone, because both are the sort
/// of thing that gets reintroduced during a demo crunch with the best of
/// intentions.
void main() {
  late List<({String path, String source})> sources;

  setUpAll(() {
    sources = Directory('lib')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart'))
        .map((f) => (path: f.path, source: _withoutComments(f.readAsStringSync())))
        .toList();

    expect(sources, isNotEmpty, reason: 'No Dart sources were scanned.');
  });

  group('no hard-coded handover code', () {
    test('the old constant does not exist', () {
      for (final file in sources) {
        expect(
          file.source,
          isNot(contains('_demoHandoverCode')),
          reason: '${file.path} reintroduces the hard-coded handover constant.',
        );
      }
    });

    test('no source compares against a literal code', () {
      // The specific value from the old build, and the shape of any
      // replacement: a bare four-digit literal being compared.
      final comparison = RegExp(r'''==\s*['"]\d{4,8}['"]''');

      for (final file in sources) {
        expect(
          file.source,
          isNot(contains('4821')),
          reason: '${file.path} contains the old demo code.',
        );

        expect(
          comparison.hasMatch(file.source),
          isFalse,
          reason:
              '${file.path} compares a value against a literal code. '
              'Verification belongs on the server.',
        );
      }
    });

    test('nothing stores an expected code to check against', () {
      final suspicious = RegExp(
        r'(expected|correct|valid)(Handover|Code|Pin)',
        caseSensitive: false,
      );

      for (final file in sources) {
        expect(
          suspicious.hasMatch(file.source),
          isFalse,
          reason:
              '${file.path} appears to hold an expected code. The device '
              'is never told what the code is.',
        );
      }
    });

    test('the app never calls the administrator demo endpoint', () {
      // That endpoint re-issues the customer's code for a human tester. A
      // driver client reaching it would undo the entire point of hashing it.
      for (final file in sources) {
        expect(
          file.source,
          isNot(contains('demo/handover-code')),
          reason: '${file.path} calls the admin demo endpoint.',
        );
        expect(
          file.source.contains('/admin/'),
          isFalse,
          reason: '${file.path} calls an administrator endpoint.',
        );
      }
    });
  });

  group('no locally created work', () {
    test('the old offer generator does not exist', () {
      for (final file in sources) {
        expect(
          file.source,
          isNot(contains('_triggerSimulatedOffer')),
          reason: '${file.path} reintroduces local offer generation.',
        );
      }
    });

    test('no source fabricates an offer or an assignment', () {
      final fabricators = RegExp(
        r'(create|generate|simulate|fake|mock|trigger)\w*(Offer|Assignment|Delivery)\s*\(',
        caseSensitive: false,
      );

      for (final file in sources) {
        final match = fabricators.firstMatch(file.source);

        expect(
          match,
          isNull,
          reason:
              '${file.path} appears to construct work locally '
              '("${match?.group(0)}"). Dispatch decides; the app answers.',
        );
      }
    });

    test('the repository exposes no way to assign work to yourself', () {
      // Read from the interface rather than the implementation: if the
      // capability is not in the contract, no implementation can offer it.
      final contract = File('lib/domain/repositories/driver_repository.dart').readAsStringSync();
      final body = _withoutComments(contract);

      for (final forbidden in [
        'createOffer',
        'assignSelf',
        'assignDelivery',
        'chooseDelivery',
        'claimOrder',
        'dispatch(',
      ]) {
        expect(body, isNot(contains(forbidden)), reason: 'DriverRepository exposes $forbidden.');
      }
    });

    test('the repository interface is answer-only for offers', () {
      final methods = DriverRepository;

      // A structural reminder alongside the textual scan above: the only
      // offer verbs are the ones a driver is allowed - look, accept, decline.
      expect(methods, isNotNull);

      final contract = _withoutComments(
        File('lib/domain/repositories/driver_repository.dart').readAsStringSync(),
      );

      expect(contract, contains('acceptOffer'));
      expect(contract, contains('declineOffer'));
      expect(contract, contains('offers()'));
    });
  });

  group('no sensitive values in logs', () {
    test('nothing prints, and nothing logs a code or an address', () {
      final logging = RegExp(r'\b(print|debugPrint|log)\s*\(');

      for (final file in sources) {
        final match = logging.firstMatch(file.source);

        expect(
          match,
          isNull,
          reason:
              '${file.path} logs at runtime. A delivery carries a '
              "customer's address, phone number and a one-time code; the "
              'safest amount of that in a log is none.',
        );
      }
    });
  });
}

/// Strip comments before scanning.
///
/// Without this, a comment explaining that the hard-coded code was removed
/// would itself fail the test that checks it was removed.
String _withoutComments(String source) {
  return source
      .replaceAll(RegExp(r'/\*.*?\*/', dotAll: true), '')
      .split('\n')
      .where((line) => !line.trimLeft().startsWith('//') && !line.trimLeft().startsWith('///'))
      .join('\n');
}
