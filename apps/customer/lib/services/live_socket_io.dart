import 'dart:io';

import 'live_socket.dart';

/// Opens the live-update socket with dart:io (Android, iPhone, desktop).
Future<LiveSocketConnection> connectLiveSocket(Uri uri) async {
  final socket = await WebSocket.connect(uri.toString());
  // The Pusher protocol has its own ping (pusher:ping), answered by
  // LiveSocket; a second, lower-level one would only add traffic.
  socket.pingInterval = null;
  return _IoConnection(socket);
}

class _IoConnection implements LiveSocketConnection {
  _IoConnection(this._socket);

  final WebSocket _socket;

  @override
  Stream<String> get messages =>
      _socket.where((message) => message is String).cast<String>();

  @override
  void send(String text) => _socket.add(text);

  @override
  int? get closeCode => _socket.closeCode;

  @override
  Future<void> close() => _socket.close();
}
