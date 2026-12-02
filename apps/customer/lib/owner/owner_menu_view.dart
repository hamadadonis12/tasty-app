import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import 'owner_controller.dart';
import 'owner_models.dart';
import 'owner_scaffold.dart';

/// Menu / inventory list. Cards below [kOwnerDesktopBreakpoint], table above.
class OwnerMenuView extends StatelessWidget {
  const OwnerMenuView({
    super.key,
    required this.controller,
    this.showStock = false,
  });

  final OwnerController controller;

  /// Inventory emphasises stock; Menu Management emphasises price.
  final bool showStock;

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: controller,
      builder: (context, _) {
        if (controller.loading) {
          return const Center(child: CircularProgressIndicator());
        }
        if (controller.isAllBranches) {
          return _AggregateView(controller: controller);
        }
        final items = controller.items;
        if (items.isEmpty) {
          return const Center(child: Text('No items on this menu yet.'));
        }
        return isOwnerDesktop(context)
            ? _MenuTable(controller: controller, showStock: showStock)
            : ListView.separated(
                padding: const EdgeInsets.all(TastySpacing.marginPage),
                itemCount: items.length,
                separatorBuilder: (_, _) =>
                    const SizedBox(height: TastySpacing.stackSm),
                itemBuilder: (_, i) => OwnerMenuCard(
                  controller: controller,
                  item: items[i],
                  showStock: showStock,
                ),
              );
      },
    );
  }
}

/// One item as a card. Must stay usable at 320px and 2.0x text scale, so every
/// row flexes and nothing is pinned to an intrinsic width.
class OwnerMenuCard extends StatelessWidget {
  const OwnerMenuCard({
    super.key,
    required this.controller,
    required this.item,
    this.showStock = false,
  });

  final OwnerController controller;
  final MenuItem item;
  final bool showStock;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    final selected = controller.selection.contains(item.id);
    final state = controller.writeState(item.id);
    final staged = controller.hasDraft(item.id);

    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.xlRadius,
      child: InkWell(
        borderRadius: TastyRadii.xlRadius,
        onLongPress: controller.canWrite
            ? () {
                HapticFeedback.selectionClick();
                controller.enterSelection();
                controller.toggleSelected(item.id);
              }
            : null,
        onTap: controller.selectionMode
            ? () => controller.toggleSelected(item.id)
            : null,
        child: Container(
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            borderRadius: TastyRadii.xlRadius,
            border: Border.all(
              color: staged
                  ? scheme.primary
                  : scheme.outlineVariant.withValues(alpha: 0.4),
              width: staged ? 1.5 : 1,
            ),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (controller.selectionMode)
                    Padding(
                      padding: const EdgeInsets.only(right: 8),
                      child: Icon(
                        selected
                            ? Icons.check_box
                            : Icons.check_box_outline_blank,
                        color: selected ? scheme.primary : scheme.outline,
                      ),
                    ),
                  Expanded(
                    child: Text(item.name,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: t.titleSmall
                            ?.copyWith(fontWeight: FontWeight.w700)),
                  ),
                  const SizedBox(width: 8),
                  Flexible(
                    child: Text('\$${item.priceUsd.toStringAsFixed(2)}',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: t.titleSmall
                            ?.copyWith(color: scheme.primary)),
                  ),
                ],
              ),
              const SizedBox(height: 2),
              Text(item.category,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: t.labelSmall
                      ?.copyWith(color: scheme.onSurfaceVariant)),
              if (showStock) ...[
                const SizedBox(height: 6),
                Text('${item.stock} in stock',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: t.labelMedium),
              ],
              if (staged) ...[
                const SizedBox(height: 8),
                _Chip(
                  key: const Key('owner-staged-chip'),
                  icon: Icons.edit_note,
                  label: 'Not saved yet',
                  fg: scheme.primary,
                  bg: scheme.primaryContainer.withValues(alpha: 0.25),
                ),
              ],
              const SizedBox(height: 10),
              _AvailabilityControl(
                controller: controller,
                item: item,
                state: state,
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// The immediate-write control. Shows Saving / Saved / Retry so "already live"
/// is never confused with "staged".
class _AvailabilityControl extends StatelessWidget {
  const _AvailabilityControl({
    required this.controller,
    required this.item,
    required this.state,
  });

  final OwnerController controller;
  final MenuItem item;
  final WriteState state;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    final on = item.availability == Availability.available;
    final enabled = controller.canWrite && state != WriteState.saving;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Row(
          children: [
            Expanded(
              child: Text(
                item.availability.label,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
                style: t.labelMedium?.copyWith(
                  color: on ? TastyColors.success : scheme.onSurfaceVariant,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ),
            const SizedBox(width: 8),
            Switch(
              key: Key('avail-${item.id}'),
              value: on,
              onChanged: enabled
                  ? (v) => controller.setAvailability(
                        item.id,
                        v
                            ? Availability.available
                            : Availability.outUntilNextOpening,
                      )
                  : null,
            ),
          ],
        ),
        if (state == WriteState.saving)
          Row(
            key: const Key('owner-saving'),
            children: [
              const SizedBox(
                height: 12,
                width: 12,
                child: CircularProgressIndicator(strokeWidth: 2),
              ),
              const SizedBox(width: 8),
              Flexible(
                child: Text('Saving…',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: t.labelSmall),
              ),
            ],
          )
        else if (state == WriteState.saved)
          Row(
            key: const Key('owner-saved'),
            children: [
              Icon(Icons.cloud_done, size: 14, color: TastyColors.success),
              const SizedBox(width: 6),
              Flexible(
                child: Text('Saved — live now',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: t.labelSmall
                        ?.copyWith(color: TastyColors.success)),
              ),
            ],
          )
        else if (state == WriteState.failed)
          Row(
            key: Key('owner-failed-${item.id}'),
            children: [
              Icon(Icons.error_outline, size: 14, color: scheme.error),
              const SizedBox(width: 6),
              Expanded(
                child: Text(
                  controller.writeError(item.id) ?? 'Could not save.',
                  maxLines: 3,
                  overflow: TextOverflow.ellipsis,
                  style: t.labelSmall?.copyWith(color: scheme.error),
                ),
              ),
              TextButton(
                key: Key('retry-${item.id}'),
                onPressed: () => controller.retryAvailability(item.id),
                child: const Text('Retry'),
              ),
            ],
          ),
      ],
    );
  }
}

class _Chip extends StatelessWidget {
  const _Chip({
    super.key,
    required this.icon,
    required this.label,
    required this.fg,
    required this.bg,
  });
  final IconData icon;
  final String label;
  final Color fg;
  final Color bg;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
      decoration:
          BoxDecoration(color: bg, borderRadius: TastyRadii.fullRadius),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, size: 14, color: fg),
          const SizedBox(width: 4),
          Flexible(
            child: Text(label,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: t.labelSmall
                    ?.copyWith(color: fg, fontWeight: FontWeight.w700)),
          ),
        ],
      ),
    );
  }
}

