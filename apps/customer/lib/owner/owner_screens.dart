import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import 'owner_branch_store.dart';
import 'owner_bulk_bar.dart';
import 'owner_controller.dart';
import 'owner_menu_view.dart';
import 'owner_repository.dart';
import 'owner_scaffold.dart';

/// Account id used by the gallery and demo builds only.
///
/// Production must pass the authenticated backend owner id instead, so the
/// stored branch is scoped to the real account. It is a visible constant
/// rather than a default parameter precisely so this is not forgotten.
const String kDemoOwnerAccountId = 'demo-owner';

/// Composition root for the owner portal.
///
/// Wires the real preference store so a branch choice survives a restart.
/// Production supplies a live [OwnerRepository] and the authenticated
/// [accountId]; everything else is unchanged.
OwnerController buildOwnerController({
  required String accountId,
  OwnerRepository? repository,
  OwnerBranchSelectionStore? branchStore,
}) =>
    OwnerController(
      repository: repository ?? MockOwnerRepository(),
      accountId: accountId,
      branchStore: branchStore ?? SharedPrefsOwnerBranchStore(),
    )..load();

/// Gallery/demo controller: real persistence, explicit demo account.
OwnerController buildDemoOwnerController() =>
    buildOwnerController(accountId: kDemoOwnerAccountId);

/// Common host: loads once, then renders [builder] inside [OwnerScaffold].
class _OwnerHost extends StatefulWidget {
  const _OwnerHost({
    required this.title,
    required this.builder,
    this.controller,
    this.selectable = false,
  });

  final String title;
  final Widget Function(OwnerController) builder;
  final OwnerController? controller;
  final bool selectable;

  @override
  State<_OwnerHost> createState() => _OwnerHostState();
}

class _OwnerHostState extends State<_OwnerHost> {
  late final OwnerController _controller =
      widget.controller ?? buildDemoOwnerController();

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: _controller,
      builder: (context, _) => OwnerScaffold(
        controller: _controller,
        title: widget.title,
        actions: [
          if (widget.selectable &&
              _controller.canWrite &&
              !_controller.selectionMode)
            TextButton(
              key: const Key('owner-select-action'),
              onPressed: _controller.enterSelection,
              child: const Text('Select'),
            ),
        ],
        child: Column(
          children: [
            Expanded(child: widget.builder(_controller)),
            if (widget.selectable) OwnerBulkBar(controller: _controller),
          ],
        ),
      ),
    );
  }
}

/// Inventory Levels — stock-focused.
class OwnerInventoryScreen extends StatelessWidget {
  const OwnerInventoryScreen({super.key, this.controller});
  final OwnerController? controller;

  @override
  Widget build(BuildContext context) => _OwnerHost(
        title: 'Inventory Levels',
        controller: controller,
        selectable: true,
        builder: (c) => OwnerMenuView(controller: c, showStock: true),
      );
}

/// Menu Management — price and availability focused.
class OwnerMenuScreen extends StatelessWidget {
  const OwnerMenuScreen({super.key, this.controller});
  final OwnerController? controller;

  @override
  Widget build(BuildContext context) => _OwnerHost(
        title: 'Menu Management',
        controller: controller,
        selectable: true,
        builder: (c) => OwnerMenuView(controller: c),
      );
}

/// Staff & Kitchen Analytics — stacked cards on mobile, grid on desktop.
class OwnerStaffScreen extends StatelessWidget {
  const OwnerStaffScreen({super.key, this.controller});
  final OwnerController? controller;

  @override
  Widget build(BuildContext context) => _OwnerHost(
        title: 'Staff & Kitchen',
        controller: controller,
        builder: (c) => _StaffView(controller: c),
      );
}

class _StaffView extends StatelessWidget {
  const _StaffView({required this.controller});
  final OwnerController controller;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    if (controller.loading) {
      return const Center(child: CircularProgressIndicator());
    }
    if (controller.isAllBranches) {
      return ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text('Select a branch to see its team.', style: t.bodyMedium),
        ],
      );
    }

    final staff = controller.staff;
    final onDuty = staff.where((s) => s.onDuty).length;
    final covers = staff.fold(0, (s, m) => s + m.covers);
    final avg = staff.isEmpty
        ? 0.0
        : staff.map((s) => s.avgPrepMinutes).reduce((a, b) => a + b) /
            staff.length;

    return ListView(
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      children: [
        Wrap(
          spacing: 12,
          runSpacing: 12,
          children: [
            _Metric(label: 'On duty', value: '$onDuty'),
            _Metric(label: 'Covers', value: '$covers'),
            _Metric(
                label: 'Avg prep', value: '${avg.toStringAsFixed(1)} min'),
          ],
        ),
        const SizedBox(height: TastySpacing.stackLg),
        Text('Team', style: t.titleMedium),
        const SizedBox(height: TastySpacing.stackSm),
        for (final m in staff)
          Card(
            margin: const EdgeInsets.only(bottom: 8),
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Row(
                children: [
                  CircleAvatar(
                    backgroundColor:
                        scheme.primaryContainer.withValues(alpha: 0.3),
                    child: Text(
                      m.name.isEmpty ? '?' : m.name.characters.first,
                      style: TextStyle(color: scheme.onSurface),
                    ),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(m.name,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: t.titleSmall),
                        Text(
                          '${m.role} · ${m.onDuty ? 'on duty' : 'off'}',
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: t.labelSmall
                              ?.copyWith(color: scheme.onSurfaceVariant),
                        ),
                      ],
                    ),
                  ),
                  const SizedBox(width: 8),
                  Flexible(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.end,
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text('${m.covers}',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: t.titleSmall),
                        Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Icon(
                              m.trendUp
                                  ? Icons.trending_up
                                  : Icons.trending_down,
                              size: 14,
                              color: m.trendUp
                                  ? TastyColors.success
                                  : scheme.error,
                            ),
                            const SizedBox(width: 4),
                            Flexible(
                              child: Text(
                                '${m.avgPrepMinutes.toStringAsFixed(1)}m',
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                style: t.labelSmall,
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
      ],
    );
  }
}

class _Metric extends StatelessWidget {
  const _Metric({required this.label, required this.value});
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    return Container(
      constraints: const BoxConstraints(minWidth: 110),
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xlRadius,
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: t.labelSmall?.copyWith(color: scheme.onSurfaceVariant)),
          const SizedBox(height: 4),
          Text(value,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: t.titleLarge?.copyWith(color: scheme.primary)),
        ],
      ),
    );
  }
}
