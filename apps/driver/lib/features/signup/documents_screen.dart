import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';

import '../../domain/models/driver_models.dart';
import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// Where a document stands, as the driver needs to read it at a glance.
enum DocumentState { missing, underReview, approved, rejected, expired, expiresSoon }

/// The state of the newest document of one type: what the server decided,
/// and, for an approved one, whether its date has passed or will within 30
/// days (the same 30 days the server uses for its own reminder, G-121).
DocumentState documentStateOf(DriverDocumentStatus? latest, {DateTime? today}) {
  if (latest == null) return DocumentState.missing;
  if (latest.status == 'rejected') return DocumentState.rejected;
  if (latest.status != 'approved') return DocumentState.underReview;

  final expires = DateTime.tryParse(latest.expiresOn ?? '');
  if (expires == null) return DocumentState.approved;

  final now = today ?? DateTime.now();
  final day = DateTime(now.year, now.month, now.day);
  final last = DateTime(expires.year, expires.month, expires.day);
  if (last.isBefore(day)) return DocumentState.expired;
  if (last.difference(day).inDays <= 30) return DocumentState.expiresSoon;
  return DocumentState.approved;
}

/// Sending identity documents for verification (audit DA-20), laid out like
/// the leading rider apps: a progress header, then one row per document with
/// its status. Tapping a row opens a sheet with how to take a good photo,
/// why it was refused if it was, and the camera or the gallery.
class DriverDocumentsScreen extends StatefulWidget {
  const DriverDocumentsScreen({super.key, this.picker});

  /// Injectable so tests need no camera.
  final Future<XFile?> Function(ImageSource source)? picker;

  /// The documents needed to work. Insurance is sent too, but is optional
  /// (its label says so).
  static const requiredTypes = ['id_card', 'licence', 'photo'];

  static const types = ['id_card', 'licence', 'photo', 'insurance'];

  @override
  State<DriverDocumentsScreen> createState() => _DriverDocumentsScreenState();
}

class _DriverDocumentsScreenState extends State<DriverDocumentsScreen> {
  List<DriverDocumentStatus> _documents = const [];
  bool _loaded = false;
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
    setState(() {
      _documents = result.valueOrNull ?? _documents;
      _loaded = true;
    });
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

  DriverDocumentStatus? _latest(String type) {
    final sent = _documents.where((d) => d.type == type).toList();
    return sent.isEmpty ? null : sent.first;
  }

  Future<void> _openSheet(String type) async {
    final source = await showModalBottomSheet<ImageSource>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      backgroundColor: TastyColors.surfaceContainerLowest,
      builder: (_) => DocumentUploadSheet(type: type, latest: _latest(type)),
    );
    if (source != null && mounted) await _send(type, source);
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final approved = DriverDocumentsScreen.requiredTypes.where((type) {
      final state = documentStateOf(_latest(type));
      return state == DocumentState.approved || state == DocumentState.expiresSoon;
    }).length;
    final total = DriverDocumentsScreen.requiredTypes.length;

    return Scaffold(
      backgroundColor: DriverColors.page,
      appBar: AppBar(
        title: Text(l.myDocuments, style: const TextStyle(fontWeight: FontWeight.w900)),
        backgroundColor: DriverColors.page,
        surfaceTintColor: Colors.transparent,
      ),
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: _load,
          child: ListView(
            padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 4, DriverMetrics.pagePadding, 28),
            children: [
              DriverCard(
                key: const Key('documents-progress'),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      l.documentsProgress(approved, total),
                      style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w900, color: TastyColors.brandInk),
                    ),
                    const SizedBox(height: 10),
                    ClipRRect(
                      borderRadius: TastyRadii.pillRadius,
                      child: LinearProgressIndicator(
                        value: _loaded ? approved / total : null,
                        minHeight: 10,
                        color: TastyColors.brandOrange,
                        backgroundColor: TastyColors.brandOrangeSoft,
                      ),
                    ),
                    const SizedBox(height: 10),
                    Text(l.documentsIntro, style: const TextStyle(height: 1.4, color: TastyColors.onSurfaceVariant)),
                  ],
                ),
              ),
              const SizedBox(height: 16),
              if (_error != null) ...[
                DriverBanner(message: _error!, tone: BannerTone.error),
                const SizedBox(height: 12),
              ],
              for (final type in DriverDocumentsScreen.types) _row(l, type),
            ],
          ),
        ),
      ),
    );
  }

  Widget _row(AppLocalizations l, String type) {
    final latest = _latest(type);
    final state = documentStateOf(latest);
    final uploading = _uploading == type;
    final note = latest?.reviewNote;

    final lines = <String>[
      if (state == DocumentState.rejected && note != null && note.isNotEmpty) note,
      if (state != DocumentState.rejected && latest?.expiresOn != null) l.documentExpires(latest!.expiresOn!),
    ];

    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Material(
        key: Key('document-$type'),
        color: TastyColors.surfaceContainerLowest,
        shape: RoundedRectangleBorder(
          borderRadius: TastyRadii.lgRadius,
          side: BorderSide(
            color: state == DocumentState.rejected || state == DocumentState.expired
                ? TastyColors.error
                : TastyColors.brandLine,
            width: 1.2,
          ),
        ),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          key: Key('document-$type-open'),
          onTap: _uploading == null ? () => _openSheet(type) : null,
          child: ConstrainedBox(
            constraints: const BoxConstraints(minHeight: 76),
            child: Padding(
              padding: const EdgeInsets.fromLTRB(14, 12, 10, 12),
              child: Row(
                children: [
                  Container(
                    width: 44,
                    height: 44,
                    decoration: const BoxDecoration(color: TastyColors.brandOrangeTint, shape: BoxShape.circle),
                    child: Icon(documentIcon(type), color: TastyColors.brandOrangeDeep),
                  ),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          documentLabel(l, type),
                          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800, color: TastyColors.brandInk),
                        ),
                        const SizedBox(height: 6),
                        if (uploading)
                          Padding(
                            padding: const EdgeInsets.symmetric(vertical: 4),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(l.documentSending, style: const TextStyle(fontSize: 13)),
                                const SizedBox(height: 6),
                                const LinearProgressIndicator(color: TastyColors.brandOrange),
                              ],
                            ),
                          )
                        else
                          DocumentStateChip(state: state),
                        for (final line in lines)
                          Padding(
                            padding: const EdgeInsets.only(top: 6),
                            child: Text(
                              line,
                              key: line == note ? Key('document-$type-reason') : Key('document-$type-expires'),
                              style: TextStyle(
                                fontSize: 13,
                                height: 1.35,
                                color: state == DocumentState.rejected ? TastyColors.error : TastyColors.onSurfaceVariant,
                              ),
                            ),
                          ),
                      ],
                    ),
                  ),
                  const Icon(Icons.chevron_right, color: TastyColors.brandMute),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

