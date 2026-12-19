import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../data/api_engagement_repository.dart';
import '../../domain/models/after_order_models.dart';
import '../../domain/models/engagement_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../session/customer_services.dart';
import 'dispute_form.dart';
import 'refund_words.dart';
import 'support_screens.dart';

/// Where a reported problem is, in words.
String disputeStatusLabel(String status) => switch (status) {
      'investigating' => tr('Being looked at'),
      'resolved' => tr('Resolved'),
      'rejected' => tr('Closed'),
      _ => tr('Received'),
    };

/// How a reported problem ended, in words; null while it is still open.
/// With money agreed back, how much, how it reaches them and by when (QA D8).
String? disputeResolutionLabel(OrderDispute dispute) {
  final refund = dispute.refund;
  if (refund != null) return disputeRefundSentence(refund);

  return switch (dispute.resolutionCode) {
    'refund_customer' => tr('A refund was agreed.'),
    'credit_customer_points' => tr('Points were added to your account.'),
    'no_action' || 'credit_restaurant' => tr('Closed with no refund.'),
    _ => dispute.status == 'rejected' ? tr('Closed with no refund.') : null,
  };
}

String _date(DateTime at) => '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')}';

/// "My cases" (plan S3, A3): every problem reported on an order and every
/// message sent to support, newest first, each with its reference, the order,
/// where it is and how it ended. One place to come back to, so a case is
/// never lost when a chat closes.
class MyCasesScreen extends StatefulWidget {
  const MyCasesScreen({super.key});

  @override
  State<MyCasesScreen> createState() => _MyCasesScreenState();
}

class _MyCasesScreenState extends State<MyCasesScreen> {
  List<OrderDispute>? _disputes;
  List<SupportRequest>? _requests;
  bool _loading = true;
  bool _partly = false;
  String? _failure;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null || !CustomerServices.instance.session.isAuthenticated) {
      setState(() => _loading = false);
      return;
    }
    setState(() => _loading = true);

    // Both asked at once.
    final reports = afterOrderRepository(engagement);
    final asking = reports?.disputes();
    final requests = await engagement.supportRequests();
    final disputes = asking == null ? null : await asking;
    if (!mounted) return;

    final disputeList = disputes?.valueOrNull;
    final requestList = requests.valueOrNull;

    setState(() {
      _loading = false;
      _disputes = disputeList ?? (reports == null ? const [] : _disputes);
      _requests = requestList ?? _requests;
      // Both failed: say so. One failed: show the other, and say some are
      // missing rather than pretending there are none.
      final failures = [
        if (disputes != null && disputeList == null) disputes.failureOrNull?.message,
        if (requestList == null) requests.failureOrNull?.message,
      ];
      _partly = failures.isNotEmpty && (disputeList != null || requestList != null);
      _failure = failures.isEmpty ? null : (failures.whereType<String>().firstOrNull ?? tr('Something went wrong. Please try again.'));
    });
  }

  /// Reports and messages together, newest first.
  List<Widget> _rows(BuildContext context) {
    final entries = <(DateTime?, Widget)>[
      for (final d in _disputes ?? const <OrderDispute>[]) (d.createdAt, _DisputeRow(dispute: d, onClosed: _load)),
      for (final r in _requests ?? const <SupportRequest>[]) (r.openedAt, _RequestRow(request: r, onClosed: _load)),
    ];
    entries.sort((a, b) {
      final x = a.$1;
      final y = b.$1;
      if (x == null && y == null) return 0;
      if (x == null) return 1;
      if (y == null) return -1;
      return y.compareTo(x);
    });
    return [for (final e in entries) e.$2];
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final signedIn = CustomerServices.instance.session.isAuthenticated;

    Widget body;
    if (!signedIn) {
      body = ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          SignInInvitation(
            key: const Key('cases-guest'),
            icon: Icons.support_agent,
            headline: tr('Sign in to see your cases'),
            detail: tr('Your reports, your messages and our answers are kept with your account.'),
            onSignIn: () async {
              if (await showAuthGate(context)) await _load();
            },
          ),
        ],
      );
    } else if (_loading && _disputes == null && _requests == null) {
      body = const Center(child: CircularProgressIndicator());
    } else if (_failure != null && !_partly) {
      body = ListView(
        key: const Key('cases-failed'),
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text(_failure!, textAlign: TextAlign.center, style: text.bodyLarge),
          const SizedBox(height: TastySpacing.stackMd),
          Center(child: FilledButton(onPressed: _load, child: Text(tr('Try again')))),
        ],
      );
    } else {
      final rows = _rows(context);
      body = RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.marginPage, TastySpacing.marginPage, 96),
          children: [
            if (_partly)
              Padding(
                padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
                child: Text(
                  tr('Some of your cases could not be loaded. Pull down to try again.'),
                  key: const Key('cases-partly'),
                  style: text.bodySmall?.copyWith(color: scheme.error),
                ),
              ),
            if (rows.isEmpty) ...[
              Text(tr('No cases yet'), key: const Key('cases-empty'), style: text.titleMedium, textAlign: TextAlign.center),
              const SizedBox(height: TastySpacing.stackSm),
              Text(
                tr('When you report a problem with an order or write to us, it appears here with our answer.'),
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                textAlign: TextAlign.center,
              ),
            ] else
              for (final row in rows) Padding(padding: const EdgeInsets.only(bottom: TastySpacing.stackSm), child: row),
          ],
        ),
      );
    }

    return Scaffold(
      appBar: AppBar(title: Text(tr('My cases'))),
      body: body,
      floatingActionButton: signedIn
          ? FloatingActionButton.extended(
              key: const Key('cases-new-message'),
              onPressed: () async {
                await Navigator.of(context).push(MaterialPageRoute(builder: (_) => const ContactSupportScreen()));
                await _load();
              },
              icon: const Icon(Icons.edit_outlined),
              label: Text(tr('New message')),
            )
          : null,
    );
  }
}

