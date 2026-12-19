import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../data/api_engagement_repository.dart';
import '../domain/models/after_order_models.dart';
import '../domain/models/order_models.dart';
import '../features/checkout/idempotency_key.dart';
import '../features/orders/order_words.dart';
import '../features/session/customer_services.dart';
import '../features/support/dispute_form.dart';
import '../features/support/my_cases_screen.dart';
import '../features/support/support_screens.dart';
import '../l10n/tr.dart';
import 'package:url_launcher/url_launcher.dart';
import 'remote_config_gate.dart';
import 'sheet_header.dart';
import '../features/catalogue/city_clock.dart';

/// What the customer can ask for on one order.
enum HelpChoice {
  cancel,
  late,
  change,
  callDriver,
  missingItems,
  wrongItems,
  quality,
  neverArrived,
  overcharged,
  refund,
  payment,
  other;

  /// The API's dispute reason for a problem reported after delivery, or
  /// null for a choice that is not a dispute.
  String? get disputeReason => switch (this) {
        HelpChoice.missingItems => 'missing_items',
        HelpChoice.wrongItems => 'wrong_items',
        HelpChoice.quality => 'quality',
        HelpChoice.neverArrived => 'not_delivered',
        HelpChoice.overcharged => 'overcharged',
        _ => null,
      };

  String get label => switch (this) {
        HelpChoice.cancel => tr('Cancel order'),
        HelpChoice.late => tr('My order is late'),
        HelpChoice.change => tr('Change something'),
        HelpChoice.callDriver => tr('Call your driver'),
        HelpChoice.missingItems => tr('Items missing'),
        HelpChoice.wrongItems => tr('Wrong items'),
        HelpChoice.quality => tr('Food quality'),
        HelpChoice.neverArrived => tr('Never arrived'),
        HelpChoice.overcharged => tr('Charged too much'),
        HelpChoice.refund => tr('Where is my refund?'),
        HelpChoice.payment => tr('A problem with payment'),
        HelpChoice.other => tr('Something else'),
      };

  IconData get icon => switch (this) {
        HelpChoice.cancel => Icons.cancel_outlined,
        HelpChoice.late => Icons.schedule,
        HelpChoice.change => Icons.edit_note,
        HelpChoice.callDriver => Icons.call_outlined,
        HelpChoice.missingItems => Icons.remove_shopping_cart_outlined,
        HelpChoice.wrongItems => Icons.swap_horiz,
        HelpChoice.quality => Icons.restaurant_outlined,
        HelpChoice.neverArrived => Icons.wrong_location_outlined,
        HelpChoice.overcharged => Icons.receipt_long_outlined,
        HelpChoice.refund => Icons.payments_outlined,
        HelpChoice.payment => Icons.account_balance_wallet_outlined,
        HelpChoice.other => Icons.chat_bubble_outline,
      };
}

/// How long after an order a problem can be reported: the API's
/// Disputes::WINDOW_DAYS.
const disputeWindow = Duration(days: 30);

/// The choices for [order], by where it is (plan S1): nothing to search
/// for, and nothing that cannot apply. "My order is late" only once the
/// promised time has passed, and never on a cancelled order (QA TL-041).
List<HelpChoice> helpChoicesFor(
  CustomerOrder order, {
  DateTime? promisedBy,
  DateTime? now,
  bool canCallDriver = false,
}) {
  final at = now ?? DateTime.now();
  final late = lateIsOffered(order, promisedBy: promisedBy, now: at);

  switch (order.status) {
    case 'cancelled':
      return const [HelpChoice.refund, HelpChoice.other];
    case 'scheduled' || 'placed':
      return [
        // Free until the restaurant accepts it (the API's can_cancel).
        if (order.canCancel != false) HelpChoice.cancel,
        if (order.canPayNow) HelpChoice.payment,
        HelpChoice.other,
      ];
    case 'accepted' || 'preparing' || 'ready':
      return [if (late) HelpChoice.late, HelpChoice.change, HelpChoice.other];
    case 'dispatched' || 'picked_up':
      return [if (canCallDriver) HelpChoice.callDriver, if (late) HelpChoice.late, HelpChoice.other];
    case 'delivered':
      final since = order.placedAt ?? order.deliveredAt;
      final open = since == null || at.difference(since) <= disputeWindow;
      return [
        if (open) ...[
          HelpChoice.missingItems,
          HelpChoice.wrongItems,
          HelpChoice.quality,
          // Nothing is brought to a customer who collected it.
          if (!order.isPickup) HelpChoice.neverArrived,
          HelpChoice.overcharged,
        ],
        HelpChoice.other,
      ];
  }
  return const [HelpChoice.other];
}

