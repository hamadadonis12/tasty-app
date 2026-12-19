import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../domain/models/engagement_models.dart';
import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../auth/auth_gate.dart';
import '../auth/sign_in_invitation.dart';
import '../checkout/idempotency_key.dart';
import '../session/customer_services.dart';

/// Writing to support and reading the answers, inside the app (TL-011).
///
/// "Contact us" opens a short form: what it is about, which order (or none)
/// and what happened. The customer gets a reference they can come back to
/// under "My requests", where support's replies appear.

/// The words for a request's subject.
String supportTopicLabel(String topic) => switch (topic) {
      'order_late' => tr('My order is late'),
      'order_wrong' => tr('Something is wrong with my order'),
      'payment' => tr('A problem with payment'),
      'account' => tr('My account'),
      _ => tr('Something else'),
    };

/// Where a request is, in words.
String supportStatusLabel(String status) => switch (status) {
      'acknowledged' => tr('Support is on it'),
      'resolved' => tr('Closed'),
      _ => tr('Sent'),
    };

/// Whether "My order is late" makes sense for this order yet: only while it
/// is on its way and once the time it was promised for has passed (or an
/// hour after it was placed when no time was given). Never one minute after
/// ordering, and never for a finished order.
bool lateIsOffered(CustomerOrder? order, {DateTime? promisedBy, DateTime? now}) {
  // A cancelled or delivered order is never "late" (QA TL-041), whatever a
  // list read a moment ago said about it being on its way.
  if (order == null || !order.isActive || order.status == 'cancelled' || order.status == 'delivered') return false;
  final at = now ?? DateTime.now();
  if (promisedBy != null) return at.isAfter(promisedBy);
  final placed = order.placedAt;
  return placed != null && at.difference(placed) >= const Duration(hours: 1);
}

/// "Contact us": a message to support about an order, or about anything.
class ContactSupportScreen extends StatefulWidget {
  const ContactSupportScreen({super.key, this.order, this.topic});

  /// The order the customer came from, chosen already.
  final CustomerOrder? order;

  /// A subject chosen already.
  final String? topic;

  @override
  State<ContactSupportScreen> createState() => _ContactSupportScreenState();
}

class _ContactSupportScreenState extends State<ContactSupportScreen> {
  final _message = TextEditingController();
  late String? _orderId = widget.order?.id;
  late String? _topic = widget.topic;
  DateTime? _promisedBy;
  bool _sending = false;
  String? _messageError;
  String? _topicError;
  String? _failure;

  /// One key per message the customer means to send: a second tap, or a
  /// retry after a lost answer, is the same request.
  String _key = newIdempotencyKey();

  @override
  void initState() {
    super.initState();
    final orders = CustomerServices.instance.orders;
    if (CustomerServices.instance.session.isAuthenticated && orders.orders.isEmpty && !orders.isLoading) {
      unawaited(orders.load());
    }
    _readPromise();
  }

  @override
  void dispose() {
    _message.dispose();
    super.dispose();
  }

  List<CustomerOrder> get _orders {
    final all = CustomerServices.instance.orders.orders.take(10).toList();
    final given = widget.order;
    if (given != null && !all.any((o) => o.id == given.id)) all.insert(0, given);
    return all;
  }

  CustomerOrder? get _order {
    for (final o in _orders) {
      if (o.id == _orderId) return o;
    }
    return null;
  }

  /// When the chosen order was promised for, from its tracking.
  Future<void> _readPromise() async {
    final order = _order;
    _promisedBy = null;
    if (order == null || !order.isActive) return;
    final result = await CustomerServices.instance.session.ordering.tracking(order.id);
    final tracking = result.valueOrNull;
    if (!mounted || _orderId != order.id || tracking == null) return;
    setState(() => _promisedBy = tracking.dropoffEtaAt ?? tracking.pickupEtaAt);
  }

  List<String> get _topics => [
        if (_orderId != null && lateIsOffered(_order, promisedBy: _promisedBy)) 'order_late',
        if (_orderId != null) 'order_wrong',
        'payment',
        if (_orderId == null) 'account',
        'other',
      ];

