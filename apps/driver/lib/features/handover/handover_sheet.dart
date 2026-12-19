import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import '../../domain/models/delivery_models.dart';
import '../../ui/driver_ui.dart';
import '../../ui/map_sheet.dart';
import '../session/driver_session.dart';
import 'failed_delivery_sheet.dart';
import '../../l10n/app_localizations.dart';

/// Ask the customer for their code and send it to the server.
///
/// The app never learns the correct value. There is no constant here, nothing
/// cached from a previous response, and no comparison - the digits go to the
/// backend and the backend answers. That is the whole difference from the old
/// build, where the expected code was compiled into the binary and anyone who
/// could read it could complete any delivery.
///
/// The entered code is never logged either. A four-digit secret survives a
/// near-miss, so recording an attempt's value would recreate exactly what the
/// hashing removes.
Future<void> showHandoverSheet(BuildContext context, DriverSession session) {
  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: false, // draws its own handle
    isScrollControlled: true,
    backgroundColor: TastyColors.surfaceContainerLowest,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) => HandoverSheet(session: session),
  );
}

class HandoverSheet extends StatefulWidget {
  const HandoverSheet({super.key, required this.session, this.picker});

  final DriverSession session;

  /// Takes the proof-of-delivery photo; the camera when not given. Tests
  /// give their own.
  final Future<XFile?> Function()? picker;

  @override
  State<HandoverSheet> createState() => _HandoverSheetState();
}

class _HandoverSheetState extends State<HandoverSheet> {
  final _controller = TextEditingController();
  final _focus = FocusNode();
  bool _submitting = false;
  bool _askedForHelp = false;
  bool _photographing = false;

