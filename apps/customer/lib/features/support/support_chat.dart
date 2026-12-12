import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';

import '../../api/api_client.dart';
import '../../api/result.dart';
import '../../l10n/tr.dart';
import '../session/customer_services.dart';

/// Live chat with support, inside the app (close-out: live support chat).
///
/// The customer writes; support answers within minutes. The chat reads
/// itself again when support answers (a live update or the push), and every
/// few seconds while it is open, so an answer is never missed. One chat at a
/// time: writing again adds to it; a closed chat shows how it ended and the
/// next message starts a new one.

@immutable
class SupportChatLine {
  const SupportChatLine({required this.id, required this.author, required this.body, required this.at});

  factory SupportChatLine.fromJson(Map<String, dynamic> json) => SupportChatLine(
        id: json['id'] as String? ?? '',
        author: json['author'] as String? ?? 'customer',
        body: json['body'] as String? ?? '',
        at: DateTime.tryParse(json['at'] as String? ?? '')?.toLocal(),
      );

  final String id;

  /// customer, agent or system.
  final String author;

  /// For system lines a code ("taken", "closed:resolved"), worded by the app.
  final String body;
  final DateTime? at;
}

@immutable
class SupportChatThread {
  const SupportChatThread({required this.id, required this.status, required this.outcome, required this.lines});

  factory SupportChatThread.fromJson(Map<String, dynamic> json) => SupportChatThread(
        id: json['id'] as String? ?? '',
        status: json['status'] as String? ?? 'waiting',
        outcome: json['outcome'] as String?,
        lines: ((json['messages'] as List?) ?? const [])
            .whereType<Map>()
            .map((e) => SupportChatLine.fromJson(e.cast<String, dynamic>()))
            .toList(),
      );

  final String id;
  final String status;
  final String? outcome;
  final List<SupportChatLine> lines;

  bool get isClosed => status == 'closed';
}

/// The chat's two calls.
class SupportChatApi {
  SupportChatApi(this._client);

  final ApiClient _client;

  /// The open chat, or the last one; null when there has never been one.
  Future<Result<SupportChatThread?>> current() async {
    final result = await _client.get('/customer/support/chat');
    return result.fold((json) {
      final data = json['data'];
      return Success<SupportChatThread?>(data is Map ? SupportChatThread.fromJson(data.cast<String, dynamic>()) : null);
    }, (f) => Failure<SupportChatThread?>(f));
  }

  Future<Result<SupportChatThread>> write(String body, {String? orderId}) async {
    final result = await _client.post('/customer/support/chat/messages', body: {
      'body': body,
      'order_id': ?orderId,
    });
    return result.fold(
      (json) => Success(SupportChatThread.fromJson(((json['data'] as Map?) ?? const {}).cast<String, dynamic>())),
      (f) => Failure<SupportChatThread>(f),
    );
  }
}

/// Words for a system line.
String supportChatSystemLine(String code) {
  if (code == 'taken' || code == 'assigned') return tr('Someone from support is with you');
  if (code.startsWith('closed:')) {
    return switch (code.substring(7)) {
      'credit_given' => tr('Chat closed: points were added to your account'),
      'refund_given' => tr('Chat closed: your payment is being given back'),
      'no_reply' => tr('Chat closed: we did not hear back from you'),
      _ => tr('Chat closed'),
    };
  }
  return code;
}

class SupportChatScreen extends StatefulWidget {
  const SupportChatScreen({super.key, this.orderId, this.api, this.pollEvery = const Duration(seconds: 5)});

  /// The order the customer came from, if any.
  final String? orderId;

  /// For tests; the app's own client otherwise.
  final SupportChatApi? api;

  /// How often the open chat reads itself again.
  final Duration pollEvery;

  /// Told when support's answer arrives by live update or push (main.dart,
  /// CustomerLiveUpdates). Null when no chat screen is open.
  static VoidCallback? onChanged;

  @override
  State<SupportChatScreen> createState() => _SupportChatScreenState();
}

