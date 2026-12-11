import 'dart:async';
import 'dart:convert';

import 'package:customer/services/live_socket.dart';

/// A live-update connection that a test plays the server for (G-20).
class FakeConnection implements LiveSocketConnection {
  final _server = StreamController<String>();
  final sent = <Map<String, dynamic>>[];
  int? code;
  bool closed = false;

  @override
  Stream<String> get messages => _server.stream;

  @override
  void send(String text) => sent.add(jsonDecode(text) as Map<String, dynamic>);

  @override
  int? get closeCode => code;

  @override
  Future<void> close() async => closed = true;

  /// A message from the server, with its data as a JSON string, as Reverb
  /// sends it.
  void says(String event, [Map<String, dynamic> data = const {}, String? channel]) {
    _server.add(jsonEncode({'event': event, 'data': jsonEncode(data), 'channel': ?channel}));
  }

  Future<void> hangsUp([int? closeCode]) async {
    code = closeCode;
    await _server.close();
  }

  List<String> get sentEvents => sent.map((m) => m['event'] as String).toList();
}

Future<void> settle() async {
  for (var i = 0; i < 10; i++) {
    await Future<void>.delayed(Duration.zero);
  }
}

