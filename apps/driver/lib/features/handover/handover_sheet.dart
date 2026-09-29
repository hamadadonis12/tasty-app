import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../ui/driver_ui.dart';
import '../session/driver_session.dart';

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
    isScrollControlled: true,
    backgroundColor: TastyColors.surfaceContainerLowest,
    shape: const RoundedRectangleBorder(
      borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
    ),
    builder: (_) => HandoverSheet(session: session),
  );
}

class HandoverSheet extends StatefulWidget {
  const HandoverSheet({super.key, required this.session});

  final DriverSession session;

  @override
  State<HandoverSheet> createState() => _HandoverSheetState();
}

class _HandoverSheetState extends State<HandoverSheet> {
  final _controller = TextEditingController();
  final _focus = FocusNode();
  bool _submitting = false;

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

    // Disabled for the duration, so a double tap cannot spend two of the
    // driver's limited attempts on one code.
    setState(() => _submitting = true);

    final accepted = await widget.session.submitHandoverCode(code);

    if (!mounted) return;

    setState(() => _submitting = false);

    if (accepted) {
      Navigator.of(context).pop();
      return;
    }

    // Cleared on failure so the next attempt starts from empty rather than
    // from a half-corrected wrong code.
    _controller.clear();
    _focus.requestFocus();
  }

  @override
  Widget build(BuildContext context) {
    final delivery = widget.session.delivery;
    final attemptsRemaining = delivery?.handover.attemptsRemaining;
    final locked = delivery?.handover.locked ?? false;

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
                child: const Text(
                  'Customer code',
                  style: TextStyle(fontSize: 22, fontWeight: FontWeight.w800),
                ),
              ),
              const SizedBox(height: 6),
              const Text(
                'Ask the customer to read out the code from their app, then enter it here.',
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

              TextField(
                key: const Key('handover-code-field'),
                controller: _controller,
                focusNode: _focus,
                enabled: !locked && !_submitting,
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
                    attemptsRemaining == 1 ? '1 attempt left' : '$attemptsRemaining attempts left',
                    textAlign: TextAlign.center,
                    style: TextStyle(
                      fontSize: 13,
                      color: attemptsRemaining <= 2 ? TastyColors.error : TastyColors.brandMute,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
              ],

              const SizedBox(height: 20),
              DriverPrimaryAction(
                key: const Key('handover-submit'),
                label: 'Confirm delivery',
                busy: _submitting || widget.session.isBusy,
                onPressed: locked ? null : _submit,
              ),
              const SizedBox(height: 4),
              DriverSecondaryAction(
                label: 'Not now',
                onPressed: _submitting ? null : () => Navigator.of(context).pop(),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