  Future<void> _send() async {
    final engagement = CustomerServices.instance.engagement;
    final topic = _topic;
    final text = _message.text.trim();

    // Every missing part is shown at once, under its own field.
    setState(() {
      _topicError = topic == null || !_topics.contains(topic) ? tr('Choose what it is about.') : null;
      _messageError = text.length < 3 ? tr('Tell us what happened.') : null;
      _failure = null;
    });
    if (_topicError != null || _messageError != null || engagement == null || _sending) {
      if (engagement == null) setState(() => _failure = tr('Something went wrong. Please try again.'));
      return;
    }

    setState(() => _sending = true);
    final result = await engagement.contactSupport(
      topic: topic!,
      message: text,
      orderId: _orderId,
      idempotencyKey: _key,
    );
    if (!mounted) return;
    setState(() => _sending = false);

    result.fold(
      (request) {
        _key = newIdempotencyKey();
        HapticFeedback.mediumImpact();
        Navigator.of(context).pushReplacement(
          MaterialPageRoute(builder: (_) => SupportRequestScreen(id: request.id, initial: request, justSent: true)),
        );
      },
      (failure) => setState(() {
        _messageError = failure.firstErrorFor('message');
        _failure = _messageError == null ? failure.message : null;
      }),
    );
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    return Scaffold(
      appBar: AppBar(title: Text(tr('Send us a message'))),
      body: ListenableBuilder(
        listenable: Listenable.merge([CustomerServices.instance.session, CustomerServices.instance.orders]),
        builder: (context, _) {
          if (!CustomerServices.instance.session.isAuthenticated) {
            return ListView(
              padding: const EdgeInsets.all(TastySpacing.marginPage),
              children: [
                SignInInvitation(
                  key: const Key('support-guest'),
                  icon: Icons.support_agent,
                  headline: tr('Sign in to write to us'),
                  detail: tr('Your messages and our answers are kept with your account. You can also call or email us.'),
                  onSignIn: () => showAuthGate(context),
                ),
              ],
            );
          }

          return ListView(
            padding: EdgeInsets.fromLTRB(
              TastySpacing.marginPage,
              TastySpacing.marginPage,
              TastySpacing.marginPage,
              TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
            ),
            children: [
              Text(tr('Which order is it about?'), style: text.titleSmall),
              const SizedBox(height: TastySpacing.stackSm),
              DropdownButtonFormField<String?>(
                key: const Key('support-order'),
                initialValue: _orderId,
                isExpanded: true,
                decoration: const InputDecoration(border: OutlineInputBorder()),
                items: [
                  DropdownMenuItem<String?>(value: null, child: Text(tr('Not about an order'))),
                  for (final o in _orders)
                    DropdownMenuItem<String?>(
                      value: o.id,
                      child: Text(
                        '${o.restaurant ?? tr('Your order')} · ${o.reference}',
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                ],
                onChanged: (id) {
                  setState(() {
                    _orderId = id;
                    if (_topic != null && !_topics.contains(_topic)) _topic = null;
                  });
                  _readPromise();
                },
              ),
              const SizedBox(height: TastySpacing.stackLg),
              Text(tr('What is it about?'), style: text.titleSmall),
              const SizedBox(height: TastySpacing.stackSm),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  for (final t in _topics)
                    ChoiceChip(
                      key: Key('support-topic-$t'),
                      label: Text(supportTopicLabel(t)),
                      selected: _topic == t,
                      onSelected: (_) => setState(() {
                        _topic = t;
                        _topicError = null;
                      }),
                    ),
                ],
              ),
              if (_topicError != null) ...[
                const SizedBox(height: 4),
                Text(_topicError!, key: const Key('support-topic-error'), style: text.bodySmall?.copyWith(color: scheme.error)),
              ],
              const SizedBox(height: TastySpacing.stackLg),
              TextField(
                key: const Key('support-message'),
                controller: _message,
                minLines: 4,
                maxLines: 8,
                maxLength: 1000,
                textCapitalization: TextCapitalization.sentences,
                onChanged: (_) {
                  if (_messageError != null) setState(() => _messageError = null);
                },
                decoration: InputDecoration(
                  labelText: tr('What happened?'),
                  hintText: tr('For example: the drink was missing.'),
                  alignLabelWithHint: true,
                  border: const OutlineInputBorder(),
                  errorText: _messageError,
                ),
              ),
              if (_failure != null) ...[
                Text(_failure!, key: const Key('support-failure'), style: text.bodySmall?.copyWith(color: scheme.error)),
                const SizedBox(height: TastySpacing.stackSm),
              ],
              const SizedBox(height: TastySpacing.stackSm),
              FilledButton.icon(
                key: const Key('support-send'),
                onPressed: _sending ? null : _send,
                icon: _sending
                    ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                    : const Icon(Icons.send),
                label: Text(tr('Send')),
                style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
              ),
              const SizedBox(height: TastySpacing.stackSm),
              Text(
                tr('You get a reference straight away. Our answer appears under My requests and as a notification.'),
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ],
          );
        },
      ),
    );
  }
}

/// "My requests": everything the customer has sent to support.
class SupportRequestsScreen extends StatefulWidget {
  const SupportRequestsScreen({super.key});

