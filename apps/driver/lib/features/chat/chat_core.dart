import 'dart:async';
import 'dart:math';

import 'package:flutter/foundation.dart';

/// Chat between an order's customer and its driver (package "After
/// ordering"; docs/ops/order-chat.md). The same file is in the customer and
/// the driver app: the rules live on the server, and this only keeps one
/// conversation on screen in step with it.
///
/// What the server decides, never this code: who may write (only the
/// order's customer and the driver carrying it), when (during the delivery
/// and 30 minutes after), and what is stored (phone numbers and emails are
/// hidden before a message is kept). The apps send, read and show.

/// One answer from the API, as the chat needs it.
@immutable
class ChatAnswer {
  const ChatAnswer.ok(this.data)
      : ok = true,
        message = null,
        status = null,
        reason = null,
        network = false;

  const ChatAnswer.failed({this.message, this.status, this.reason, this.network = false})
      : ok = false,
        data = null;

  final bool ok;
  final Object? data;

  /// The server's sentence, in the reader's language.
  final String? message;
  final int? status;

  /// Why the chat is closed, when the server says ("window_closed",
  /// "not_party", "no_driver").
  final String? reason;

  /// No answer at all (no signal): worth trying again.
  final bool network;

  /// Not found, or refused for good: the chat is not open to this person now.
  bool get closed => !ok && !network && (status == 404 || status == 403 || status == 409 || reason != null);
}

/// How the chat reaches the API: each app passes its own client.
typedef ChatTransport = Future<ChatAnswer> Function(
  String method,
  String path, {
  Map<String, dynamic>? body,
  Map<String, String>? query,
});

/// One message, as the server sent it, or one being sent.
@immutable
class ChatMessage {
  const ChatMessage({
    required this.id,
    required this.mine,
    required this.text,
    required this.sentAt,
    this.quickReply,
    this.masked = false,
    this.clientId,
    this.readAt,
    this.sending = false,
    this.failed = false,
  });

  factory ChatMessage.fromJson(Map<String, dynamic> json) => ChatMessage(
        id: (json['id'] as num?)?.toInt() ?? 0,
        mine: json['mine'] as bool? ?? false,
        text: json['text'] as String? ?? '',
        quickReply: json['quick_reply'] as String?,
        masked: json['masked'] as bool? ?? false,
        clientId: json['client_id'] as String?,
        sentAt: DateTime.tryParse(json['sent_at'] as String? ?? '')?.toLocal() ?? DateTime.now(),
        readAt: DateTime.tryParse(json['read_at'] as String? ?? '')?.toLocal(),
      );

  /// The server's id; 0 while it is still being sent.
  final int id;
  final bool mine;
  final String text;
  final String? quickReply;

  /// A phone number or email in it was hidden by the server.
  final bool masked;

  /// The id this phone gave it, so a resend is kept once.
  final String? clientId;
  final DateTime sentAt;

  /// When the other person read it (the read tick), for my own messages.
  final DateTime? readAt;
  final bool sending;
  final bool failed;

  bool get read => readAt != null;

  ChatMessage copyWith({DateTime? readAt, bool? sending, bool? failed}) => ChatMessage(
        id: id,
        mine: mine,
        text: text,
        quickReply: quickReply,
        masked: masked,
        clientId: clientId,
        sentAt: sentAt,
        readAt: readAt ?? this.readAt,
        sending: sending ?? this.sending,
        failed: failed ?? this.failed,
      );
}

/// A ready-made message, in the reader's language.
@immutable
class QuickReply {
  const QuickReply({required this.code, required this.text});

  final String code;
  final String text;
}

/// One conversation on screen, kept in step with the server.
///
/// It reads everything once, then only what is newer: when the live-update
/// socket says a message arrived ([onEvent]) and, as a safety net for a
/// phone whose socket is down, every [pollEvery]. A message is shown at once
/// while it is being sent and replaced by the server's copy (with numbers
/// hidden, if any) when the answer comes back.
class ChatController extends ChangeNotifier {
  ChatController({
    required ChatTransport transport,
    required this.path,
    this.pollEvery = const Duration(seconds: 10),
    this.canType = true,
    String Function()? newClientId,
  })  : _transport = transport,
        _newClientId = newClientId ?? newChatClientId;

  final ChatTransport _transport;

  /// The conversation's address: /customer/orders/{id}/chat or
  /// /driver/delivery/{id}/chat.
  final String path;
  final Duration pollEvery;

