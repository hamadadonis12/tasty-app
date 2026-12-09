import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// Sending identity documents for verification (audit DA-20). The upload API
/// existed, but no screen used it.
class DriverDocumentsScreen extends StatefulWidget {
  const DriverDocumentsScreen({super.key, this.picker});

  /// Injectable so tests need no camera.
  final Future<XFile?> Function(ImageSource source)? picker;

  @override
  State<DriverDocumentsScreen> createState() => _DriverDocumentsScreenState();
}

class _DriverDocumentsScreenState extends State<DriverDocumentsScreen> {
  static const _types = ['id_card', 'licence', 'photo', 'insurance'];

  List<DriverDocumentStatus> _documents = const [];
  String? _uploading;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final result = await context.read<DriverSession>().documents();
    if (!mounted) return;
    setState(() => _documents = result.valueOrNull ?? _documents);
  }

  Future<XFile?> _pick(ImageSource source) {
    final picker = widget.picker;
    if (picker != null) return picker(source);
    return ImagePicker().pickImage(source: source, maxWidth: 2000, imageQuality: 85);
  }

  Future<void> _send(String type, ImageSource source) async {
    final session = context.read<DriverSession>();
    final l = AppLocalizations.of(context);
    XFile? file;
    try {
      file = await _pick(source);
    } catch (_) {
      setState(() => _error = l.couldNotOpenCamera);
      return;
    }
    if (file == null || !mounted) return;

    setState(() {
      _uploading = type;
      _error = null;
    });

    final bytes = await file.readAsBytes();
    final result = await session.uploadDocument(type, bytes, file.name);
    if (!mounted) return;

    setState(() {
      _uploading = null;
      _error = result.failureOrNull?.message;
    });
    await _load();
  }

  String _label(AppLocalizations l, String type) => switch (type) {
    'id_card' => l.documentIdCard,
    'licence' => l.documentLicence,
    'photo' => l.documentPhoto,
    _ => l.documentInsurance,
  };

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return Scaffold(
      backgroundColor: TastyColors.paper,
      appBar: AppBar(title: Text(l.myDocuments), backgroundColor: TastyColors.paper),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(DriverMetrics.pagePadding),
          children: [
            Text(l.documentsIntro, style: const TextStyle(height: 1.4)),
            const SizedBox(height: 16),
            if (_error != null) ...[
              DriverBanner(message: _error!, tone: BannerTone.error),
              const SizedBox(height: 12),
            ],
            for (final type in _types) _row(l, type),
          ],
        ),
      ),
    );
  }

  Widget _row(AppLocalizations l, String type) {
    final sent = _documents.where((d) => d.type == type).toList();
    final latest = sent.isEmpty ? null : sent.first;
    final status = switch (latest?.status) {
      'approved' => l.documentApproved,
      'rejected' => l.documentRejected,
      'pending' => l.documentWaiting,
      _ => l.documentNotSent,
    };

    return Card(
      key: Key('document-$type'),
      margin: const EdgeInsets.only(bottom: 12),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(_label(l, type), style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700)),
            const SizedBox(height: 4),
            Text(status),
            // When it runs out (audit G-121), so the renewal is sent in time.
            if (latest?.expiresOn != null)
              Text(
                l.documentExpires(latest!.expiresOn!),
                key: Key('document-$type-expires'),
                style: const TextStyle(color: TastyColors.brandMute),
              ),
            if (latest?.reviewNote != null && latest!.reviewNote!.isNotEmpty)
              Text(latest.reviewNote!, style: const TextStyle(color: TastyColors.brandMute)),
            const SizedBox(height: 8),
            if (_uploading == type)
              const LinearProgressIndicator()
            else
              Wrap(
                spacing: 8,
                children: [
                  OutlinedButton.icon(
                    key: Key('document-$type-camera'),
                    onPressed: _uploading == null ? () => _send(type, ImageSource.camera) : null,
                    icon: const Icon(Icons.photo_camera_outlined),
                    label: Text(l.takePhoto),
                  ),
                  OutlinedButton.icon(
                    key: Key('document-$type-gallery'),
                    onPressed: _uploading == null ? () => _send(type, ImageSource.gallery) : null,
                    icon: const Icon(Icons.photo_library_outlined),
                    label: Text(l.chooseFromPhotos),
                  ),
                ],
              ),
          ],
        ),
      ),
    );
  }
}
