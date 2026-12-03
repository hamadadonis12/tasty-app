import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import '../../l10n/app_localizations.dart';
import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

/// Reasons the API accepts, in the order a driver is most likely to need them.
const failureReasons = [
  'customer_unreachable',
  'wrong_address',
  'customer_refused',
  'unsafe_location',
  'other',
];

/// Reasons that need a photo of where the driver is (the server checks too).
const failureReasonsNeedingPhoto = {'customer_unreachable', 'wrong_address'};

Future<bool?> showFailedDeliverySheet(BuildContext context, DriverSession session) {
  return showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    backgroundColor: TastyColors.surfaceContainerLowest,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) => FailedDeliverySheet(session: session),
  );
}

/// "I can't hand this order over" (audit G-131).
///
/// The driver says why, adds a photo where it helps, and is released: the
/// server pays them for the trip, tells the customer, and says what to do
/// with the food. Whether "customer not reachable" is allowed yet (after the
/// wait at the door) is the server's decision; if it is too early its answer
/// says how long to keep trying.
class FailedDeliverySheet extends StatefulWidget {
  const FailedDeliverySheet({super.key, required this.session, this.picker});

  final DriverSession session;

  /// Stands in for the camera in tests.
  final Future<XFile?> Function()? picker;

  @override
  State<FailedDeliverySheet> createState() => _FailedDeliverySheetState();
}

class _FailedDeliverySheetState extends State<FailedDeliverySheet> {
  final _note = TextEditingController();
  String _reason = failureReasons.first;
  List<int>? _photo;
  String? _photoName;
  bool _sending = false;
  String? _error;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  String _label(AppLocalizations l, String reason) => switch (reason) {
    'customer_unreachable' => l.failedReasonUnreachable,
    'wrong_address' => l.failedReasonWrongAddress,
    'customer_refused' => l.failedReasonRefused,
    'unsafe_location' => l.failedReasonUnsafe,
    _ => l.failedReasonOther,
  };

  Future<void> _takePhoto() async {
    final cameraError = AppLocalizations.of(context).couldNotOpenCamera;
    final picker = widget.picker;
    XFile? file;
    try {
      file = picker != null
          ? await picker()
          : await ImagePicker().pickImage(source: ImageSource.camera, maxWidth: 1600, imageQuality: 80);
    } catch (_) {
      if (mounted) setState(() => _error = cameraError);
      return;
    }
    if (file == null) return;

    final name = file.name;
    final bytes = await file.readAsBytes();
    if (!mounted) return;
    setState(() {
      _photo = bytes;
      _photoName = name;
      _error = null;
    });
  }

  Future<void> _send() async {
    final l = AppLocalizations.of(context);

    if (failureReasonsNeedingPhoto.contains(_reason) && _photo == null) {
      setState(() => _error = l.failedPhotoNeeded);
      return;
    }

    setState(() {
      _sending = true;
      _error = null;
    });

    final report = await widget.session.reportFailedDelivery(
      reason: _reason,
      note: _note.text,
      photo: _photo,
      photoName: _photoName,
    );

    if (!mounted) return;

    if (report != null) {
      Navigator.of(context).pop(true);
      return;
    }

    setState(() {
      _sending = false;
      _error = widget.session.lastFailure?.message;
    });
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final waitUntil = widget.session.delivery?.unreachableAfter;

    return SafeArea(
      child: Padding(
        padding: EdgeInsets.only(
          left: DriverMetrics.pagePadding,
          right: DriverMetrics.pagePadding,
          top: 16,
          bottom: MediaQuery.of(context).viewInsets.bottom + 16,
        ),
        child: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(l.failedTitle, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.w700)),
              const SizedBox(height: 6),
              Text(l.failedIntro, style: const TextStyle(color: TastyColors.brandMute, height: 1.4)),
              const SizedBox(height: 12),
              for (final reason in failureReasons)
                ListTile(
                  key: Key('failed-reason-$reason'),
                  contentPadding: EdgeInsets.zero,
                  selected: _reason == reason,
                  leading: Icon(
                    _reason == reason ? Icons.radio_button_checked : Icons.radio_button_unchecked,
                  ),
                  title: Text(_label(l, reason)),
                  onTap: _sending ? null : () => setState(() => _reason = reason),
                ),
              if (_reason == 'customer_unreachable' && waitUntil != null && waitUntil.isAfter(DateTime.now())) ...[
                const SizedBox(height: 4),
                Text(
                  l.failedWaitUntil(TimeOfDay.fromDateTime(waitUntil.toLocal()).format(context)),
                  key: const Key('failed-wait'),
                  style: const TextStyle(color: TastyColors.brandMute),
                ),
              ],
              const SizedBox(height: 8),
              TextField(
                key: const Key('failed-note'),
                controller: _note,
                maxLength: 500,
                minLines: 1,
                maxLines: 3,
                decoration: InputDecoration(labelText: l.failedNote),
              ),
              OutlinedButton.icon(
                key: const Key('failed-photo'),
                onPressed: _sending ? null : _takePhoto,
                icon: Icon(_photo == null ? Icons.photo_camera_outlined : Icons.check),
                label: Text(_photo == null ? l.failedPhoto : l.failedPhotoAdded),
              ),
              if (_error != null) ...[
                const SizedBox(height: 12),
                DriverBanner(message: _error!, tone: BannerTone.error),
              ],
              const SizedBox(height: 16),
              DriverPrimaryAction(
                key: const Key('failed-submit'),
                label: l.failedSubmit,
                busy: _sending,
                onPressed: _sending ? null : _send,
              ),
              const SizedBox(height: 4),
              DriverSecondaryAction(
                label: l.notNow,
                onPressed: _sending ? null : () => Navigator.of(context).pop(false),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