class _SupportChatScreenState extends State<SupportChatScreen> {
  late final SupportChatApi? _api = widget.api ??
      (CustomerServices.instance.client == null ? null : SupportChatApi(CustomerServices.instance.client!));
  final _input = TextEditingController();
  SupportChatThread? _thread;
  bool _loading = true;
  bool _sending = false;
  String? _error;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    SupportChatScreen.onChanged = _load;
    _load();
    _timer = Timer.periodic(widget.pollEvery, (_) => _load());
  }

  @override
  void dispose() {
    _timer?.cancel();
    if (SupportChatScreen.onChanged == _load) SupportChatScreen.onChanged = null;
    _input.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final api = _api;
    if (api == null) return;
    final result = await api.current();
    if (!mounted) return;
    setState(() {
      _loading = false;
      if (result is Success<SupportChatThread?>) _thread = result.value;
    });
  }

  Future<void> _send() async {
    final api = _api;
    final text = _input.text.trim();
    if (api == null || text.isEmpty || _sending) return;
    setState(() {
      _sending = true;
      _error = null;
    });
    // The order goes with the first message of a new chat only.
    final startsNew = _thread == null || _thread!.isClosed;
    final result = await api.write(text, orderId: startsNew ? widget.orderId : null);
    if (!mounted) return;
    setState(() {
      _sending = false;
      final saved = result.valueOrNull;
      if (saved != null) {
        _thread = saved;
        _input.clear();
      } else {
        _error = result.failureOrNull?.message ?? tr('Not sent. Try again.');
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final thread = _thread;
    final lines = thread?.lines ?? const <SupportChatLine>[];

    return Scaffold(
      appBar: AppBar(title: Text(tr('Chat with support'))),
      body: SafeArea(
        child: Column(
          children: [
            Expanded(
              child: _loading
                  ? const Center(child: CircularProgressIndicator())
                  : lines.isEmpty
                      ? Center(
                          child: Padding(
                            padding: const EdgeInsets.all(TastySpacing.marginPage),
                            child: Text(
                              tr('Write to us here. Someone from support usually answers within a few minutes.'),
                              key: const Key('support-chat-empty'),
                              textAlign: TextAlign.center,
                              style: text.bodyMedium,
                            ),
                          ),
                        )
                      : ListView(
                          key: const Key('support-chat-lines'),
                          reverse: true,
                          padding: const EdgeInsets.all(TastySpacing.marginPage),
                          children: [
                            if (thread != null && thread.isClosed)
                              Padding(
                                padding: const EdgeInsets.only(top: TastySpacing.stackSm),
                                child: Text(
                                  tr('This chat is closed. Write again to start a new one.'),
                                  textAlign: TextAlign.center,
                                  style: text.bodySmall,
                                ),
                              ),
                            for (final line in lines.reversed) _Bubble(line: line, scheme: scheme, text: text),
                          ],
                        ),
            ),
            if (_error != null)
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: TastySpacing.marginPage),
                child: Text(_error!, style: text.bodySmall?.copyWith(color: scheme.error)),
              ),
            Padding(
              padding: const EdgeInsets.all(TastySpacing.stackSm),
              child: Row(
                children: [
                  Expanded(
                    child: TextField(
                      key: const Key('support-chat-input'),
                      controller: _input,
                      minLines: 1,
                      maxLines: 4,
                      maxLength: 2000,
                      textInputAction: TextInputAction.newline,
                      decoration: InputDecoration(hintText: tr('Your message'), counterText: ''),
                    ),
                  ),
                  const SizedBox(width: TastySpacing.stackSm),
                  IconButton.filled(
                    key: const Key('support-chat-send'),
                    onPressed: _sending ? null : _send,
                    icon: const Icon(Icons.send),
                    tooltip: tr('Send'),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _Bubble extends StatelessWidget {
  const _Bubble({required this.line, required this.scheme, required this.text});

  final SupportChatLine line;
  final ColorScheme scheme;
  final TextTheme text;

  @override
  Widget build(BuildContext context) {
    if (line.author == 'system') {
      return Padding(
        padding: const EdgeInsets.symmetric(vertical: 6),
        child: Text(supportChatSystemLine(line.body), textAlign: TextAlign.center, style: text.bodySmall),
      );
    }
    final mine = line.author == 'customer';
    return Align(
      alignment: mine ? Alignment.centerRight : Alignment.centerLeft,
      child: Container(
        margin: const EdgeInsets.symmetric(vertical: 4),
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
        constraints: const BoxConstraints(maxWidth: 320),
        decoration: BoxDecoration(
          color: mine ? scheme.primary : scheme.surfaceContainerHigh,
          borderRadius: TastyRadii.xlRadius,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (!mine) Text(tr('Support'), style: text.labelSmall?.copyWith(color: scheme.onSurfaceVariant)),
            Text(line.body, style: text.bodyMedium?.copyWith(color: mine ? scheme.onPrimary : scheme.onSurface)),
          ],
        ),
      ),
    );
  }
}
