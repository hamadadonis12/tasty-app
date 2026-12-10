import 'package:customer/api/api_error.dart';
import 'package:customer/features/catalogue/catalogue_controller.dart';
import 'package:customer/features/session/customer_session.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fake_backend.dart';

/// Who delivers here, and what they are selling.
///
/// Answered by the backend for the location the customer has chosen. The app
/// used to ship the answer, which meant every install showed the same four
/// restaurants whether or not any of them could reach the person holding the
/// phone.
void main() {
  late FakeBackend backend;
  late CustomerSession session;
  late CatalogueController catalogue;

  setUp(() {
    backend = FakeBackend();
    session = installFakeBackend(backend);
    catalogue = CatalogueController(session: session);
  });

  tearDown(() {
    catalogue.dispose();
    teardownFakeBackend();
  });

  group('before a location is chosen', () {
    test('there is no list and nothing was asked of the backend', () async {
      await session.bootstrap();

      expect(catalogue.hasLocation, isFalse);
      expect(catalogue.restaurants, isEmpty);
      // No point, no question: asking "who delivers to nowhere" is meaningless.
      expect(backend.calls, isNot(contains('restaurants')));
    });
  });

  group('once there is one', () {
    setUp(() async {
      await session.bootstrap();
      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');
    });

    test('the four demo storefronts arrive with backend identities', () {
      expect(catalogue.restaurants, hasLength(4));

      final burger = catalogue.restaurants.firstWhere((r) => r.name == 'Burger Lab');

      expect(burger.id, 'r-burger');
      expect(burger.branchId, 'branch-burger');
      expect(burger.assetKey, 'burger-lab');
      expect(burger.logoAsset, isNotNull);
    });

    test('promoted storefronts lead, but only among the serviceable ones', () {
      // Promotion reorders; it cannot introduce a restaurant that does not
      // reach the customer.
      expect(catalogue.restaurants.first.promoted, isTrue);
      expect(catalogue.restaurants.every((r) => r.orderable), isTrue);
    });

    test('a menu is loaded per branch and keeps the backend ids', () async {
      final loaded = await catalogue.loadMenu('branch-burger');

      expect(loaded!.menu, isNotEmpty);
      expect(loaded.menu.first.id, 'item-burger');
      expect(loaded.menu.first.assetKey, 'bl-cheese-burger-ek');
      // No photo of its own, so none at all: the screen shows the
      // restaurant's logo on the brand colour, never a bundled photo (RM-39).
      expect(loaded.menu.first.image, isEmpty);
      expect(loaded.heroImage, isEmpty);
    });

    test('asking for a menu from initState does not notify mid-build',
        () async {
      /*
       * The restaurant screen asks for its menu from initState, which runs
       * inside build. A listener told to rebuild during build throws - which
       * is how this was found, on a simulator, against the live backend.
       */
      var notifiedSynchronously = false;
      var inBuild = true;

      catalogue.addListener(() {
        if (inBuild) notifiedSynchronously = true;
      });

      final pending = catalogue.loadMenu('branch-burger');
      inBuild = false;

      expect(
        notifiedSynchronously,
        isFalse,
        reason: 'loadMenu notified its listeners before returning',
      );

      await pending;
      expect(catalogue.byBranchId('branch-burger')!.menu, isNotEmpty);
    });

    test('a menu already loaded is not fetched twice', () async {
      await catalogue.loadMenu('branch-burger');
      final before = backend.calls.where((c) => c == 'menu').length;

      await catalogue.loadMenu('branch-burger');

      expect(backend.calls.where((c) => c == 'menu').length, before);
    });

    test('changing location throws the cached menus away', () async {
      await catalogue.loadMenu('branch-burger');
      expect(catalogue.byBranchId('branch-burger')!.menu, isNotEmpty);

      await session.useTemporaryPoint(lat: -4.32, lng: 15.31, label: 'Elsewhere');

      /*
       * The menu was true when it was fetched, and that is the problem.
       *
       * Keeping it would let a customer open a menu, change address, and order
       * from a branch that cannot reach them - with a screen that looked
       * perfectly correct.
       */
      expect(catalogue.byBranchId('branch-burger')!.menu, isEmpty);
    });

    test('moving outside coverage empties the list and says which it is',
        () async {
      await session.useTemporaryPoint(lat: -4.40, lng: 15.4, label: 'Far away');

      expect(catalogue.restaurants, isEmpty);
      expect(catalogue.isOutsideCoverage, isTrue);
      // Distinct from a failure: "nothing reaches you" and "we could not
      // load" need different screens.
      expect(catalogue.status, DiscoveryStatus.loaded);
    });

    test('a failed load is reported as a failure, not as an empty city',
        () async {
      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.network,
        message: 'No connection.',
      );

      await session.useTemporaryPoint(lat: -4.3167, lng: 15.3, label: 'Gombe');

      expect(catalogue.status, DiscoveryStatus.failed);
      expect(catalogue.isOutsideCoverage, isFalse);
      expect(catalogue.failure!.code, ApiErrorCode.network);
    });

    test('a failed menu load is reported against that branch alone', () async {
      backend.nextFailure = const ApiFailure(
        code: ApiErrorCode.network,
        message: 'No connection.',
      );

      await catalogue.loadMenu('branch-burger');

      expect(catalogue.menuFailure('branch-burger')!.code, ApiErrorCode.network);
      expect(catalogue.menuFailure('branch-shawar'), isNull);
    });

    test('tags filter what is already serviceable', () {
      final burgers = catalogue.forTag('burgers');

      expect(burgers, isNotEmpty);
      expect(burgers.every((r) => r.orderable), isTrue);
    });
  });
}
