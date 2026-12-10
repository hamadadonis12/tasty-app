import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../handover/failed_delivery_sheet.dart';
import '../session/driver_session.dart';

/// The Help button on the delivery sheet: the ways out that already existed,
/// gathered in one place so they can be found at any step, not only at the
/// customer's door (audit NF-102).
Future<void> showDeliveryHelpSheet(BuildContext context, DriverSession session) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    backgroundColor: TastyColors.surfaceContainerLowest,
    shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(24))),
    builder: (_) => DeliveryHelpSheet(session: session),
  );
}

class DeliveryHelpSheet extends StatefulWidget {
  const DeliveryHelpSheet({super.key, required this.session});

  final DriverSession session;

  @override
  State<DeliveryHelpSheet> createState() => _DeliveryHelpSheetState();
}

class _DeliveryHelpSheetState extends State<DeliveryHelpSheet> {
  bool _asked = false;
  bool _asking = false;

  Future<void> _ask() async {
    setState(() => _asking = true);
    // The same request as the one at the door; without a reason, operations
    // see that the driver asked from the delivery screen and call them.
    final ok = await widget.session.requestHelp();
    if (!mounted) return;
    setState(() {
      _asking = false;
      _asked = ok;
    });
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final canReportFailure = widget.session.delivery?.canReportFailure ?? false;

    return SafeArea(
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 20, DriverMetrics.pagePadding, 16),
        child: Column(
          key: const Key('help-sheet'),
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisSize: MainAxisSize.min,
          children: [
            Semantics(
              header: true,
              child: Text(l.helpTitle, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w800)),
            ),
            const SizedBox(height: 16),
            DriverPrimaryAction(
              key: const Key('help-call-operations'),
              label: l.callOperations,
              icon: Icons.call,
              large: true,
              onPressed: () => callNumber(context, supportPhone),
            ),
            const SizedBox(height: 10),
            _HelpButton(
              key: const Key('help-ask'),
              icon: Icons.support_agent,
              label: !_asked
                  ? l.askOperationsForHelp
                  : widget.session.lastActionQueued
                  ? l.pendingTitle
                  : l.helpRequested,
              onPressed: _asked || _asking ? null : _ask,
            ),
            // Nobody to hand it to (audit G-131): only when the server says
            // it can be reported.
            if (canReportFailure) ...[
              const SizedBox(height: 10),
              _HelpButton(
                key: const Key('help-cannot-deliver'),
                icon: Icons.report_problem_outlined,
                label: l.cannotDeliver,
                onPressed: () async {
                  final navigator = Navigator.of(context);
                  final reported = await showFailedDeliverySheet(context, widget.session);
                  if (reported == true && mounted) navigator.pop();
                },
              ),
            ],
            const SizedBox(height: 4),
            DriverSecondaryAction(label: l.notNow, onPressed: () => Navigator.of(context).pop()),
          ],
        ),
      ),
    );
  }
}

class _HelpButton extends StatelessWidget {
  const _HelpButton({super.key, required this.icon, required this.label, required this.onPressed});

  final IconData icon;
  final String label;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) {
    return ConstrainedBox(
      constraints: const BoxConstraints(minHeight: DriverMetrics.largeTouchTarget),
      child: OutlinedButton.icon(
        onPressed: onPressed,
        style: OutlinedButton.styleFrom(
          foregroundColor: TastyColors.brandInk,
          side: const BorderSide(color: TastyColors.brandInk, width: 1.5),
          shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
          textStyle: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
        ),
        icon: Icon(icon),
        label: Text(label, textAlign: TextAlign.center),
      ),
    );
  }
}