/// "Get help" on one order (plan S1), from tracking, the receipt and the
/// Orders tab: the choices that fit where the order is, each one tap from
/// doing something.
///
/// [onCancel] and [onCallDriver] let tracking use its own cancel and call;
/// elsewhere the sheet cancels on its own and offers no call. [onChanged]
/// runs after the order changed here (cancelled).
Future<void> showOrderHelpSheet(
  BuildContext context,
  CustomerOrder order, {
  DateTime? promisedBy,
  Future<void> Function()? onCancel,
  VoidCallback? onCallDriver,
  Future<void> Function()? onChanged,
}) async {
  HapticFeedback.selectionClick();
  final choices = helpChoicesFor(order, promisedBy: promisedBy, canCallDriver: onCallDriver != null);

  final choice = await showModalBottomSheet<HelpChoice>(
    context: context,
    isScrollControlled: true,
    showDragHandle: true,
    useSafeArea: true,
    builder: (_) => HelpSheet(order: order, choices: choices),
  );
  if (choice == null || !context.mounted) return;

  await runHelpChoice(context, order, choice, onCancel: onCancel, onCallDriver: onCallDriver, onChanged: onChanged);
}

/// Does what [choice] asks for [order].
Future<void> runHelpChoice(
  BuildContext context,
  CustomerOrder order,
  HelpChoice choice, {
  Future<void> Function()? onCancel,
  VoidCallback? onCallDriver,
  Future<void> Function()? onChanged,
}) async {
  final navigator = Navigator.of(context);
  void write({String? topic}) => navigator.push(
        MaterialPageRoute(builder: (_) => ContactSupportScreen(order: order, topic: topic)),
      );

  final reason = choice.disputeReason;
  if (reason != null) {
    // Without the disputes calls (a test or a demo build), a message about
    // the order still reaches support.
    if (afterOrderRepository(CustomerServices.instance.engagement) == null) {
      write(topic: 'order_wrong');
      return;
    }
    navigator.push(MaterialPageRoute(builder: (_) => DisputeFormScreen(order: order, reasonCode: reason)));
    return;
  }

  switch (choice) {
    case HelpChoice.cancel:
      if (onCancel != null) {
        await onCancel();
      } else {
        await _cancel(context, order, onChanged);
      }
    case HelpChoice.late:
      await _reportLate(context, order);
    case HelpChoice.change:
      write(topic: 'other');
    case HelpChoice.callDriver:
      onCallDriver?.call();
    case HelpChoice.refund:
      await _refund(context, order);
    case HelpChoice.payment:
      write(topic: 'payment');
    case HelpChoice.other:
    default:
      write();
  }
}

/// The sheet itself: the order it is about, then one row per choice.
class HelpSheet extends StatelessWidget {
  const HelpSheet({super.key, required this.order, required this.choices});

