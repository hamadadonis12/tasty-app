import 'dart:async';

import 'package:flutter/material.dart';

import 'call_controller.dart';
import 'call_models.dart';

/// The words of the call screen, in the app's language. Each app fills them
/// from its own translations (customer: tr(); driver: AppLocalizations).
class CallWords {
  const CallWords({
    required this.calling,
    required this.isCalling,
    required this.connecting,
    required this.reconnecting,
    required this.poorNetwork,
    required this.noRelay,
    required this.privateNote,
    required this.answer,
    required this.decline,
    required this.mute,
    required this.unmute,
    required this.speaker,
    required this.hangUp,
    required this.close,
    required this.callByPhone,
    required this.ended,
    required this.someone,
  });

  /// "Calling {name}…"
  final String Function(String name) calling;

  /// "{name} is calling"
  final String Function(String name) isCalling;
  final String connecting;
  final String reconnecting;

  /// "Poor connection: the sound may cut out."
  final String poorNetwork;

  /// Shown while ringing when the relay is not set up on the server.
  final String noRelay;

  /// "Free call over the internet. Your number stays private."
  final String privateNote;
  final String answer;
  final String decline;
  final String mute;
  final String unmute;
  final String speaker;
  final String hangUp;
  final String close;
  final String callByPhone;

  /// Why the call ended, for the end screen ([refusal] is the server's own
  /// sentence when it refused the call).
  final String Function(CallEnd reason, String? refusal) ended;

  /// The other side when their first name is unknown ("Your driver").
  final String someone;
}

/// The call screen over whatever the app shows, whenever a call is on:
/// ringing, connecting, talking, or just ended.
///
/// Put in MaterialApp.builder so it covers every screen and survives
/// navigation. [phoneFallback] gives "Call by phone instead" on the end
/// screen of a call that could not be made, when the app has a number to
/// fall back on (the driver app); null otherwise.
class CallOverlay extends StatelessWidget {
  const CallOverlay({
    super.key,
    required this.controller,
    required this.words,
    required this.child,
    this.phoneFallback,
  });

  final CallController? controller;
  final CallWords Function(BuildContext context) words;
  final Widget child;
  final VoidCallback? Function()? phoneFallback;

  @override
  Widget build(BuildContext context) {
    final calls = controller;
    if (calls == null) return child;

    return ListenableBuilder(
      listenable: calls,
      child: child,
      builder: (context, child) => Stack(
        children: [
          child!,
          if (calls.phase != CallPhase.idle)
            Positioned.fill(
              child: CallScreen(controller: calls, words: words(context), phoneFallback: phoneFallback?.call()),
            ),
        ],
      ),
    );
  }
}

/// The call itself: who, where it stands, and the buttons.
class CallScreen extends StatefulWidget {
  const CallScreen({super.key, required this.controller, required this.words, this.phoneFallback});

  final CallController controller;
  final CallWords words;
  final VoidCallback? phoneFallback;

  @override
  State<CallScreen> createState() => _CallScreenState();

  /// mm:ss, or h:mm:ss past an hour.
  static String clockText(Duration d) {
    final minutes = (d.inMinutes % 60).toString().padLeft(2, '0');
    final seconds = (d.inSeconds % 60).toString().padLeft(2, '0');
    return d.inHours > 0 ? '${d.inHours}:$minutes:$seconds' : '$minutes:$seconds';
  }
}

class _CallScreenState extends State<CallScreen> {
  Timer? _clock;
  Timer? _closeLater;

  @override
  void initState() {
    super.initState();
    // The timer on screen.
    _clock = Timer.periodic(const Duration(seconds: 1), (_) {
      if (mounted && widget.controller.phase == CallPhase.connected) setState(() {});
    });
  }

  @override
  void didUpdateWidget(CallScreen oldWidget) {
    super.didUpdateWidget(oldWidget);
    _scheduleClose();
  }

  /// An ended call without anything left to do closes by itself.
  void _scheduleClose() {
    final calls = widget.controller;
    if (calls.phase != CallPhase.ended) {
      _closeLater?.cancel();
      _closeLater = null;
      return;
    }
    if (_closeLater != null || _offersPhone(calls.ended)) return;
    _closeLater = Timer(const Duration(seconds: 4), calls.dismiss);
  }

  bool _offersPhone(CallEnd? reason) =>
      widget.phoneFallback != null &&
      const {CallEnd.failed, CallEnd.unavailable, CallEnd.notAllowed, CallEnd.noAnswer, CallEnd.microphoneDenied}.contains(reason);

