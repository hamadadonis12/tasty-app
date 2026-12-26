import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../core/api_error.dart';
import '../../data/api_client.dart';
import '../../l10n/app_localizations.dart';
import '../session/driver_session.dart';
import 'chat_core.dart';

/// Messages with the customer, from the delivery (package "After ordering";
/// docs/ops/order-chat.md), beside the in-app call.
///
/// Only the driver carrying the order and its customer, during the delivery
/// and 30 minutes after; the server refuses anything else and this screen
/// says so. Phone numbers and emails typed into a message are hidden by the
/// server; quick replies are one tap for a driver on a motorbike.

/// The driver's API client, as the chat needs it.
ChatTransport driverChatTransport(ApiClient client) => (method, path, {body, query}) async {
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

class DeliveryChatScreen extends StatefulWidget {
  const DeliveryChatScreen({super.key, required this.deliveryId, this.controller, this.withRestaurant = false});

  final String deliveryId;

  /// The restaurant's thread (RestaurantChat) instead of the customer's.
  final bool withRestaurant;

  /// For tests; otherwise made from [transport].
  final ChatController? controller;

  /// Set once in main.dart from the app's API client; null in tests.
  static ChatTransport? transport;

  @override
  State<DeliveryChatScreen> createState() => _DeliveryChatScreenState();
}

class _DeliveryChatScreenState extends State<DeliveryChatScreen> {
  ChatController? _chat;
  bool _owned = false;
  final _input = TextEditingController();
  final _scroll = ScrollController();
  int _shown = 0;

  @override
  void initState() {
    super.initState();
    var chat = widget.controller;
    final transport = DeliveryChatScreen.transport;
    if (chat == null && transport != null) {
      chat = widget.withRestaurant
          ? ChatController(transport: transport, path: '/driver/delivery/${widget.deliveryId}/restaurant-chat', canType: false)
          : ChatController(transport: transport, path: '/driver/delivery/${widget.deliveryId}/chat');
      _owned = true;
    }
    _chat = chat;
    if (chat == null) return;
    // Not reassigned from here, so the closure below can rely on it.
    final active = chat;

    active.addListener(_changed);
    DriverSession.onChatEvent = (type, data) {
      final id = data['delivery_id'];
      if (id == null || id == widget.deliveryId) active.onEvent(type, data);
    };
    unawaited(active.open());
  }

  @override
  void dispose() {
    DriverSession.onChatEvent = null;
    _chat?.removeListener(_changed);
    _chat?.close();
    if (_owned) _chat?.dispose();
    _input.dispose();
    _scroll.dispose();
    super.dispose();
  }

  void _changed() {
    if (!mounted) return;
    final count = _chat?.messages.length ?? 0;
    setState(() {});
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
    final l = AppLocalizations.of(context);
    final chat = _chat;
    final name = chat == null || chat.otherName.isEmpty
        ? (widget.withRestaurant ? l.chatTheRestaurant : l.chatTheCustomer)
        : chat.otherName;

    return Scaffold(
      backgroundColor: TastyColors.surface,
      appBar: AppBar(
        title: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(name),
            if (chat != null && chat.otherTyping)
              Text(l.chatTyping, key: const Key('chat-typing'), style: const TextStyle(fontSize: 12)),
          ],
        ),
      ),
      body: chat == null
          ? Center(child: Text(l.chatUnavailable))
          : Column(
              children: [
                if (chat.privacyNote != null)
                  Padding(
                    padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
                    child: Row(
                      children: [
                        const Icon(Icons.lock_outline, size: 14, color: TastyColors.onSurfaceVariant),
                        const SizedBox(width: 6),
                        Expanded(
                          child: Text(chat.privacyNote!,
                              key: const Key('chat-privacy-note'),
                              style: const TextStyle(fontSize: 12, color: TastyColors.onSurfaceVariant)),
                        ),
                      ],
                    ),
                  ),
                Expanded(child: _messages(context, chat)),
                if (chat.closed)
                  Padding(
                    padding: const EdgeInsets.all(16),
                    child: Text(
                      chat.closedMessage ?? l.chatClosed,
                      key: const Key('chat-closed'),
                      textAlign: TextAlign.center,
                    ),
                  )
                else ...[
                  if (chat.error != null)
                    Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 16),
                      child: Text(chat.error!, key: const Key('chat-error'), style: const TextStyle(color: TastyColors.error)),
                    ),
                  _quickReplies(chat),
                  _composer(context, chat),
                ],
              ],
            ),
    );
  }

  Widget _messages(BuildContext context, ChatController chat) {
    final l = AppLocalizations.of(context);
    if (!chat.loaded && chat.loading) return const Center(child: CircularProgressIndicator());
    if (chat.messages.isEmpty) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Text(l.chatEmpty, key: const Key('chat-empty'), textAlign: TextAlign.center),
        ),
      );
    }

    return ListView.builder(
      key: const Key('chat-messages'),
      controller: _scroll,
      padding: const EdgeInsets.all(16),
      itemCount: chat.messages.length,
      itemBuilder: (context, i) => _Bubble(message: chat.messages[i], onRetry: () => chat.retry(chat.messages[i])),
    );
  }

  /// Big, one-tap messages: the driver is often on a motorbike.
  Widget _quickReplies(ChatController chat) {
    if (chat.quickReplies.isEmpty) return const SizedBox.shrink();

    return SizedBox(
      height: 56,
      child: ListView(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
        children: [
          for (final reply in chat.quickReplies)
            Padding(
              padding: const EdgeInsets.only(right: 8),
              child: ActionChip(
                key: Key('chat-quick-${reply.code}'),
                label: Text(reply.text, style: const TextStyle(fontWeight: FontWeight.w700)),
                onPressed: () => chat.sendQuickReply(reply),
              ),
            ),
        ],
      ),
    );
  }

  Widget _composer(BuildContext context, ChatController chat) {
    final l = AppLocalizations.of(context);
    return SafeArea(
      top: false,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 4, 8, 8),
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
                decoration: InputDecoration(hintText: l.chatWrite, counterText: ''),
              ),
            ),
            IconButton(
              key: const Key('chat-send'),
              tooltip: l.chatSend,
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
    final l = AppLocalizations.of(context);
    final mine = message.mine;
    final time = MaterialLocalizations.of(context).formatTimeOfDay(TimeOfDay.fromDateTime(message.sentAt));
    final status = !mine
        ? null
        : message.failed
            ? l.chatNotSent
            : message.sending
                ? l.chatSending
                : message.read
                    ? l.chatRead
                    : l.chatSent;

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
            color: mine ? TastyColors.primaryContainer : TastyColors.surfaceContainerHigh,
            borderRadius: BorderRadius.circular(16),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              Text(message.text, style: const TextStyle(fontSize: 16)),
              if (message.masked)
                Text(l.chatMasked, style: const TextStyle(fontSize: 12, fontStyle: FontStyle.italic)),
              const SizedBox(height: 2),
              Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(time, style: const TextStyle(fontSize: 11, color: TastyColors.onSurfaceVariant)),
                  if (status != null) ...[
                    const SizedBox(width: 6),
                    Icon(
                      message.failed
                          ? Icons.error_outline
                          : message.read
                              ? Icons.done_all
                              : Icons.done,
                      size: 14,
                      color: message.failed ? TastyColors.error : TastyColors.onSurfaceVariant,
                      semanticLabel: status,
                    ),
                    if (message.failed) ...[
                      const SizedBox(width: 4),
                      Text(status, style: const TextStyle(fontSize: 11, color: TastyColors.error)),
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