  final CustomerOrder order;
  final List<HelpChoice> choices;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return SingleChildScrollView(
      key: const Key('help-sheet'),
      padding: EdgeInsets.fromLTRB(0, 0, 0, TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
            child: SheetHeader(title: tr('Help with this order')),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 2, TastySpacing.marginPage, TastySpacing.stackSm),
            child: Text(
              [if ((order.restaurant ?? '').isNotEmpty) order.restaurant!, order.reference].join(' · '),
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            ),
          ),
          // Where the order is, in one sentence, before the choices (design
          // benchmark, Dec 2026, as HungerStation's assistant).
          if (helpStatusLine(order.status) case final line?)
            Padding(
              padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 0, TastySpacing.marginPage, TastySpacing.stackSm),
              child: Container(
                key: const Key('help-status-line'),
                padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                decoration: BoxDecoration(color: scheme.surfaceContainerHigh, borderRadius: TastyRadii.mdRadius),
                child: Text(line, style: text.bodyMedium?.copyWith(fontWeight: FontWeight.w600)),
              ),
            ),
          for (final choice in choices)
            ListTile(
              key: Key('help-choice-${choice.name}'),
              leading: Icon(choice.icon, color: choice == HelpChoice.cancel ? scheme.error : scheme.primary),
              title: Text(choice.label),
              subtitle: choice == HelpChoice.cancel ? Text(tr('Free until the restaurant accepts it.')) : null,
              trailing: const Icon(Icons.chevron_right),
              onTap: () => Navigator.of(context).pop(choice),
            ),
          // A person on WhatsApp, with the order number typed, when the
          // team has set a number (client config support.whatsapp).
          if (whatsappUri(RemoteConfigGate.shared?.current?.supportWhatsapp, order.reference) case final uri?)
            ListTile(
              key: const Key('help-whatsapp'),
              leading: Icon(Icons.chat_outlined, color: scheme.onSurface),
              title: Text(tr('Chat with us on WhatsApp')),
              trailing: const Icon(Icons.open_in_new, size: 18),
              onTap: () async {
                Navigator.of(context).pop();
                try {
                  await launchUrl(uri, mode: LaunchMode.externalApplication);
                } catch (_) {}
              },
            ),
        ],
      ),
    );
  }
}

/// The sentence at the top of the help sheet for where the order is, or
/// null where there is nothing useful to say.
String? helpStatusLine(String status) => switch (status) {
      'scheduled' => tr('Your order is booked for later.'),
      'placed' => tr('The restaurant has your order and will accept it soon.'),
      'accepted' || 'preparing' => tr('The restaurant is preparing your order.'),
      'ready' => tr('Your order is ready and waiting for the driver.'),
      'dispatched' || 'picked_up' => tr('Your driver is on the way.'),
      'delivered' => tr('Your order was delivered.'),
      'cancelled' => tr('This order was cancelled.'),
      _ => null,
    };

/// A WhatsApp link to [number] with "Order {reference}" typed, or null
/// when no number is set. Digits only, as wa.me wants them.
Uri? whatsappUri(String? number, String? reference) {
  final digits = (number ?? '').replaceAll(RegExp(r'[^0-9]'), '');
  if (digits.length < 8) return null;
  final message = reference == null || reference.isEmpty ? tr('Hello TastyLife') : tr('Hello TastyLife, about order {reference}:', {'reference': reference});
  return Uri.https('wa.me', '/$digits', {'text': message});
}

/// One cancel intention per order, kept for a retry (audit CA-11).
final _cancelKeys = <String, String>{};

Future<void> _cancel(BuildContext context, CustomerOrder order, Future<void> Function()? onChanged) async {
  final messenger = ScaffoldMessenger.maybeOf(context);
  final sure = await showDialog<bool>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      title: Text(tr('Cancel this order?')),
      content: Text(
        OrderWords.isMobileMoney(order.paymentMethod) && order.paidAt != null
            ? tr('The restaurant has not started on it yet. Your payment will be refunded.')
            : tr('The restaurant has not started on it yet. Nothing is charged.'),
      ),
      actions: [
        TextButton(onPressed: () => Navigator.of(dialogContext).pop(false), child: Text(tr('Keep my order'))),
        FilledButton(
          key: const Key('help-cancel-confirm'),
          onPressed: () => Navigator.of(dialogContext).pop(true),
          child: Text(tr('Cancel order')),
        ),
      ],
    ),
  );
  if (sure != true) return;

  final key = _cancelKeys[order.id] ??= newIdempotencyKey();
  final result = await CustomerServices.instance.session.ordering.cancelOrder(order.id, idempotencyKey: key);
  if (result.isSuccess) _cancelKeys.remove(order.id);
  messenger?.showSnackBar(SnackBar(content: Text(result.failureOrNull?.message ?? tr('Your order was cancelled.'))));
  if (result.isSuccess) await onChanged?.call();
}

/// One "late" report per order while the app runs: asking twice is the same
/// case, not two.
final _lateKeys = <String, String>{};

Future<void> _reportLate(BuildContext context, CustomerOrder order) async {
  final repository = afterOrderRepository(CustomerServices.instance.engagement);
  if (repository == null) {
    await Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => ContactSupportScreen(order: order, topic: 'order_late')),
    );
    return;
  }

  await showDialog<void>(
    context: context,
    builder: (_) => _LateReportDialog(order: order, repository: repository),
  );
}

