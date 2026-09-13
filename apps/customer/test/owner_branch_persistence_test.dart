import 'package:customer/owner/owner_branch_store.dart';
import 'package:customer/owner/owner_controller.dart';
import 'package:customer/owner/owner_models.dart';
import 'package:customer/owner/owner_repository.dart';
import 'package:customer/owner/owner_screens.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';

/// Branch persistence. Only the selected branch id is stored, scoped per
/// account, validated on load, and never allowed to block the portal.
void main() {
  late MockOwnerRepository repo;

  setUp(() => repo = MockOwnerRepository(latency: Duration.zero));

  OwnerController build(
    OwnerBranchSelectionStore store, {
    String accountId = 'owner-a',
  }) =>
      OwnerController(
        repository: repo,
        accountId: accountId,
        branchStore: store,
      );

  test('restores a valid stored branch', () async {
    final store = InMemoryOwnerBranchStore({'owner-a': 'kasa-vubu'});
    final c = build(store);

    await c.load();

    expect(c.branchId, 'kasa-vubu');
    expect(c.branchRestoreNotice, isNull);
  });

  test('restores the All branches sentinel', () async {
    final store = InMemoryOwnerBranchStore({'owner-a': kAllBranches});
    final c = build(store);

    await c.load();

    expect(c.isAllBranches, isTrue);
    expect(c.canWrite, isFalse);
  });

  test('switching branch writes the new id', () async {
    final store = InMemoryOwnerBranchStore();
    final c = build(store);
    await c.load();

    await c.selectBranch('limete');

    expect(await store.read('owner-a'), 'limete');
  });

  test('an invalid stored branch falls back, explains, and is replaced',
      () async {
    final store = InMemoryOwnerBranchStore({'owner-a': 'closed-down'});
    final c = build(store);

    await c.load();

    expect(c.branchId, 'gombe', reason: 'falls back to first accessible');
    expect(c.branchRestoreNotice, contains('no longer available'));
    expect(await store.read('owner-a'), 'gombe',
        reason: 'the invalid value must be replaced, not left to fail again');
  });

  test('accounts are isolated — one owner never inherits another\'s branch',
      () async {
    final store = InMemoryOwnerBranchStore();
    final a = build(store, accountId: 'owner-a');
    await a.load();
    await a.selectBranch('limete');

    final b = build(store, accountId: 'owner-b');
    await b.load();

    expect(b.branchId, 'gombe', reason: 'owner-b has no stored branch');
    expect(await store.read('owner-a'), 'limete', reason: 'unaffected');
  });

  test('logout clears only this account', () async {
    final store = InMemoryOwnerBranchStore(
      {'owner-a': 'limete', 'owner-b': 'kasa-vubu'},
    );
    final c = build(store, accountId: 'owner-a');
    await c.load();

    await c.forgetStoredBranch();

    expect(await store.read('owner-a'), isNull);
    expect(await store.read('owner-b'), 'kasa-vubu');
  });

  test('a read failure does not block the portal', () async {
    final store = InMemoryOwnerBranchStore({'owner-a': 'limete'})
      ..failing = true;
    final c = build(store);

    await c.load();

    expect(c.loading, isFalse);
    expect(c.branchId, 'gombe', reason: 'falls back to a usable branch');
    expect(c.items, isNotEmpty);
  });

  test('a write failure keeps the selection for this session', () async {
    final store = InMemoryOwnerBranchStore();
    final c = build(store);
    await c.load();
    store.failing = true;

    await c.selectBranch('kasa-vubu');

    expect(c.branchId, 'kasa-vubu', reason: 'session selection survives');
    expect(store.writes, greaterThan(0), reason: 'a write was attempted');
  });

  testWidgets('a cancelled unsaved-change prompt persists nothing',
      (tester) async {
    final store = InMemoryOwnerBranchStore();
    final c = build(store);
    await c.load();
    final startingBranch = c.branchId;
    c.stageEdit(c.items.first.id, const ItemDraft(priceUsd: 42));

    await tester.binding.setSurfaceSize(const Size(390, 844));
    await withFakeNetworkImages(() async {
      await tester.pumpWidget(MaterialApp(
        theme: TastyTheme.lightTheme,
        home: OwnerMenuScreen(controller: c),
      ));
      await tester.pumpAndSettle();

      // Open the selector; the guard should interrupt.
      await tester.tap(find.byKey(const Key('owner-branch-selector')));
      await tester.pumpAndSettle();
      expect(find.text('Discard unsaved changes?'), findsOneWidget);

      await tester.tap(find.text('Keep editing'));
      await tester.pumpAndSettle();
    });

    expect(c.branchId, startingBranch, reason: 'branch did not change');
    expect(c.isDirty, isTrue, reason: 'edits were kept');
    expect(await store.read('owner-a'), isNull,
        reason: 'nothing may be persisted when the guard is cancelled');
  });

  test('the preference key is scoped by account', () {
    expect(SharedPrefsOwnerBranchStore.keyFor('owner-a'),
        'owner.selected_branch.owner-a');
    expect(SharedPrefsOwnerBranchStore.keyFor('owner-b'),
        isNot(SharedPrefsOwnerBranchStore.keyFor('owner-a')));
  });
}
