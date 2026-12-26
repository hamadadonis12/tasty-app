import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../api/api_client.dart';
import '../../api/api_error.dart';
import '../../l10n/tr.dart';
import '../session/customer_services.dart';
import 'chat_core.dart';

/// Chat with the driver from the order (package "After ordering";
/// docs/ops/order-chat.md), beside the in-app call.
///
/// Only the order's customer and its driver, during the delivery and 30
/// minutes after; the server refuses anything else and this screen then
/// says so. Phone numbers and emails typed into a message are hidden by the
/// server before it is stored, and the screen says that too.

/// The customer's API client, as the chat needs it.
ChatTransport customerChatTransport(ApiClient client) => (method, path, {body, query}) async {
      final result = method == 'GET' ? await client.get(path, query: query) : await client.post(path, body: body);
      return result.fold(
        (json) => ChatAnswer.ok(json['data']),
        (failure) => ChatAnswer.failed(
          message: failure.message,
          status: failure.status,
          reason: failure.details['reason'] is String ? failure.details['reason'] as String : null,
          network: failure.code == ApiErrorCode.network,
        ),
      );
    };

/// Chat events from the live-update socket, passed to the conversation on
/// screen (set by [OrderChatScreen] while it is open).
class OrderChatEvents {
  OrderChatEvents._();

  /// The order whose chat is on screen, or null.
  static String? openOrderId;

  static void Function(String type, Map<String, dynamic> data)? _listener;

  /// From CustomerLiveUpdates: a chat event for one of the customer's orders.
  static void deliver(String type, Map<String, dynamic> data) {
    final orderId = data['order_id'];
    if (orderId is String && orderId == openOrderId) _listener?.call(type, data);
  }
}

/// "Message" beside the call button, with the unread count from the order's
/// tracking answer. Nothing when the chat is closed.
class ChatWithDriverButton extends StatelessWidget {
  const ChatWithDriverButton({super.key, required this.orderId, required this.unread, this.onClosed});

  final String orderId;
  final int unread;

  /// After the chat screen closes: read the order again (the badge).
  final VoidCallback? onClosed;

  @override
  Widget build(BuildContext context) {
    return IconButton.filledTonal(
      key: const Key('tracking-chat-driver'),
      tooltip: unread > 0 ? tr('Messages from your driver: {count} unread', {'count': unread}) : tr('Message your driver'),
      icon: Badge(
        key: const Key('tracking-chat-badge'),
        isLabelVisible: unread > 0,
        label: Text(unread > 9 ? '9+' : '$unread'),
        child: const Icon(Icons.chat_bubble_outline),
      ),
      onPressed: () async {
        await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OrderChatScreen(orderId: orderId)));
        onClosed?.call();
      },
    );
  }
}

class OrderChatScreen extends StatefulWidget {
  const OrderChatScreen({super.key, required this.orderId, this.controller, this.withRestaurant = false});

  final String orderId;

  /// The restaurant's messages (RestaurantChat): the customer answers them,
  /// never writes first.
  final bool withRestaurant;

  /// For tests; otherwise made from the app's API client.
  final ChatController? controller;

  @override
  State<OrderChatScreen> createState() => _OrderChatScreenState();
}

class _OrderChatScreenState extends State<OrderChatScreen> {
  ChatController? _chat;
  bool _owned = false;
  final _input = TextEditingController();
  final _scroll = ScrollController();
  int _shown = 0;

  @override
  void initState() {
    super.initState();
    var chat = widget.controller;
    final client = CustomerServices.instance.client;
    if (chat == null && client != null) {
      chat = widget.withRestaurant
          ? ChatController(transport: customerChatTransport(client), path: '/customer/orders/${widget.orderId}/restaurant-chat', canType: false)
          : ChatController(transport: customerChatTransport(client), path: '/customer/orders/${widget.orderId}/chat');
      _owned = true;
    }
    _chat = chat;
    if (chat == null) return;

    chat.addListener(_changed);
    OrderChatEvents.openOrderId = widget.orderId;
    OrderChatEvents._listener = chat.onEvent;
    unawaited(chat.open());
  }

  @override
  void dispose() {
    final chat = _chat;
    if (OrderChatEvents.openOrderId == widget.orderId) {
      OrderChatEvents.openOrderId = null;
      OrderChatEvents._listener = null;
    }
    chat?.removeListener(_changed);
    chat?.close();
    if (_owned) chat?.dispose();
    _input.dispose();
    _scroll.dispose();
    super.dispose();
  }

