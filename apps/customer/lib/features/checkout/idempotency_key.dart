import 'dart:math';

/// A key that makes one intended order safe to send twice.
///
/// Version 4, from a cryptographic source. Not a timestamp and not a counter:
/// two devices generating the same key would have their orders collapsed into
/// one by the backend's uniqueness check, and a predictable key is one another
/// customer could collide with by accident.
String newIdempotencyKey() {
  final random = Random.secure();
  final bytes = List<int>.generate(16, (_) => random.nextInt(256));

  // Version 4, variant 1, as the spec requires.
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;

  String hex(int start, int end) =>
      bytes.sublist(start, end).map((b) => b.toRadixString(16).padLeft(2, '0')).join();

  return '${hex(0, 4)}-${hex(4, 6)}-${hex(6, 8)}-${hex(8, 10)}-${hex(10, 16)}';
}