String documentLabel(AppLocalizations l, String type) => switch (type) {
  'id_card' => l.documentIdCard,
  'licence' => l.documentLicence,
  'photo' => l.documentPhoto,
  _ => l.documentInsurance,
};

IconData documentIcon(String type) => switch (type) {
  'id_card' => Icons.badge_outlined,
  'licence' => Icons.two_wheeler,
  'photo' => Icons.face_outlined,
  _ => Icons.verified_user_outlined,
};

/// "Missing", "Under review", "Approved", "Refused", "Expired", "Expires
/// soon", each in its colour.
class DocumentStateChip extends StatelessWidget {
  const DocumentStateChip({super.key, required this.state});

  final DocumentState state;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final (label, background, foreground, icon) = switch (state) {
      DocumentState.missing => (l.documentStateMissing, TastyColors.surfaceContainerHigh, TastyColors.brandInk, Icons.upload_outlined),
      DocumentState.underReview => (l.documentStateReview, TastyColors.infoContainer, TastyColors.onInfoContainer, Icons.hourglass_top),
      DocumentState.approved => (l.documentApproved, TastyColors.successContainer, TastyColors.onSuccessContainer, Icons.check_circle),
      DocumentState.rejected => (l.documentStateRejected, TastyColors.errorContainer, TastyColors.onErrorContainer, Icons.error_outline),
      DocumentState.expired => (l.documentStateExpired, TastyColors.errorContainer, TastyColors.onErrorContainer, Icons.event_busy),
      DocumentState.expiresSoon => (l.documentStateExpiresSoon, TastyColors.warningContainer, TastyColors.onWarningContainer, Icons.schedule),
    };

    return DriverChip(
      key: Key('document-state-${state.name}'),
      label: label,
      background: background,
      foreground: foreground,
      icon: icon,
    );
  }
}

/// How to photograph one document, why it was refused if it was, and the
/// camera or the gallery. Pops with the source the driver chose.
class DocumentUploadSheet extends StatelessWidget {
  const DocumentUploadSheet({super.key, required this.type, this.latest});

  final String type;
  final DriverDocumentStatus? latest;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final state = documentStateOf(latest);
    final note = latest?.reviewNote;
    final selfie = type == 'photo';

