import 'package:customer/owner/owner_controller.dart';
import 'package:customer/owner/owner_models.dart';
import 'package:customer/owner/owner_repository.dart';
import 'package:customer/owner/owner_screens.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// Behaviour tests for the restaurant-owner portal (Group 5).
///
/// Covers the six flows named in the acceptance criteria: branch switching,
/// read-only aggregate mode, unsaved-change protection, availability
/// rollback, retry, and offline behaviour.
void main() {
  late MockOwnerRepository repo;
  late OwnerController controller;

  Future<void> pump(
    WidgetTester tester, {
    Size size = const Size(390, 844),
    double scale = 1.0,
  }) async {
    await tester.binding.setSurfaceSize(size);
    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        home: MediaQuery(
          data: MediaQueryData(textScaler: TextScaler.linear(scale)),
          child: OwnerMenuScreen(controller: controller),
        ),
      ));
      await tester.pumpAndSettle();
    });
  }

  setUp(() {
    repo = MockOwnerRepository(latency: Duration.zero);
    controller = OwnerController(repository: repo, accountId: 'test-owner');
  });

  group('branch selection', () {
    test('persisted branch is restored when still accessible', () async {
      final c = OwnerController(
          repository: repo, accountId: 'test-owner', persistedBranchId: 'limete');
      await c.load();
      expect(c.branchId, 'limete');
      expect(c.branchRestoreNotice, isNull);
    });

    test('unknown persisted branch falls back and explains why', () async {
      final c = OwnerController(
          repository: repo, accountId: 'test-owner', persistedBranchId: 'sold-off');
      await c.load();
      expect(c.branchId, 'gombe', reason: 'falls back to first accessible');
      expect(c.branchRestoreNotice, contains('no longer available'));
    });

    test('switching branch loads that branch and clears state', () async {
      await controller.load();
      controller.stageEdit(
        controller.items.first.id,
        const ItemDraft(name: 'Renamed'),
      );
      expect(controller.isDirty, isTrue);

      await controller.selectBranch('kasa-vubu');

      expect(controller.branchId, 'kasa-vubu');
      expect(controller.isDirty, isFalse, reason: 'drafts do not leak across branches');
      expect(controller.items.every((i) => i.branchId == 'kasa-vubu'), isTrue);
    });
  });

  group('read-only aggregate mode', () {
    test('all-branches blocks writes and aggregates every branch', () async {
      await controller.load();
      await controller.selectBranch(kAllBranches);

      expect(controller.isAllBranches, isTrue);
      expect(controller.canWrite, isFalse);
      expect(controller.aggregate.liveOrders, 15);
      expect(controller.aggregate.openBranches, 2);
    });

    testWidgets('shows the read-only banner and hides Select', (tester) async {
      await controller.load();
      await controller.selectBranch(kAllBranches);
      await pump(tester);

      expect(find.byKey(const Key('owner-readonly-banner')), findsOneWidget);
      expect(find.text('Choose a branch to make changes.'), findsOneWidget);
      expect(find.byKey(const Key('owner-select-action')), findsNothing);
    });

    test('staging an edit is refused in aggregate mode', () async {
      await controller.load();
      final id = controller.items.first.id;
      await controller.selectBranch(kAllBranches);
      controller.stageEdit(id, const ItemDraft(name: 'Nope'));
      expect(controller.isDirty, isFalse);
    });
  });

  group('availability — immediate write', () {
    test('optimistic apply then confirm', () async {
      await controller.load();
      final item = controller.items.firstWhere(
        (i) => i.availability == Availability.available,
      );

      await controller.setAvailability(
          item.id, Availability.outUntilNextOpening);

      expect(controller.writeState(item.id), WriteState.saved);
      expect(
        controller.items.firstWhere((i) => i.id == item.id).availability,
        Availability.outUntilNextOpening,
      );
    });

    test('rolls back to the server value when the write fails', () async {
      await controller.load();
      final item = controller.items.firstWhere(
        (i) => i.availability == Availability.available,
      );
      repo.failNextWrite = const OwnerWriteException('Server rejected it.');

      await controller.setAvailability(
          item.id, Availability.outUntilNextOpening);

      expect(controller.writeState(item.id), WriteState.failed);
      expect(controller.writeError(item.id), 'Server rejected it.');
      expect(
        controller.items.firstWhere((i) => i.id == item.id).availability,
        Availability.available,
        reason: 'must roll back, not keep the optimistic value',
      );
    });

    test('retry after a failure succeeds', () async {
      await controller.load();
      final item = controller.items.firstWhere(
        (i) => i.availability == Availability.available,
      );
      repo.failNextWrite = const OwnerWriteException('Transient.');
      await controller.setAvailability(
          item.id, Availability.outUntilNextOpening);
      expect(controller.writeState(item.id), WriteState.failed);

      await controller.retryAvailability(item.id);

      expect(controller.writeState(item.id), WriteState.saved);
      expect(
        controller.items.firstWhere((i) => i.id == item.id).availability,
        Availability.outUntilNextOpening,
      );
    });

    testWidgets('failure surfaces an inline Retry control', (tester) async {
      await controller.load();
      await pump(tester);
      final item = controller.items.firstWhere(
        (i) => i.availability == Availability.available,
      );
      repo.failNextWrite = const OwnerWriteException('Network dropped.');

      await tester.tap(find.byKey(Key('avail-${item.id}')));
      await tester.pumpAndSettle();

      expect(find.byKey(Key('owner-failed-${item.id}')), findsOneWidget);
      expect(find.byKey(Key('retry-${item.id}')), findsOneWidget);
    });
  });

  group('unsaved-change protection', () {
    test('staged edits are counted and shown before saving', () async {
      await controller.load();
      final id = controller.items.first.id;

      controller.stageEdit(id, const ItemDraft(priceUsd: 99.0));

      expect(controller.isDirty, isTrue);
      expect(controller.dirtyCount, 1);
      expect(controller.hasDraft(id), isTrue);
      expect(controller.items.firstWhere((i) => i.id == id).priceUsd, 99.0,
          reason: 'the list shows what the owner typed');
    });

    test('discard restores the server values', () async {
      await controller.load();
      final id = controller.items.first.id;
      final original = controller.items.first.priceUsd;

      controller.stageEdit(id, const ItemDraft(priceUsd: 99.0));
      controller.discardDrafts();

      expect(controller.isDirty, isFalse);
      expect(controller.items.firstWhere((i) => i.id == id).priceUsd, original);
    });

    test('save commits and clears the drafts', () async {
      await controller.load();
      final id = controller.items.first.id;
      controller.stageEdit(id, const ItemDraft(name: 'Poulet Moambe Deluxe'));

      final ok = await controller.saveAll();

      expect(ok, isTrue);
      expect(controller.isDirty, isFalse);
      expect(controller.items.firstWhere((i) => i.id == id).name,
          'Poulet Moambe Deluxe');
    });

    testWidgets('the unsaved bar appears with a Save and Discard',
        (tester) async {
      await controller.load();
      await pump(tester);
      expect(find.byKey(const Key('owner-unsaved-bar')), findsNothing);

      controller.stageEdit(
          controller.items.first.id, const ItemDraft(priceUsd: 42));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('owner-unsaved-bar')), findsOneWidget);
      expect(find.text('1 unsaved change'), findsOneWidget);
      expect(find.text('Discard'), findsOneWidget);
      expect(find.text('Save'), findsOneWidget);
    });
  });

  group('offline', () {
    test('writes are refused, not queued', () async {
      await controller.load();
      final item = controller.items.first;
      repo.isOnline = false;

      expect(controller.canWrite, isFalse);
      await controller.setAvailability(item.id, Availability.hidden);

      expect(controller.writeState(item.id), WriteState.idle,
          reason: 'nothing was attempted or queued');
      expect(controller.items.firstWhere((i) => i.id == item.id).availability,
          item.availability);
    });

    testWidgets('shows a persistent offline banner', (tester) async {
      await controller.load();
      repo.isOnline = false;
      await pump(tester);

      expect(find.byKey(const Key('owner-offline-banner')), findsOneWidget);
      expect(find.byKey(const Key('owner-select-action')), findsNothing);
    });
  });

  group('selection and bulk', () {
    testWidgets('Select action is discoverable, not long-press only',
        (tester) async {
      await controller.load();
      await pump(tester);

      expect(find.byKey(const Key('owner-select-action')), findsOneWidget);
      await tester.tap(find.byKey(const Key('owner-select-action')));
      await tester.pumpAndSettle();

      expect(controller.selectionMode, isTrue);
      expect(find.byKey(const Key('owner-bulk-bar')), findsOneWidget);
    });

    test('bulk availability returns the previous values for undo', () async {
      await controller.load();
      controller.enterSelection();
      controller.selectAll();

      final previous =
          await controller.bulkSetAvailability(Availability.hidden);

      expect(previous, isNotEmpty);
      expect(controller.items.every((i) => i.availability == Availability.hidden),
          isTrue);

      await controller.restoreAvailability(previous);
      expect(controller.items.any((i) => i.availability == Availability.available),
          isTrue);
    });
  });

  group('out of stock resets at next opening, not midnight', () {
    test('a branch with a schedule exposes its next opening', () async {
      await controller.load();
      expect(controller.branch!.schedule.isValid, isTrue);
      expect(controller.branch!.schedule.opensAt!.hour, 10);
    });

    test('a branch without a schedule requires manual restoration', () async {
      await controller.load();
      await controller.selectBranch('limete');
      expect(controller.branch!.schedule.isValid, isFalse);
    });

    test('the customer-facing label names the reset point', () {
      expect(Availability.outUntilNextOpening.label,
          'Out of stock until next opening');
    });
  });

  group('mobile usability at the extremes', () {
    testWidgets('cards render at 320px and 2.0x text scale', (tester) async {
      await controller.load();
      await pump(tester, size: const Size(320, 568), scale: 2.0);

      expect(find.byType(OwnerMenuScreen), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  });
}