class _DisputeRow extends StatelessWidget {
  const _DisputeRow({required this.dispute, required this.onClosed});

  final OrderDispute dispute;
  final Future<void> Function() onClosed;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final resolution = disputeResolutionLabel(dispute);
    final at = dispute.createdAt;

    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: ListTile(
        key: Key('case-dispute-${dispute.id}'),
        shape: RoundedRectangleBorder(borderRadius: TastyRadii.cardRadius),
        leading: Icon(Icons.report_outlined, color: scheme.onSurface),
        title: Text(disputeReasonLabel(dispute.reasonCode, fallback: dispute.reason)),
        subtitle: Text([
          [
            if (dispute.orderReference != null) tr('Order {reference}', {'reference': dispute.orderReference}),
            disputeStatusLabel(dispute.status),
            if (at != null) _date(at),
          ].join(' · '),
          ?resolution,
        ].join('\n')),
        trailing: const Icon(Icons.chevron_right),
        onTap: () async {
          await Navigator.of(context).push(MaterialPageRoute(builder: (_) => DisputeDetailScreen(dispute: dispute)));
          await onClosed();
        },
      ),
    );
  }
}

class _RequestRow extends StatelessWidget {
  const _RequestRow({required this.request, required this.onClosed});

  final SupportRequest request;
  final Future<void> Function() onClosed;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final r = request;

    return Material(
      color: scheme.surfaceContainerLowest,
      borderRadius: TastyRadii.cardRadius,
      child: ListTile(
        key: Key('case-request-${r.id}'),
        shape: RoundedRectangleBorder(borderRadius: TastyRadii.cardRadius),
        leading: Icon(Icons.forum_outlined, color: scheme.onSurface),
        title: Text(supportTopicLabel(r.topic)),
        subtitle: Text([
          r.reference,
          if (r.orderReference != null) tr('Order {reference}', {'reference': r.orderReference}),
          supportStatusLabel(r.status),
          if (r.replies > 0) r.replies == 1 ? tr('1 reply') : tr('{count} replies', {'count': r.replies}),
        ].join(' · ')),
        trailing: const Icon(Icons.chevron_right),
        onTap: () async {
          await Navigator.of(context).push(
            MaterialPageRoute(builder: (_) => SupportRequestScreen(id: r.id, initial: r)),
          );
          await onClosed();
        },
      ),
    );
  }
}

/// One reported problem: what it was about, where it is, and how it ended.
class DisputeDetailScreen extends StatelessWidget {
  const DisputeDetailScreen({super.key, required this.dispute});

  final OrderDispute dispute;

  /// The order it is about, when the list has it, so a message to support
  /// comes with the order chosen.
  CustomerOrder? get _order {
    for (final o in CustomerServices.instance.orders.orders) {
      if (o.reference == dispute.orderReference) return o;
    }
    return null;
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final resolution = disputeResolutionLabel(dispute);
    final at = dispute.createdAt;

    final explanation = switch (dispute.status) {
      'investigating' => tr('Our team is looking into it.'),
      'resolved' || 'rejected' => resolution ?? tr('This report is closed.'),
      _ => tr('We have your report. Our team will look into it.'),
    };

    return Scaffold(
      appBar: AppBar(title: Text(tr('Your report'))),
      body: ListView(
        key: const Key('dispute-detail'),
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text(disputeReasonLabel(dispute.reasonCode, fallback: dispute.reason), style: text.titleLarge),
          const SizedBox(height: 4),
          Text(
            [
              if (dispute.orderReference != null) tr('Order {reference}', {'reference': dispute.orderReference}),
              if (at != null) tr('Sent {date}', {'date': _date(at)}),
            ].join(' · '),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
          ),
          const SizedBox(height: TastySpacing.stackLg),
          Container(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            decoration: BoxDecoration(
              color: dispute.isClosed ? scheme.surfaceContainerLow : scheme.primaryContainer,
              borderRadius: TastyRadii.cardRadius,
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(disputeStatusLabel(dispute.status), key: const Key('dispute-detail-status'), style: text.titleMedium),
                const SizedBox(height: 4),
                Text(explanation, key: const Key('dispute-detail-explanation'), style: text.bodyMedium),
              ],
            ),
          ),
          const SizedBox(height: TastySpacing.stackLg),
          OutlinedButton.icon(
            key: const Key('dispute-detail-write'),
            icon: const Icon(Icons.chat_bubble_outline),
            label: Text(tr('Send us a message about it')),
            style: OutlinedButton.styleFrom(minimumSize: const Size.fromHeight(48)),
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute(builder: (_) => ContactSupportScreen(order: _order)),
            ),
          ),
        ],
      ),
    );
  }
}