  /// Whether the server takes "typing…" here (the restaurant chat does not).
  final bool canType;
  final String Function() _newClientId;

  final List<ChatMessage> _messages = [];
  List<QuickReply> _quickReplies = const [];
  String _otherName = '';
  String? _privacyNote;
  bool _loaded = false;
  bool _loading = false;
  bool _closed = false;
  bool _canWrite = true;
  String? _closedMessage;
  String? _error;
  DateTime? _otherTypingUntil;
  DateTime? _typingSentAt;
  Timer? _poll;
  Timer? _typingTimer;
  bool _visible = false;
  bool _disposed = false;

  List<ChatMessage> get messages => List.unmodifiable(_messages);
  List<QuickReply> get quickReplies => _quickReplies;

  /// The other person's first name: all either side is ever shown.
  String get otherName => _otherName;
  String? get privacyNote => _privacyNote;
  bool get loaded => _loaded;
  bool get loading => _loading;

  /// The server no longer lets this person write here (after the 30
  /// minutes, or the order went to another driver).
  bool get closed => _closed;

  /// Whether this side may write now: false for a customer the restaurant
  /// has not written to yet (it only answers the restaurant).
  bool get canWrite => _canWrite && !_closed;
  String? get closedMessage => _closedMessage;

  /// The last failure to read, kept beside what was read before.
  String? get error => _error;

  bool get otherTyping {
    final until = _otherTypingUntil;
    return until != null && DateTime.now().isBefore(until);
  }

  /// Messages from the other side not read yet.
  int get unread => _messages.where((m) => !m.mine && m.id > 0 && !m.read).length;

  int get _lastId => _messages.fold(0, (last, m) => m.id > last ? m.id : last);

  /// Open the conversation: read it, mark it read and keep it fresh.
  Future<void> open() async {
    _visible = true;
    await refresh();
    _schedule();
  }

  /// The screen was left: stop checking on a timer.
  void close() {
    _visible = false;
    _poll?.cancel();
    _poll = null;
  }

  /// Read what is new (everything the first time).
  Future<void> refresh() async {
    if (_disposed || _loading) return;
    _loading = true;
    _notify();

    final answer = await _transport('GET', path, query: _loaded ? {'after': '$_lastId'} : null);
    _loading = false;
    if (_disposed) return;

    if (!answer.ok) {
      if (answer.closed) {
        _closed = true;
        _closedMessage = answer.message;
        _poll?.cancel();
      } else {
        _error = answer.message;
      }
      _notify();
      return;
    }

    final data = answer.data is Map ? (answer.data as Map).cast<String, dynamic>() : const <String, dynamic>{};
    _error = null;
    _closed = false;
    _loaded = true;
    _otherName = ((data['other'] as Map?)?['first_name'] as String?) ?? _otherName;
    _canWrite = data['can_write'] is bool ? data['can_write'] as bool : true;
    _privacyNote = data['privacy_note'] as String? ?? _privacyNote;
    _quickReplies = ((data['quick_replies'] as List?) ?? const [])
        .whereType<Map>()
        .map((q) => QuickReply(code: q['code'] as String? ?? '', text: q['text'] as String? ?? ''))
        .where((q) => q.code.isNotEmpty)
        .toList(growable: false);

    for (final raw in ((data['messages'] as List?) ?? const []).whereType<Map>()) {
      _merge(ChatMessage.fromJson(raw.cast<String, dynamic>()));
    }

    _notify();
    if (_visible) await markRead();
  }

  /// Put a message from the server in its place: replacing the copy being
  /// sent (same client id) or an older copy (same id), else in order.
  void _merge(ChatMessage message) {
    final index = _messages.indexWhere((m) =>
        (message.id > 0 && m.id == message.id) ||
        (message.clientId != null && m.clientId == message.clientId));
    if (index >= 0) {
      _messages[index] = message;
    } else {
      _messages.add(message);
    }
    _messages.sort((a, b) {
      if (a.id == 0 || b.id == 0) return a.id == b.id ? a.sentAt.compareTo(b.sentAt) : (a.id == 0 ? 1 : -1);
      return a.id.compareTo(b.id);
    });
  }

  /// Send what was typed. Empty text is not sent.
  Future<bool> sendText(String text) {
    final trimmed = text.trim();
    if (trimmed.isEmpty) return Future.value(false);
    return _send(text: trimmed);
  }

  Future<bool> sendQuickReply(QuickReply reply) => _send(quickReply: reply);