  @override
  State<SupportRequestsScreen> createState() => _SupportRequestsScreenState();
}

class _SupportRequestsScreenState extends State<SupportRequestsScreen> {
  List<SupportRequest>? _requests;
  String? _failure;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null || !CustomerServices.instance.session.isAuthenticated) return;
    final result = await engagement.supportRequests();
    if (!mounted) return;
    setState(() {
      _requests = result.valueOrNull;
      _failure = result.failureOrNull?.message;
    });
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final requests = _requests;

    Widget body;
    if (!CustomerServices.instance.session.isAuthenticated) {
      body = ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          SignInInvitation(
            icon: Icons.support_agent,
            headline: tr('Sign in to see your requests'),
            detail: tr('Your messages and our answers are kept with your account.'),
            onSignIn: () async {
              if (await showAuthGate(context)) await _load();
            },
          ),
        ],
      );
    } else if (_failure != null && requests == null) {
      body = ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text(_failure!, textAlign: TextAlign.center),
          const SizedBox(height: TastySpacing.stackMd),
          Center(child: FilledButton(onPressed: _load, child: Text(tr('Try again')))),
        ],
      );
    } else if (requests == null) {
      body = const Center(child: CircularProgressIndicator());
    } else if (requests.isEmpty) {
      body = ListView(
        padding: const EdgeInsets.all(TastySpacing.marginPage),
        children: [
          Text(tr('No requests yet'), key: const Key('support-requests-empty'), style: text.titleMedium, textAlign: TextAlign.center),
          const SizedBox(height: TastySpacing.stackSm),
          Text(
            tr('When you write to us, your request and our answers appear here.'),
            style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
            textAlign: TextAlign.center,
          ),
        ],
      );
    } else {
      body = RefreshIndicator(
        onRefresh: _load,
        child: ListView.separated(
          padding: const EdgeInsets.all(TastySpacing.marginPage),
          itemCount: requests.length,
          separatorBuilder: (_, _) => const SizedBox(height: TastySpacing.stackSm),
          itemBuilder: (context, i) {
            final r = requests[i];
            return Material(
              color: scheme.surfaceContainerLowest,
              borderRadius: TastyRadii.cardRadius,
              child: ListTile(
                key: Key('support-request-${r.id}'),
                shape: RoundedRectangleBorder(borderRadius: TastyRadii.cardRadius),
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
                  await _load();
                },
              ),
            );
          },
        ),
      );
    }

    return Scaffold(
      appBar: AppBar(title: Text(tr('My requests'))),
      body: body,
      floatingActionButton: CustomerServices.instance.session.isAuthenticated
          ? FloatingActionButton.extended(
              key: const Key('support-new-request'),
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

/// One request: its reference, the conversation, and a box to write again.
class SupportRequestScreen extends StatefulWidget {
  const SupportRequestScreen({super.key, required this.id, this.initial, this.justSent = false});

  final String id;
  final SupportRequest? initial;

  /// Opened straight after sending: the reference is said up front.
  final bool justSent;

  @override
  State<SupportRequestScreen> createState() => _SupportRequestScreenState();
}

class _SupportRequestScreenState extends State<SupportRequestScreen> {
  late SupportRequest? _request = widget.initial;
  final _reply = TextEditingController();
  bool _sending = false;
  String? _error;
  String _key = newIdempotencyKey();

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _reply.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final engagement = CustomerServices.instance.engagement;
    if (engagement == null) return;
    final result = await engagement.supportRequest(widget.id);
    final request = result.valueOrNull;
    if (!mounted || request == null) return;
    setState(() => _request = request);
  }

  Future<void> _send() async {
    final engagement = CustomerServices.instance.engagement;
    final message = _reply.text.trim();
    if (message.isEmpty) {
      setState(() => _error = tr('Write your message first.'));
      return;
    }
    if (engagement == null || _sending) return;
    setState(() {
      _sending = true;
      _error = null;
    });
    final result = await engagement.addToSupportRequest(widget.id, message: message, idempotencyKey: _key);
    if (!mounted) return;
    setState(() => _sending = false);
    result.fold(
      (request) => setState(() {
        _key = newIdempotencyKey();
        _reply.clear();
        _request = request;
      }),
      (failure) => setState(() => _error = failure.firstErrorFor('message') ?? failure.message),
    );
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final request = _request;

    return Scaffold(
      appBar: AppBar(title: Text(request?.reference ?? tr('Your request'))),
      body: request == null
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: EdgeInsets.fromLTRB(
                TastySpacing.marginPage,
                TastySpacing.marginPage,
                TastySpacing.marginPage,
                TastySpacing.marginPage + MediaQuery.paddingOf(context).bottom,
              ),
              children: [
                if (widget.justSent)
                  Container(
                    key: const Key('support-sent'),
                    padding: const EdgeInsets.all(TastySpacing.stackMd),
                    margin: const EdgeInsets.only(bottom: TastySpacing.stackMd),
                    decoration: BoxDecoration(color: scheme.primaryContainer, borderRadius: TastyRadii.cardRadius),
                    child: Text(
                      tr('Sent. Your reference is {reference}. We will answer here and send you a notification.', {
                        'reference': request.reference,
                      }),
                      style: text.bodyMedium?.copyWith(color: scheme.onPrimaryContainer),
                    ),
                  ),
                Text(supportTopicLabel(request.topic), style: text.titleMedium),
                const SizedBox(height: 4),
                SelectableText(
                  [
                    request.reference,
                    if (request.orderReference != null)
                      tr('Order {reference}', {'reference': request.orderReference}),
                    if (request.restaurant != null) request.restaurant!,
                    supportStatusLabel(request.status),
                  ].join(' · '),
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                ),
                const SizedBox(height: TastySpacing.stackLg),
                for (final m in request.messages) _Bubble(message: m),
                if (request.messages.every((m) => !m.fromSupport))
                  Padding(
                    padding: const EdgeInsets.only(top: TastySpacing.stackSm),
                    child: Text(
                      tr('No answer yet. Our team will reply here.'),
                      style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  ),
                const SizedBox(height: TastySpacing.stackLg),
                if (request.isClosed)
                  Text(
                    tr('This request is closed. Send a new message if you still need help.'),
                    key: const Key('support-closed'),
                    style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  )
                else ...[
                  TextField(
                    key: const Key('support-reply'),
                    controller: _reply,
                    minLines: 2,
                    maxLines: 6,
                    maxLength: 1000,
                    textCapitalization: TextCapitalization.sentences,
                    decoration: InputDecoration(
                      labelText: tr('Add a message'),
                      border: const OutlineInputBorder(),
                      errorText: _error,
                    ),
                  ),
                  FilledButton.icon(
                    key: const Key('support-reply-send'),
                    onPressed: _sending ? null : _send,
                    icon: const Icon(Icons.send),
                    label: Text(tr('Send')),
                  ),
                ],
              ],
            ),
    );
  }
}

class _Bubble extends StatelessWidget {
  const _Bubble({required this.message});

  final SupportMessage message;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;
    final support = message.fromSupport;
    final at = message.at;

    return Align(
      alignment: support ? AlignmentDirectional.centerStart : AlignmentDirectional.centerEnd,
      child: Container(
        margin: const EdgeInsets.only(bottom: TastySpacing.stackSm),
        padding: const EdgeInsets.all(TastySpacing.stackMd),
        constraints: const BoxConstraints(maxWidth: 320),
        decoration: BoxDecoration(
          color: support ? scheme.surfaceContainerHigh : scheme.primaryContainer,
          borderRadius: TastyRadii.cardRadius,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              support ? tr('TastyLife support') : tr('You'),
              style: text.labelSmall?.copyWith(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 2),
            SelectableText(
              message.body,
              style: text.bodyMedium?.copyWith(color: support ? scheme.onSurface : scheme.onPrimaryContainer),
            ),
            if (at != null)
              Text(
                '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')} '
                '${at.hour.toString().padLeft(2, '0')}:${at.minute.toString().padLeft(2, '0')}',
                style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
          ],
        ),
      ),
    );
  }
}