  @override
  void dispose() {
    _clock?.cancel();
    _closeLater?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final calls = widget.controller;
    final w = widget.words;
    final call = calls.call;
    final name = (call?.otherFirstName ?? '').isEmpty ? w.someone : call!.otherFirstName;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _scheduleClose();
    });

    final status = switch (calls.phase) {
      CallPhase.starting || CallPhase.ringingOut => w.calling(name),
      CallPhase.ringingIn => w.isCalling(name),
      CallPhase.connecting => w.connecting,
      CallPhase.reconnecting => w.reconnecting,
      CallPhase.connected => CallScreen.clockText(calls.elapsed),
      CallPhase.ended => w.ended(calls.ended ?? CallEnd.other, calls.refusal?.message),
      CallPhase.idle => '',
    };

    return Material(
      key: const Key('call-screen'),
      color: const Color(0xFF151515),
      child: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(24, 32, 24, 32),
          child: Column(
            children: [
              const Spacer(),
              CircleAvatar(
                radius: 48,
                backgroundColor: const Color(0xFFF5A623),
                child: Text(
                  name.characters.isEmpty ? '?' : name.characters.first.toUpperCase(),
                  style: const TextStyle(fontSize: 40, fontWeight: FontWeight.w800, color: Colors.white),
                ),
              ),
              const SizedBox(height: 20),
              Text(
                name,
                key: const Key('call-name'),
                style: const TextStyle(fontSize: 28, fontWeight: FontWeight.w800, color: Colors.white),
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 8),
              Semantics(
                liveRegion: true,
                child: Text(
                  status,
                  key: const Key('call-status'),
                  style: const TextStyle(fontSize: 17, color: Color(0xFFDDDDDD)),
                  textAlign: TextAlign.center,
                ),
              ),
              const SizedBox(height: 16),
              if (calls.busy && calls.poorNetwork) _Banner(key: const Key('call-poor-network'), text: w.poorNetwork),
              if ((calls.phase == CallPhase.ringingOut || calls.phase == CallPhase.connecting) && !calls.relayAvailable)
                _Banner(key: const Key('call-no-relay'), text: w.noRelay),
              if (calls.phase == CallPhase.ringingOut || calls.phase == CallPhase.ringingIn)
                Padding(
                  padding: const EdgeInsets.only(top: 8),
                  child: Text(w.privateNote, style: const TextStyle(fontSize: 13, color: Color(0xFFAAAAAA)), textAlign: TextAlign.center),
                ),
              const Spacer(flex: 2),
              _buttons(calls, w),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buttons(CallController calls, CallWords w) {
    if (calls.phase == CallPhase.ended) {
      final fallback = _offersPhone(calls.ended) ? widget.phoneFallback : null;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (fallback != null) ...[
            FilledButton.icon(
              key: const Key('call-by-phone'),
              onPressed: () {
                calls.dismiss();
                fallback();
              },
              icon: const Icon(Icons.phone),
              label: Text(w.callByPhone),
              style: FilledButton.styleFrom(minimumSize: const Size.fromHeight(52)),
            ),
            const SizedBox(height: 12),
          ],
          OutlinedButton(
            key: const Key('call-close'),
            onPressed: calls.dismiss,
            style: OutlinedButton.styleFrom(
              minimumSize: const Size.fromHeight(52),
              foregroundColor: Colors.white,
              side: const BorderSide(color: Color(0xFF777777)),
            ),
            child: Text(w.close),
          ),
        ],
      );
    }

    if (calls.phase == CallPhase.ringingIn) {
      return Row(
        mainAxisAlignment: MainAxisAlignment.spaceEvenly,
        children: [
          _RoundButton(key: const Key('call-decline'), icon: Icons.call_end, label: w.decline, color: const Color(0xFFD32F2F), onPressed: calls.decline),
          _RoundButton(key: const Key('call-answer'), icon: Icons.call, label: w.answer, color: const Color(0xFF2E7D32), onPressed: calls.accept),
        ],
      );
    }

    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceEvenly,
      children: [
        _RoundButton(
          key: const Key('call-mute'),
          icon: calls.muted ? Icons.mic_off : Icons.mic,
          label: calls.muted ? w.unmute : w.mute,
          color: calls.muted ? Colors.white : const Color(0xFF3A3A3A),
          iconColor: calls.muted ? Colors.black : Colors.white,
          onPressed: () => calls.setMuted(!calls.muted),
        ),
        _RoundButton(key: const Key('call-hang-up'), icon: Icons.call_end, label: w.hangUp, color: const Color(0xFFD32F2F), onPressed: calls.hangUp),
        _RoundButton(
          key: const Key('call-speaker'),
          icon: calls.speakerOn ? Icons.volume_up : Icons.volume_down,
          label: w.speaker,
          color: calls.speakerOn ? Colors.white : const Color(0xFF3A3A3A),
          iconColor: calls.speakerOn ? Colors.black : Colors.white,
          onPressed: () => calls.setSpeaker(!calls.speakerOn),
        ),
      ],
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({super.key, required this.text});

  final String text;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.only(top: 8),
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
      decoration: BoxDecoration(color: const Color(0xFF5D4200), borderRadius: BorderRadius.circular(12)),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.signal_cellular_alt_1_bar, color: Color(0xFFFFD27A), size: 18),
          const SizedBox(width: 8),
          Flexible(child: Text(text, style: const TextStyle(color: Color(0xFFFFE7B3), fontSize: 14))),
        ],
      ),
    );
  }
}

class _RoundButton extends StatelessWidget {
  const _RoundButton({
    super.key,
    required this.icon,
    required this.label,
    required this.color,
    required this.onPressed,
    this.iconColor = Colors.white,
  });

  final IconData icon;
  final String label;
  final Color color;
  final Color iconColor;
  final Future<void> Function() onPressed;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      button: true,
      label: label,
      excludeSemantics: true,
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          SizedBox.square(
            dimension: 72,
            child: Material(
              color: color,
              shape: const CircleBorder(),
              child: InkWell(
                customBorder: const CircleBorder(),
                onTap: () => unawaited(onPressed()),
                child: Icon(icon, color: iconColor, size: 32),
              ),
            ),
          ),
          const SizedBox(height: 8),
          Text(label, style: const TextStyle(color: Colors.white, fontSize: 13)),
        ],
      ),
    );
  }
}