  /// Try again a message that did not go.
  Future<bool> retry(ChatMessage failed) {
    _messages.removeWhere((m) => identical(m, failed) || (m.clientId != null && m.clientId == failed.clientId));
    return _send(
      text: failed.quickReply == null ? failed.text : null,
      quickReply: failed.quickReply == null ? null : QuickReply(code: failed.quickReply!, text: failed.text),
      clientId: failed.clientId,
    );
  }

  Future<bool> _send({String? text, QuickReply? quickReply, String? clientId}) async {
    if (_closed || _disposed) return false;

    final id = clientId ?? _newClientId();
    final pending = ChatMessage(
      id: 0,
      mine: true,
      text: quickReply?.text ?? text ?? '',
      quickReply: quickReply?.code,
      clientId: id,
      sentAt: DateTime.now(),
      sending: true,
    );
    _messages.add(pending);
    _notify();

    final answer = await _transport('POST', path, body: {
      'text': ?text,
      'quick_reply': ?quickReply?.code,
      'client_id': id,
    });
    if (_disposed) return false;

    if (answer.ok && answer.data is Map) {
      _merge(ChatMessage.fromJson((answer.data as Map).cast<String, dynamic>()));
      _notify();
      return true;
    }

    final index = _messages.indexWhere((m) => m.clientId == id);
    if (index >= 0) _messages[index] = _messages[index].copyWith(sending: false, failed: true);
    if (answer.closed) {
      _closed = true;
      _closedMessage = answer.message;
    } else {
      _error = answer.message;
    }
    _notify();
    return false;
  }

  /// Tell the server the other side's messages were seen (their read tick).
  Future<void> markRead() async {
    final unreadIds = _messages.where((m) => !m.mine && m.id > 0 && !m.read).map((m) => m.id);
    if (unreadIds.isEmpty || _closed) return;
    final upTo = unreadIds.reduce(max);

    final answer = await _transport('POST', '$path/read', body: {'up_to': upTo});
    if (_disposed || !answer.ok) return;

    final now = DateTime.now();
    for (var i = 0; i < _messages.length; i++) {
      final m = _messages[i];
      if (!m.mine && m.id > 0 && m.id <= upTo && !m.read) _messages[i] = m.copyWith(readAt: now);
    }
    _notify();
  }

  /// "Typing…" on the other phone, at most every few seconds.
  void typing() {
    final last = _typingSentAt;
    if (!canType || _closed || (last != null && DateTime.now().difference(last) < const Duration(seconds: 4))) return;
    _typingSentAt = DateTime.now();
    unawaited(_transport('POST', '$path/typing'));
  }

  /// A live-update event about this conversation: a new message, my
  /// messages read, or the other person typing.
  void onEvent(String type, Map<String, dynamic> data) {
    if (_disposed) return;

    switch (type) {
      // The restaurant's chat sends order_chat.* (RestaurantChat).
      case 'chat.message' || 'order_chat.message':
        _otherTypingUntil = null;
        unawaited(refresh());
      case 'chat.read' || 'order_chat.read':
        final upTo = (data['up_to'] as num?)?.toInt() ?? 0;
        final now = DateTime.now();
        for (var i = 0; i < _messages.length; i++) {
          final m = _messages[i];
          if (m.mine && m.id > 0 && m.id <= upTo && !m.read) _messages[i] = m.copyWith(readAt: now);
        }
        _notify();
      case 'chat.typing':
        _otherTypingUntil = DateTime.now().add(const Duration(seconds: 5));
        _typingTimer?.cancel();
        _typingTimer = Timer(const Duration(seconds: 5), _notify);
        _notify();
    }
  }

  void _schedule() {
    _poll?.cancel();
    if (_disposed || !_visible || _closed) return;
    _poll = Timer.periodic(pollEvery, (_) => unawaited(refresh()));
  }

  void _notify() {
    if (!_disposed) notifyListeners();
  }

  @override
  void dispose() {
    _disposed = true;
    _poll?.cancel();
    _typingTimer?.cancel();
    super.dispose();
  }
}

/// A random version-4 id for a message, so sending it twice keeps one.
String newChatClientId() {
  final random = Random.secure();
  final bytes = List<int>.generate(16, (_) => random.nextInt(256));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  String hex(int start, int end) => bytes.sublist(start, end).map((b) => b.toRadixString(16).padLeft(2, '0')).join();
  return '${hex(0, 4)}-${hex(4, 6)}-${hex(6, 8)}-${hex(8, 10)}-${hex(10, 16)}';
}
