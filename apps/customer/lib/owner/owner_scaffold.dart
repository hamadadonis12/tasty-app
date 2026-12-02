import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import 'owner_controller.dart';

/// Layout switch for the owner portal.
///
/// Deliberately NOT [kMinOperationalWidth]: that constant means "gated below
/// this width", and the owner portal is supported at every width and never
/// gated. They share a value today and must be free to diverge.
const double kOwnerDesktopBreakpoint = 900.0;

bool isOwnerDesktop(BuildContext context) =>
    MediaQuery.sizeOf(context).width >= kOwnerDesktopBreakpoint;

/// Chrome shared by every restaurant-owner screen: branch selector, offline
/// and read-only banners, unsaved-changes footer and the back-gesture guard.
class OwnerScaffold extends StatelessWidget {
  const OwnerScaffold({
    super.key,
    required this.controller,
    required this.title,
    required this.child,
    this.actions = const [],
  });

  final OwnerController controller;
  final String title;
  final Widget child;
  final List<Widget> actions;

  Future<bool> _confirmDiscard(BuildContext context) async {
    if (!controller.isDirty) return true;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('Discard unsaved changes?'),
        content: Text(
          '${controller.dirtyCount} item${controller.dirtyCount == 1 ? '' : 's'} '
          'have edits that have not been saved.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.of(ctx).pop(false),
            child: const Text('Keep editing'),
          ),
          FilledButton(
            onPressed: () => Navigator.of(ctx).pop(true),
            child: const Text('Discard'),
          ),
        ],
      ),
    );
    return ok ?? false;
  }

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: controller,
      builder: (context, _) {
        final scheme = Theme.of(context).colorScheme;
        return PopScope(
          // Backgrounding never prompts — only an explicit navigation does.
          canPop: !controller.isDirty,
          onPopInvokedWithResult: (didPop, _) async {
            if (didPop) return;
            if (await _confirmDiscard(context) && context.mounted) {
              controller.discardDrafts();
              Navigator.of(context).pop();
            }
          },
          child: Scaffold(
            backgroundColor: scheme.surface,
            appBar: AppBar(
              title: _BranchSelector(
                controller: controller,
                screenTitle: title,
                confirmDiscard: () => _confirmDiscard(context),
              ),
              titleSpacing: 8,
              actions: actions,
            ),
            body: Column(
              children: [
                if (controller.branchRestoreNotice case final notice?)
                  _Banner(
                    key: const Key('owner-branch-notice'),
                    icon: Icons.info_outline,
                    text: notice,
                    tone: _BannerTone.info,
                  ),
                if (!controller.isOnline)
                  const _Banner(
                    key: Key('owner-offline-banner'),
                    icon: Icons.cloud_off,
                    text:
                        'You are offline. Menu, price and availability changes '
                        'are disabled until you reconnect.',
                    tone: _BannerTone.warning,
                  ),
                if (controller.isAllBranches)
                  const _Banner(
                    key: Key('owner-readonly-banner'),
                    icon: Icons.lock_outline,
                    text: 'Choose a branch to make changes.',
                    tone: _BannerTone.info,
                  ),
                Expanded(child: child),
                if (controller.isDirty)
                  _UnsavedBar(controller: controller),
              ],
            ),
          ),
        );
      },
    );
  }
}

enum _BannerTone { info, warning }

class _Banner extends StatelessWidget {
  const _Banner({super.key, required this.icon, required this.text, required this.tone});
  final IconData icon;
  final String text;
  final _BannerTone tone;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    final bg = tone == _BannerTone.warning
        ? TastyColors.warningContainer
        : scheme.surfaceContainerHigh;
    final fg = tone == _BannerTone.warning
        ? TastyColors.onWarningContainer
        : scheme.onSurfaceVariant;
    return Container(
      width: double.infinity,
      color: bg,
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
      child: Row(
        children: [
          Icon(icon, size: 18, color: fg),
          const SizedBox(width: 10),
          Expanded(
            child: Text(text, style: t.bodySmall?.copyWith(color: fg)),
          ),
        ],
      ),
    );
  }
}

class _UnsavedBar extends StatefulWidget {
  const _UnsavedBar({required this.controller});
  final OwnerController controller;
  @override
  State<_UnsavedBar> createState() => _UnsavedBarState();
}

class _UnsavedBarState extends State<_UnsavedBar> {
  bool _saving = false;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final t = Theme.of(context).textTheme;
    final n = widget.controller.dirtyCount;
    return Material(
      key: const Key('owner-unsaved-bar'),
      color: scheme.surfaceContainerHighest,
      child: SafeArea(
        top: false,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 10, 16, 10),
          child: Row(
            children: [
              Expanded(
                child: Text(
                  '$n unsaved change${n == 1 ? '' : 's'}',
                  style: t.labelLarge,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              TextButton(
                onPressed: _saving ? null : widget.controller.discardDrafts,
                child: const Text('Discard'),
              ),
              const SizedBox(width: 4),
              FilledButton(
                onPressed: _saving
                    ? null
                    : () async {
                        setState(() => _saving = true);
                        await widget.controller.saveAll();
                        if (mounted) setState(() => _saving = false);
                      },
                child: _saving
                    ? const SizedBox(
                        height: 16,
                        width: 16,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : const Text('Save'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _BranchSelector extends StatelessWidget {
  const _BranchSelector({
    required this.controller,
    required this.screenTitle,
    required this.confirmDiscard,
  });

  final OwnerController controller;
  final String screenTitle;
  final Future<bool> Function() confirmDiscard;

  Future<void> _open(BuildContext context) async {
    // Switching branch discards staged edits, so ask first.
    if (controller.isDirty && !await confirmDiscard()) return;
    if (!context.mounted) return;

    final chosen = await showModalBottomSheet<String>(
      context: context,
      showDragHandle: true,
      builder: (ctx) => SafeArea(
        child: ListView(
          shrinkWrap: true,
          children: [
            for (final b in controller.branches)
              ListTile(
                onTap: () => Navigator.of(ctx).pop(b.id),
                leading: Icon(
                  controller.branchId == b.id
                      ? Icons.radio_button_checked
                      : Icons.radio_button_unchecked,
                ),
                title: Text(b.name,
                    maxLines: 1, overflow: TextOverflow.ellipsis),
                subtitle: Text(
                  '${b.liveOrders} live · ${b.isOpen ? 'Open' : 'Closed'}',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
            const Divider(),
            ListTile(
              onTap: () => Navigator.of(ctx).pop(kAllBranches),
              leading: Icon(
                controller.isAllBranches
                    ? Icons.radio_button_checked
                    : Icons.radio_button_unchecked,
              ),
              title: const Text('All branches'),
              subtitle: const Text('Read-only overview'),
            ),
          ],
        ),
      ),
    );

    if (chosen != null) {
      controller.discardDrafts();
      await controller.selectBranch(chosen);
    }
  }

  @override
  Widget build(BuildContext context) {
    final t = Theme.of(context).textTheme;
    final name = controller.isAllBranches
        ? 'All branches'
        : (controller.branch?.name ?? '—');
    return InkWell(
      key: const Key('owner-branch-selector'),
      onTap: () => _open(context),
      borderRadius: TastyRadii.mdRadius,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 4),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Flexible(
                  child: Text(name,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: t.titleMedium
                          ?.copyWith(fontWeight: FontWeight.w700)),
                ),
                const Icon(Icons.arrow_drop_down),
              ],
            ),
            Text(screenTitle,
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: t.labelSmall),
          ],
        ),
      ),
    );
  }
}