  void _changed() {
    if (!mounted) return;
    final count = _chat?.messages.length ?? 0;
    setState(() {});
    // A new message scrolls into view.
    if (count != _shown) {
      _shown = count;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (_scroll.hasClients) _scroll.jumpTo(_scroll.position.maxScrollExtent);
      });
    }
  }

  Future<void> _send() async {
    final chat = _chat;
    final text = _input.text;
    if (chat == null || text.trim().isEmpty) return;
    _input.clear();
    await chat.sendText(text);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final chat = _chat;

    final name = chat == null || chat.otherName.isEmpty
        ? (widget.withRestaurant ? tr('The restaurant') : tr('Your driver'))
        : chat.otherName;

    return Scaffold(
      backgroundColor: scheme.surface,
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(name),
            if (chat != null && chat.otherTyping)
              Text(tr('typing…'), key: const Key('chat-typing'), style: text.bodySmall),
          ],
        ),
      ),
      body: chat == null
          ? Center(child: Text(tr('Messages are not available right now.')))
          : Column(
              children: [
                if (chat.privacyNote != null)
                  Padding(
                    padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, TastySpacing.stackSm, TastySpacing.marginPage, 0),
                    child: Row(
                      children: [
                        Icon(Icons.lock_outline, size: 14, color: scheme.onSurfaceVariant),
                        const SizedBox(width: 6),
                        Expanded(
                          child: Text(chat.privacyNote!, key: const Key('chat-privacy-note'), style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
                        ),
                      ],
                    ),
                  ),
                Expanded(child: _messages(context, chat)),
                if (chat.closed)
                  Padding(
                    padding: const EdgeInsets.all(TastySpacing.marginPage),
                    child: Text(
                      chat.closedMessage ?? tr('Messages are possible during the delivery and up to 30 minutes after it.'),
                      key: const Key('chat-closed'),
                      textAlign: TextAlign.center,
                      style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  )
                // The restaurant has not written yet: nothing to answer.
                else if (!chat.canWrite)
                  Padding(
                    padding: const EdgeInsets.all(TastySpacing.marginPage),
                    child: Text(
                      tr('The restaurant writes first. You can answer its message here.'),
                      key: const Key('chat-restaurant-first'),
                      textAlign: TextAlign.center,
                      style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  )
                else ...[
                  if (chat.error != null)
                    Padding(
                      padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                      child: Text(chat.error!, key: const Key('chat-error'), style: text.bodySmall?.copyWith(color: scheme.error)),
                    ),
                  _quickReplies(chat),
                  _composer(context, chat),
                ],
              ],
            ),
    );
  }

  Widget _messages(BuildContext context, ChatController chat) {
    final text = Theme.of(context).textTheme;
    final scheme = Theme.of(context).colorScheme;

    if (!chat.loaded && chat.loading) return const Center(child: CircularProgressIndicator());
    if (chat.messages.isEmpty) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(TastySpacing.marginPage),
          child: Text(
            tr('Write to your driver about the delivery: where to find you, the gate, the floor.'),
            key: const Key('chat-empty'),
            textAlign: TextAlign.center,
            style: text.bodyMedium?.copyWith(color: scheme.onSurfaceVariant),
          ),
        ),
      );
    }

    return ListView.builder(
      key: const Key('chat-messages'),
      controller: _scroll,
      padding: const EdgeInsets.all(TastySpacing.marginPage),
      itemCount: chat.messages.length,
      itemBuilder: (context, i) => _Bubble(message: chat.messages[i], onRetry: () => chat.retry(chat.messages[i])),
    );
  }

  Widget _quickReplies(ChatController chat) {
    if (chat.quickReplies.isEmpty) return const SizedBox.shrink();

    return SizedBox(
      height: 48,
      child: ListView(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
        children: [
          for (final reply in chat.quickReplies)
            Padding(
              padding: const EdgeInsets.only(right: 8),
              child: ActionChip(
                key: Key('chat-quick-${reply.code}'),
                label: Text(reply.text),
                onPressed: () => chat.sendQuickReply(reply),
              ),
            ),
        ],
      ),
    );
  }

  Widget _composer(BuildContext context, ChatController chat) {
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(TastySpacing.marginPage, 4, 8, 8),
        child: Row(
          children: [
            Expanded(
              child: TextField(
                key: const Key('chat-input'),
                controller: _input,
                maxLength: 500,
                minLines: 1,
                maxLines: 4,
                textInputAction: TextInputAction.send,
                onChanged: (_) => chat.typing(),
                onSubmitted: (_) => _send(),
                decoration: InputDecoration(hintText: tr('Write a message'), counterText: ''),
              ),
            ),
            IconButton(
              key: const Key('chat-send'),
              tooltip: tr('Send'),
              icon: const Icon(Icons.send),
              onPressed: _send,
            ),
          ],
        ),
      ),
    );
  }
}

class _Bubble extends StatelessWidget {
  const _Bubble({required this.message, required this.onRetry});

  final ChatMessage message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final mine = message.mine;
    final time = MaterialLocalizations.of(context).formatTimeOfDay(TimeOfDay.fromDateTime(message.sentAt));