    return SafeArea(
      child: SingleChildScrollView(
        key: const Key('document-sheet'),
        padding: const EdgeInsets.fromLTRB(DriverMetrics.pagePadding, 0, DriverMetrics.pagePadding, 20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(documentLabel(l, type), style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w900)),
            const SizedBox(height: 6),
            Align(alignment: AlignmentDirectional.centerStart, child: DocumentStateChip(state: state)),

            // Why it was refused, before anything else (DA-20).
            if (state == DocumentState.rejected) ...[
              const SizedBox(height: 14),
              Container(
                key: const Key('document-sheet-reason'),
                padding: const EdgeInsets.all(14),
                decoration: BoxDecoration(color: TastyColors.errorContainer, borderRadius: TastyRadii.lgRadius),
                child: Text(
                  note == null || note.isEmpty ? l.documentRejectedNoReason : l.documentRejectedBecause(note),
                  style: const TextStyle(color: TastyColors.onErrorContainer, height: 1.4, fontWeight: FontWeight.w600),
                ),
              ),
            ],

            const SizedBox(height: 18),
            Center(child: _PhotoExample(selfie: selfie)),
            const SizedBox(height: 16),
            Text(l.documentTipsTitle, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 16)),
            const SizedBox(height: 8),
            for (final tip in selfie
                ? [l.documentTipFace, l.documentTipLight, l.documentTipNoFilter]
                : [l.documentTipWhole, l.documentTipLight, l.documentTipReadable])
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Icon(Icons.check_circle, size: 20, color: TastyColors.brandOrangeDeep),
                    const SizedBox(width: 10),
                    Expanded(child: Text(tip, style: const TextStyle(height: 1.35))),
                  ],
                ),
              ),
            const SizedBox(height: 12),
            DriverPrimaryAction(
              key: Key('document-$type-camera'),
              label: l.takePhoto,
              icon: Icons.photo_camera_outlined,
              large: true,
              onPressed: () => Navigator.of(context).pop(ImageSource.camera),
            ),
            const SizedBox(height: 8),
            SizedBox(
              width: double.infinity,
              child: OutlinedButton.icon(
                key: Key('document-$type-gallery'),
                onPressed: () => Navigator.of(context).pop(ImageSource.gallery),
                icon: const Icon(Icons.photo_library_outlined),
                label: Text(l.chooseFromPhotos, style: const TextStyle(fontWeight: FontWeight.w800)),
                style: OutlinedButton.styleFrom(
                  foregroundColor: TastyColors.brandInk,
                  minimumSize: const Size.fromHeight(56),
                  side: const BorderSide(color: TastyColors.brandInk, width: 1.5),
                  shape: const RoundedRectangleBorder(borderRadius: TastyRadii.buttonRadius),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// What a good photo looks like, drawn: a card (or a face) filling a frame
/// with corner marks, the way a camera guide shows it.
class _PhotoExample extends StatelessWidget {
  const _PhotoExample({required this.selfie});

  final bool selfie;

  @override
  Widget build(BuildContext context) {
    const width = 220.0;
    const height = 140.0;

    return ExcludeSemantics(
      child: Container(
        width: width,
        height: height,
        decoration: BoxDecoration(color: TastyColors.brandOrangeTint, borderRadius: TastyRadii.lgRadius),
        child: Stack(
          children: [
            // Corner marks.
            for (final alignment in const [
              Alignment.topLeft,
              Alignment.topRight,
              Alignment.bottomLeft,
              Alignment.bottomRight,
            ])
              Align(
                alignment: alignment,
                child: Padding(
                  padding: const EdgeInsets.all(10),
                  child: SizedBox(
                    width: 22,
                    height: 22,
                    child: DecoratedBox(
                      decoration: BoxDecoration(
                        border: Border(
                          top: alignment.y < 0 ? const BorderSide(color: TastyColors.brandInk, width: 3) : BorderSide.none,
                          bottom: alignment.y > 0 ? const BorderSide(color: TastyColors.brandInk, width: 3) : BorderSide.none,
                          left: alignment.x < 0 ? const BorderSide(color: TastyColors.brandInk, width: 3) : BorderSide.none,
                          right: alignment.x > 0 ? const BorderSide(color: TastyColors.brandInk, width: 3) : BorderSide.none,
                        ),
                      ),
                    ),
                  ),
                ),
              ),
            Center(
              child: selfie
                  ? Container(
                      width: 76,
                      height: 96,
                      decoration: BoxDecoration(
                        color: TastyColors.brandOrangeSoft,
                        borderRadius: BorderRadius.circular(48),
                        border: Border.all(color: TastyColors.brandOrange, width: 2),
                      ),
                      child: const Icon(Icons.face, size: 48, color: TastyColors.brandOrangeDeep),
                    )
                  : Container(
                      width: 150,
                      height: 92,
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: TastyColors.surfaceContainerLowest,
                        borderRadius: TastyRadii.mdRadius,
                        boxShadow: DriverShadows.card,
                      ),
                      child: Row(
                        children: [
                          Container(
                            width: 40,
                            height: 52,
                            decoration: BoxDecoration(color: TastyColors.brandOrangeSoft, borderRadius: TastyRadii.smRadius),
                            child: const Icon(Icons.person, color: TastyColors.brandOrangeDeep),
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: Column(
                              mainAxisAlignment: MainAxisAlignment.center,
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                for (final w in const [1.0, 0.8, 0.6])
                                  Padding(
                                    padding: const EdgeInsets.symmetric(vertical: 3),
                                    child: FractionallySizedBox(
                                      widthFactor: w,
                                      child: Container(
                                        height: 6,
                                        decoration: BoxDecoration(
                                          color: TastyColors.surfaceContainerHigh,
                                          borderRadius: TastyRadii.pillRadius,
                                        ),
                                      ),
                                    ),
                                  ),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ),
            ),
          ],
        ),
      ),
    );
  }
}