  /// "I collected X FC in cash", ticked before the code on a cash order
  /// (staging report D3): the driver used to be asked nothing about the
  /// money, which only showed up later as cash "to hand in".
  bool _cashConfirmed = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _focus.requestFocus());
  }

  @override
  void dispose() {
    _controller.dispose();
    _focus.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    final code = _controller.text.trim();
    if (code.isEmpty || _submitting) return;
    if ((widget.session.delivery?.cashToCollectCentimes ?? 0) > 0 && !_cashConfirmed) return;

    // Disabled for the duration, so a double tap cannot spend two of the
    // driver's limited attempts on one code.
    setState(() => _submitting = true);

    final cashDue = widget.session.delivery?.cashToCollectCentimes ?? 0;
    final accepted = await widget.session.submitHandoverCode(
      code,
      cashCollectedCentimes: cashDue > 0 ? cashDue : null,
    );

    if (!mounted) return;

    setState(() => _submitting = false);

    // No signal: the code is kept and sent later (audit DA-17). Said plainly,
    // because the delivery is not confirmed until the server has checked it.
    if (accepted && widget.session.lastActionQueued) {
      final messenger = ScaffoldMessenger.maybeOf(context);
      final l = AppLocalizations.of(context);
      Navigator.of(context).pop();
      messenger?.showSnackBar(
        SnackBar(
          key: const Key('handover-saved'),
          content: Text(l.handoverCodeSaved),
          duration: const Duration(seconds: 8),
        ),
      );
      return;
    }

    if (accepted) {
      // Say it counted, and what it earned (audit NF-113): the server returns
      // the payout and the app used to drop it and jump straight home.
      final messenger = ScaffoldMessenger.maybeOf(context);
      final earned = widget.session.delivery?.payoutCentimes;
      final l = AppLocalizations.of(context);
      Navigator.of(context).pop();
      if (earned != null) {
        messenger?.showSnackBar(
          SnackBar(
            key: const Key('handover-earned'),
            content: Text(l.deliveredEarned(formatCdf(earned))),
            duration: const Duration(seconds: 6),
          ),
        );
      }
      return;
    }

    // Cleared on failure so the next attempt starts from empty rather than
    // from a half-corrected wrong code.
    _controller.clear();
    _focus.requestFocus();
  }

  /// Photograph the hand-over and send it (feature #41). True once the
  /// server has it.
  Future<bool> _takeProofPhoto() async {
    if (_photographing) return false;
    final cameraError = AppLocalizations.of(context).couldNotOpenCamera;
    final picker = widget.picker;
    setState(() => _photographing = true);

    XFile? file;
    try {
      file = picker != null
          ? await picker()
          : await ImagePicker().pickImage(source: ImageSource.camera, maxWidth: 1600, imageQuality: 80);
    } catch (_) {
      if (mounted) {
        setState(() => _photographing = false);
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(SnackBar(content: Text(cameraError)));
      }
      return false;
    }

    if (file == null) {
      if (mounted) setState(() => _photographing = false);
      return false;
    }

    final bytes = await file.readAsBytes();
    final sent = await widget.session.uploadProofPhoto(bytes, file.name);
    if (mounted) setState(() => _photographing = false);
    return sent;
  }

  /// Leave it at the door, as the customer asked: a photo, then done.
  Future<void> _leaveAtDoor() async {
    final taken = widget.session.delivery?.proof.photoTaken ?? false;
    if (!taken && !await _takeProofPhoto()) return;
    if (!mounted) return;

    setState(() => _submitting = true);
    final done = await widget.session.leaveAtDoor();
    if (!mounted) return;
    setState(() => _submitting = false);

    if (done) {
      final messenger = ScaffoldMessenger.maybeOf(context);
      final l = AppLocalizations.of(context);
      Navigator.of(context).pop();
      messenger?.showSnackBar(
        SnackBar(key: const Key('left-at-door-done'), content: Text(l.leftAtDoorDone)),
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final delivery = widget.session.delivery;
    final attemptsRemaining = widget.session.handoverAttemptsRemaining;
    final locked = delivery?.handover.locked ?? false;
    final proof = delivery?.proof ?? ProofState.none;
    // The server refuses the code until there is a photo where one is required.
    final needsPhoto = proof.photoRequired && !proof.photoTaken;
    // A cash order: the money first, then the code (report D3).
    final cashDue = delivery?.cashToCollectCentimes ?? 0;
    final cashText = formatMoney(cashDue, delivery?.currency ?? 'CDF');
    final needsCash = cashDue > 0 && !_cashConfirmed;

    return Padding(
      // Lifts the sheet above the keyboard, so the field and the button are
      // both reachable on a 320px phone at 2.0 text scale.
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Center(
                child: Container(
                  width: 44,
                  height: 4,
                  decoration: BoxDecoration(
                    color: TastyColors.brandLine,
                    borderRadius: BorderRadius.circular(2),
                  ),
                ),
              ),
              const SizedBox(height: 18),

              Semantics(
                header: true,
                child: Text(
                  l.customerCode,
                  style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
                ),
              ),
              const SizedBox(height: 6),
              Text(
                l.customerCodeIntro,
                style: TextStyle(color: TastyColors.brandMute, height: 1.4),
              ),
              const SizedBox(height: 20),

              if (widget.session.banner != null) ...[
                DriverBanner(
                  message: widget.session.banner!,
                  tone: BannerTone.error,
                  onDismiss: widget.session.clearBanner,
                ),
                const SizedBox(height: 16),
              ],

              /*
               * Proof of delivery (feature #41): a photo of the hand-over,
               * optional unless the server says this city needs one.
               */
              OutlinedButton.icon(
                key: const Key('handover-proof-photo'),
                onPressed: _photographing || _submitting ? null : _takeProofPhoto,
                icon: Icon(proof.photoTaken ? Icons.check_circle_outline : Icons.photo_camera_outlined),
                label: Text(
                  proof.photoTaken
                      ? l.proofPhotoTaken
                      : proof.photoRequired
                      ? l.proofPhotoRequired
                      : l.proofPhotoOptional,
                ),
              ),
              const SizedBox(height: 4),
              Text(
                l.proofPhotoPrivate,
                style: const TextStyle(fontSize: 12, color: TastyColors.brandMute),
              ),
              if (proof.canLeaveAtDoor) ...[
                const SizedBox(height: 12),
                Text(l.leaveAtDoorHint, style: const TextStyle(fontSize: 13, height: 1.35)),
                const SizedBox(height: 6),
                // Completes the delivery with no code, so it is a swipe: a
                // stray tap cannot do it (map-first redesign).
                SwipeToConfirm(
                  key: const Key('handover-leave-at-door'),
                  label: l.leaveAtDoor,
                  onConfirmed: _submitting || _photographing ? null : _leaveAtDoor,
                ),
              ],
              const SizedBox(height: 16),

              if (cashDue > 0) ...[
                Text(
                  l.cashCollectFirst(cashText),
                  key: const Key('handover-cash-hint'),
                  style: const TextStyle(fontSize: 14, height: 1.35, fontWeight: FontWeight.w600),
                ),
                CheckboxListTile(
                  key: const Key('handover-cash-collected'),
                  value: _cashConfirmed,
                  onChanged: locked || _submitting ? null : (value) => setState(() => _cashConfirmed = value ?? false),
                  title: Text(l.cashCollectedConfirm(cashText)),
                  controlAffinity: ListTileControlAffinity.leading,
                  contentPadding: EdgeInsets.zero,
                ),
                const SizedBox(height: 8),
              ],

              TextField(
                key: const Key('handover-code-field'),
                controller: _controller,
                focusNode: _focus,
                enabled: !locked && !_submitting && !needsCash,
                keyboardType: TextInputType.number,
                textAlign: TextAlign.center,
                maxLength: 8,
                inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                onSubmitted: (_) => _submit(),
                style: const TextStyle(
                  fontSize: 30,
                  fontWeight: FontWeight.w800,
                  letterSpacing: 10,
                ),
                decoration: const InputDecoration(
                  counterText: '',
                  hintText: '0000',
                  // Generous vertical padding so the large digits are never
                  // clipped when the system text scale is turned up.
                  contentPadding: EdgeInsets.symmetric(vertical: 20, horizontal: 16),
                  border: OutlineInputBorder(borderRadius: TastyRadii.mdRadius),
                ),
              ),

              if (attemptsRemaining != null && !locked) ...[
                const SizedBox(height: 6),
                Semantics(
                  liveRegion: true,
                  child: Text(
                    l.attemptsLeft(attemptsRemaining),
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      fontSize: 13,
                      color: attemptsRemaining <= 2 ? TastyColors.error : TastyColors.brandMute,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
              ],

              if (needsPhoto) ...[
                const SizedBox(height: 8),
                Text(
                  l.proofPhotoNeededFirst,
                  key: const Key('handover-photo-needed'),
                  textAlign: TextAlign.center,
                  style: const TextStyle(fontSize: 13, color: TastyColors.error, fontWeight: FontWeight.w600),
                ),
              ],
              const SizedBox(height: 20),
              DriverPrimaryAction(
                key: const Key('handover-submit'),
                label: l.confirmDelivery,
                busy: _submitting || widget.session.isBusy,
                onPressed: locked || needsPhoto || needsCash ? null : _submit,
              ),
              const SizedBox(height: 4),
              DriverSecondaryAction(
                label: l.notNow,
                onPressed: _submitting ? null : () => Navigator.of(context).pop(),
              ),

              /*
               * A way out when the code is locked, expired or the customer
               * cannot show it (audit NF-102). The driver used to be left
               * holding the food with a disabled button and no number.
               */
              const SizedBox(height: 12),
              const Divider(),
              Text(
                locked ? l.handoverStuckLocked : l.handoverStuck,
                textAlign: TextAlign.center,
                style: const TextStyle(fontSize: 13, color: TastyColors.brandMute),
              ),
              const SizedBox(height: 8),
              OutlinedButton.icon(
                key: const Key('handover-call-operations'),
                onPressed: () => callNumber(context, supportPhone),
                icon: const Icon(Icons.call),
                label: Text(l.callOperations),
              ),
              const SizedBox(height: 8),
              OutlinedButton.icon(
                key: const Key('handover-ask-help'),
                onPressed: _askedForHelp
                    ? null
                    : () async {
                        final ok = await widget.session.requestHelp(
                          reason: locked ? 'Handover code locked' : 'Customer cannot show the code',
                        );
                        if (mounted && ok) setState(() => _askedForHelp = true);
                      },
                icon: const Icon(Icons.support_agent),
                label: Text(
                  !_askedForHelp
                      ? l.askOperationsForHelp
                      : widget.session.lastActionQueued
                      ? l.pendingTitle
                      : l.helpRequested,
                ),
              ),

              // Nobody to hand it to (audit G-131): report it and be
              // released. Offered only when the server says it can be.
              if (widget.session.delivery?.canReportFailure ?? false) ...[
                const SizedBox(height: 8),
                OutlinedButton.icon(
                  key: const Key('handover-cannot-deliver'),
                  onPressed: _submitting
                      ? null
                      : () async {
                          final navigator = Navigator.of(context);
                          final reported = await showFailedDeliverySheet(context, widget.session);
                          if (reported == true && mounted) navigator.pop();
                        },
                  icon: const Icon(Icons.report_problem_outlined),
                  label: Text(l.cannotDeliver),
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}