    final status = !mine
        ? null
        : message.failed
            ? tr('Not sent. Tap to try again.')
            : message.sending
                ? tr('Sending…')
                : message.read
                    ? tr('Read')
                    : tr('Sent');

    return Align(
      alignment: mine ? AlignmentDirectional.centerEnd : AlignmentDirectional.centerStart,
      child: GestureDetector(
        onTap: message.failed ? onRetry : null,
        child: Container(
          key: Key('chat-message-${message.clientId ?? message.id}'),
          constraints: BoxConstraints(maxWidth: MediaQuery.sizeOf(context).width * 0.78),
          margin: const EdgeInsets.symmetric(vertical: 4),
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          decoration: BoxDecoration(
            color: mine ? scheme.primaryContainer : scheme.surfaceContainerHigh,
            borderRadius: TastyRadii.cardRadius,
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              Text(message.text, style: text.bodyMedium?.copyWith(color: mine ? scheme.onPrimaryContainer : scheme.onSurface)),
              if (message.masked)
                Text(tr('A phone number or email was hidden.'), style: text.bodySmall?.copyWith(fontStyle: FontStyle.italic)),
              const SizedBox(height: 4),
              Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(time, style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant)),
                  if (status != null) ...[
                    const SizedBox(width: 6),
                    Icon(
                      message.failed
                          ? Icons.error_outline
                          : message.read
                              ? Icons.done_all
                              : Icons.done,
                      size: 14,
                      color: message.failed ? scheme.error : (message.read ? scheme.primary : scheme.onSurfaceVariant),
                      semanticLabel: status,
                    ),
                    if (message.failed) ...[
                      const SizedBox(width: 4),
                      Text(status, style: text.labelSmall?.copyWith(color: scheme.error)),
                    ],
                  ],
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}


/// The restaurant's messages on the order (owner request, Dec 2026). Shown
/// only once the restaurant has written: the customer answers, never starts.
class RestaurantMessagesCard extends StatefulWidget {
  const RestaurantMessagesCard({super.key, required this.orderId});

  final String orderId;

  /// From CustomerLiveUpdates: the restaurant wrote to one of the customer's orders.
  static void Function(Map<String, dynamic> data)? changed;

  @override
  State<RestaurantMessagesCard> createState() => _RestaurantMessagesCardState();
}

class _RestaurantMessagesCardState extends State<RestaurantMessagesCard> {
  String _name = '';
  String _last = '';
  int _unread = 0;
  bool _any = false;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    RestaurantMessagesCard.changed = (data) {
      if (data['order_id'] == widget.orderId) unawaited(_read());
    };
    unawaited(_read());
    // A slow check too, for a phone whose live connection is down.
    _timer = Timer.periodic(const Duration(seconds: 30), (_) => unawaited(_read()));
  }

  @override
  void dispose() {
    _timer?.cancel();
    RestaurantMessagesCard.changed = null;
    super.dispose();
  }

  Future<void> _read() async {
    final client = CustomerServices.instance.client;
    if (client == null) return;
    final result = await client.get('/customer/orders/${widget.orderId}/restaurant-chat');
    if (!mounted) return;
    result.fold((json) {
      final data = json['data'] is Map ? (json['data'] as Map).cast<String, dynamic>() : const <String, dynamic>{};
      final messages = (data['messages'] as List? ?? const []).whereType<Map>().toList();
      setState(() {
        _any = messages.isNotEmpty;
        _name = ((data['other'] as Map?)?['first_name'] as String?) ?? '';
        _unread = (data['unread'] as num?)?.toInt() ?? 0;
        _last = messages.isEmpty ? '' : (messages.last['text'] as String? ?? '');
      });
    }, (_) {});
  }

  @override
  Widget build(BuildContext context) {
    if (!_any) return const SizedBox.shrink();
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Padding(
      padding: const EdgeInsets.only(bottom: TastySpacing.stackSm),
      child: Material(
        key: const Key('tracking-restaurant-messages'),
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.cardRadius,
        child: InkWell(
          borderRadius: TastyRadii.cardRadius,
          onTap: () async {
            await Navigator.of(context).push(
              MaterialPageRoute<void>(builder: (_) => OrderChatScreen(orderId: widget.orderId, withRestaurant: true)),
            );
            unawaited(_read());
          },
          child: Padding(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            child: Row(
              children: [
                Badge(
                  isLabelVisible: _unread > 0,
                  label: Text(_unread > 9 ? '9+' : '$_unread'),
                  child: const Icon(Icons.storefront_outlined),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        tr('Message from {name}', {'name': _name.isEmpty ? tr('The restaurant') : _name}),
                        style: text.titleSmall,
                      ),
                      if (_last.isNotEmpty)
                        Text(_last, maxLines: 1, overflow: TextOverflow.ellipsis, style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
                    ],
                  ),
                ),
                const Icon(Icons.chevron_right),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