/// Desktop/tablet table. Scrolls horizontally rather than compressing columns.
class _MenuTable extends StatelessWidget {
  const _MenuTable({required this.controller, required this.showStock});
  final OwnerController controller;
  final bool showStock;

  @override
  Widget build(BuildContext context) {
    final items = controller.items;
    return SingleChildScrollView(
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      child: SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: DataTable(
          columns: [
            const DataColumn(label: Text('Item')),
            const DataColumn(label: Text('Category')),
            const DataColumn(label: Text('Price')),
            if (showStock) const DataColumn(label: Text('Stock')),
            const DataColumn(label: Text('Availability')),
          ],
          rows: [
            for (final item in items)
              DataRow(
                selected: controller.selection.contains(item.id),
                onSelectChanged: controller.selectionMode
                    ? (_) => controller.toggleSelected(item.id)
                    : null,
                cells: [
                  DataCell(Text(item.name)),
                  DataCell(Text(item.category)),
                  DataCell(Text('\$${item.priceUsd.toStringAsFixed(2)}')),
                  if (showStock) DataCell(Text('${item.stock}')),
                  DataCell(
                    Switch(
                      key: Key('avail-desktop-${item.id}'),
                      value: item.availability == Availability.available,
                      onChanged: controller.canWrite
                          ? (v) => controller.setAvailability(
                                item.id,
                                v
                                    ? Availability.available
                                    : Availability.outUntilNextOpening,
                              )
                          : null,
                    ),
                  ),
                ],
              ),
          ],
        ),
      ),
    );
  }
}

/// Read-only aggregate for "All branches".
class _AggregateView extends StatelessWidget {
  const _AggregateView({required this.controller});
  final OwnerController controller;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final agg = controller.aggregate;
    return ListView(
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      children: [
        Wrap(
          spacing: 12,
          runSpacing: 12,
          children: [
            _Stat(label: 'Live orders', value: '${agg.liveOrders}'),
            _Stat(
                label: 'Revenue today',
                value: '\$${agg.revenue.toStringAsFixed(2)}'),
            _Stat(
                label: 'Open branches',
                value: '${agg.openBranches}/${controller.branches.length}'),
          ],
        ),
        const SizedBox(height: TastySpacing.stackLg),
        Text('Branches', style: t.titleMedium),
        const SizedBox(height: TastySpacing.stackSm),
        for (final b in controller.branches)
          Card(
            margin: const EdgeInsets.only(bottom: 8),
            child: ListTile(
              title:
                  Text(b.name, maxLines: 1, overflow: TextOverflow.ellipsis),
              subtitle: Text(
                '${b.liveOrders} live · \$${b.revenueTodayUsd.toStringAsFixed(2)} today',
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
              ),
              trailing: Text(
                b.isOpen ? 'Open' : 'Closed',
                style: t.labelMedium?.copyWith(
                  color: b.isOpen ? TastyColors.success : scheme.onSurfaceVariant,
                ),
              ),
            ),
          ),
      ],
    );
  }
}

class _Stat extends StatelessWidget {
  const _Stat({required this.label, required this.value});
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    return Container(
      constraints: const BoxConstraints(minWidth: 120),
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
              style: t.labelSmall
                  ?.copyWith(color: scheme.onSurfaceVariant)),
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
