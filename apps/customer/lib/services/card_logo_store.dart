import 'dart:async';
import 'dart:io';
import 'dart:typed_data';

import 'package:http/http.dart' as http;

/// Downloads a restaurant's logo for the iPhone's Live Activity (close-out).
///
/// A Live Activity cannot load anything while it is drawn, so the logo must
/// already be a file in the App Group the widget extension shares. When the
/// card starts, the app downloads the restaurant's logo (the API's
/// restaurant_logo_url) into the App Group's card images folder, under
/// "downloaded/"; the native side (CardImageStore in
/// ios/Runner/LiveActivityBridge.swift) reads that file, makes it small and
/// gives it to the card. When anything goes wrong the card uses the logo
/// bundled with the app instead.
///
/// Kept small and safe: https only, an image only, at most [maxBytes], given
/// up after [timeout] so the card is never held back for long, and kept for
/// [maxAge] so the same restaurant is not downloaded for every order.
class CardLogoStore {
  CardLogoStore({
    http.Client? client,
    this.timeout = const Duration(seconds: 5),
    this.maxBytes = 256 * 1024,
    this.maxAge = const Duration(days: 7),
    DateTime Function()? clock,
  })  : _client = client ?? http.Client(),
        _clock = clock ?? DateTime.now;

  final http.Client _client;
  final DateTime Function() _clock;

  /// The longest the whole download may take.
  final Duration timeout;

  /// The largest logo accepted. The server's small logo is a few kilobytes.
  final int maxBytes;

  /// How long a downloaded logo is used before it is downloaded again (a
  /// restaurant may change its logo).
  final Duration maxAge;

  /// The folder under the App Group's card images where downloads go. The
  /// native side reads from the same folder.
  static const folderName = 'downloaded';

  /// The file a logo address is kept under: "logo-" and a fingerprint of the
  /// address, so a changed logo (a new address) is a new file. Letters and
  /// digits only, which the native side checks.
  static String fileNameFor(String url) {
    // Two 32-bit FNV-1a hashes with different starting values: plenty to
    // tell a few restaurants' logos apart, and the same on every phone.
    var a = 0x811c9dc5;
    var b = 0x01000193 ^ url.length;
    for (final unit in url.codeUnits) {
      a = ((a ^ unit) * 0x01000193) & 0xffffffff;
      b = ((b ^ unit) * 0x01000193 + 0x9e3779b9) & 0xffffffff;
    }
    return 'logo-${a.toRadixString(16).padLeft(8, '0')}${b.toRadixString(16).padLeft(8, '0')}';
  }

  /// Download [url] into [imagesPath]/downloaded, or reuse a recent copy.
  /// Returns the file name, or null when there is no usable logo.
  Future<String?> fetch(String url, {required String imagesPath}) async {
    final uri = Uri.tryParse(url);
    if (uri == null || uri.scheme != 'https' || uri.host.isEmpty || imagesPath.isEmpty) return null;

    final name = fileNameFor(url);
    final folder = Directory('$imagesPath/$folderName');
    final file = File('${folder.path}/$name');

    try {
      if (await file.exists() && await file.length() > 0) {
        final age = _clock().difference(await file.lastModified());
        if (age < maxAge) return name;
      }

      final bytes = await _download(uri).timeout(timeout);
      if (bytes == null) return null;

      // Written aside first, so the card never reads half a file.
      await folder.create(recursive: true);
      final part = File('${file.path}.part');
      await part.writeAsBytes(bytes, flush: true);
      await part.rename(file.path);
      return name;
    } catch (_) {
      // No signal, too slow, too big, a full disk: the bundled logo it is.
      return null;
    }
  }

  Future<Uint8List?> _download(Uri uri) async {
    final response = await _client.send(http.Request('GET', uri));

    final type = response.headers['content-type'] ?? '';
    final declared = response.contentLength;
    if (response.statusCode != 200 || !type.startsWith('image/') || (declared != null && declared > maxBytes)) {
      await response.stream.listen(null).cancel();
      return null;
    }

    final bytes = BytesBuilder(copy: false);
    await for (final chunk in response.stream) {
      bytes.add(chunk);
      // A server that says nothing of the size, or says too little, is
      // stopped as soon as it goes over.
      if (bytes.length > maxBytes) return null;
    }
    return bytes.isEmpty ? null : bytes.takeBytes();
  }
}