/// Tells support the order is late, in one tap, and says what happens next:
/// the case's reference and when support answers by.
class _LateReportDialog extends StatefulWidget {
  const _LateReportDialog({required this.order, required this.repository});

  final CustomerOrder order;
  final AfterOrderRepository repository;

  @override
  State<_LateReportDialog> createState() => _LateReportDialogState();
}

class _LateReportDialogState extends State<_LateReportDialog> {
  OrderHelpCase? _case;
  String? _failure;
  bool _sending = true;

  @override
  void initState() {
    super.initState();
    _send();
  }

  Future<void> _send() async {
    // Already "sending" when it opens; a retry says so again.
    if (!_sending) {
      setState(() {
        _sending = true;
        _failure = null;
      });
    }
    final key = _lateKeys[widget.order.id] ??= newIdempotencyKey();
    final result = await widget.repository.helpOnOrder(widget.order.id, topic: 'order_late', idempotencyKey: key);
    if (!mounted) return;
    setState(() {
      _sending = false;
      _case = result.valueOrNull;
      _failure = result.failureOrNull?.message;
    });
    if (_case != null) HapticFeedback.mediumImpact();
  }

  /// "12:35", or "11:35 Kinshasa time" when the phone keeps another clock,
  /// so it agrees with what support sees (staging QA D15).
  static String _time(DateTime at) => CityClock.labelled(at);

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final opened = _case;

    return AlertDialog(
      key: const Key('help-late-dialog'),
      title: Text(opened != null ? tr('We are on it') : tr('My order is late')),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (_sending) ...[
            Text(tr('Telling our team that your order is late…'), style: text.bodyMedium),
            const SizedBox(height: TastySpacing.stackSm),
            const LinearProgressIndicator(),
          ] else if (opened != null) ...[
            Text(
              opened.respondBy == null
                  ? tr('Case {reference} is open. We will answer under My cases.', {'reference': opened.reference})
                  : tr('Case {reference} is open. We will answer by {time}, under My cases.', {
                      'reference': opened.reference,
                      'time': _time(opened.respondBy!),
                    }),
              key: const Key('help-late-opened'),
              style: text.bodyMedium,
            ),
          ] else
            Text(_failure ?? tr('Something went wrong. Please try again.'), key: const Key('help-late-failed'), style: text.bodyMedium),
        ],
      ),
      actions: [
        if (opened != null)
          TextButton(
            key: const Key('help-late-cases'),
            onPressed: () {
              final navigator = Navigator.of(context);
              navigator.pop();
              navigator.push(MaterialPageRoute(builder: (_) => const MyCasesScreen()));
            },
            child: Text(tr('See my cases')),
          ),
        if (_failure != null)
          TextButton(onPressed: _send, child: Text(tr('Try again'))),
        FilledButton(
          key: const Key('help-late-ok'),
          onPressed: _sending ? null : () => Navigator.of(context).pop(),
          child: Text(tr('OK')),
        ),
      ],
    );
  }
}

/// "Where is my refund?" on a cancelled order: what happens to the money,
/// in the same words as the order, and a way to write if it has not come.
Future<void> _refund(BuildContext context, CustomerOrder order) async {
  final navigator = Navigator.of(context);
  final paid = OrderWords.isMobileMoney(order.paymentMethod) && order.paidAt != null;

  final write = await showDialog<bool>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      key: const Key('help-refund-dialog'),
      title: Text(tr('Where is my refund?')),
      content: Text(
        [
          OrderWords.moneyAfterCancel(order),
          if (paid) tr('If a refund has not arrived after 7 days, send us a message.'),
        ].join('\n\n'),
      ),
      actions: [
        TextButton(
          key: const Key('help-refund-write'),
          onPressed: () => Navigator.of(dialogContext).pop(true),
          child: Text(tr('Send us a message')),
        ),
        FilledButton(onPressed: () => Navigator.of(dialogContext).pop(false), child: Text(tr('OK'))),
      ],
    ),
  );

  if (write == true) {
    await navigator.push(MaterialPageRoute(builder: (_) => ContactSupportScreen(order: order, topic: 'payment')));
  }
}
