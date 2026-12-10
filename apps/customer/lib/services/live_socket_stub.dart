import 'live_socket.dart';

/// No live-update socket where dart:io is missing (a web build): the app
/// keeps checking on its own, as it always has.
Future<LiveSocketConnection> connectLiveSocket(Uri uri) =>
    Future.error(UnsupportedError('Live updates need dart:io.'));
