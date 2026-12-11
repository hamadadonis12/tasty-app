import 'dart:async';
import 'dart:convert';

import 'package:flutter_webrtc/flutter_webrtc.dart';

import 'call_media.dart';

/// The sound of a call through WebRTC (flutter_webrtc): the microphone, the
/// earpiece or speaker, and the connection between the two phones, direct
/// or through our relay. Encrypted end to end by WebRTC itself (DTLS-SRTP):
/// the relay passes it along and cannot listen.
///
/// Every few seconds the connection's own figures are read: when much of the
/// sound is lost or delayed, [QualityChanged] says so and the screen shows
/// "poor connection".
class WebRtcCallMedia implements CallMedia {
  WebRtcCallMedia({this.qualityEvery = const Duration(seconds: 3)});

  final Duration qualityEvery;

  final _events = StreamController<CallMediaEvent>.broadcast();
  RTCPeerConnection? _pc;
  MediaStream? _microphone;
  Timer? _quality;
  bool _remoteSet = false;
  final List<RTCIceCandidate> _early = [];
  bool _poor = false;
  int _lastLost = 0;
  int _lastReceived = 0;

  @override
  Stream<CallMediaEvent> get events => _events.stream;

  @override
  Future<void> open(List<Map<String, dynamic>> iceServers) async {
    try {
      _microphone = await navigator.mediaDevices.getUserMedia(<String, dynamic>{
        'audio': <String, dynamic>{
          'echoCancellation': true,
          'noiseSuppression': true,
          'autoGainControl': true,
        },
        'video': false,
      });
    } catch (_) {
      // Refused in the system settings, or never allowed.
      throw const CallMediaException('microphone');
    }

    final pc = await createPeerConnection(<String, dynamic>{
      'iceServers': iceServers,
      'sdpSemantics': 'unified-plan',
      // Gather candidates early: they are ready when the other side answers.
      'iceCandidatePoolSize': 2,
    });
    _pc = pc;

    for (final track in _microphone!.getAudioTracks()) {
      await pc.addTrack(track, _microphone!);
    }

    pc.onIceCandidate = (RTCIceCandidate candidate) {
      if (candidate.candidate == null || candidate.candidate!.isEmpty) return;
      _emit(LocalCandidate(jsonEncode(<String, dynamic>{
        'candidate': candidate.candidate,
        'sdpMid': candidate.sdpMid,
        'sdpMLineIndex': candidate.sdpMLineIndex,
      })));
    };

    pc.onConnectionState = (RTCPeerConnectionState state) {
      switch (state) {
        case RTCPeerConnectionState.RTCPeerConnectionStateConnected:
          _emit(const LinkChanged(MediaLink.connected));
        case RTCPeerConnectionState.RTCPeerConnectionStateDisconnected:
          _emit(const LinkChanged(MediaLink.disconnected));
        case RTCPeerConnectionState.RTCPeerConnectionStateFailed:
          _emit(const LinkChanged(MediaLink.failed));
        case RTCPeerConnectionState.RTCPeerConnectionStateClosed:
          _emit(const LinkChanged(MediaLink.closed));
        default:
          _emit(const LinkChanged(MediaLink.connecting));
      }
    };

    _quality = Timer.periodic(qualityEvery, (_) => unawaited(_checkQuality()));
  }

  @override
  Future<String> createOffer() async {
    final pc = _pc!;
    final offer = await pc.createOffer(<String, dynamic>{'offerToReceiveAudio': true, 'offerToReceiveVideo': false});
    await pc.setLocalDescription(offer);
    return jsonEncode(<String, dynamic>{'sdp': offer.sdp, 'type': offer.type});
  }

  @override
  Future<String> acceptOffer(String offer) async {
    final pc = _pc!;
    await pc.setRemoteDescription(_description(offer));
    await _remoteReady();
    final answer = await pc.createAnswer(<String, dynamic>{});
    await pc.setLocalDescription(answer);
    return jsonEncode(<String, dynamic>{'sdp': answer.sdp, 'type': answer.type});
  }

  @override
  Future<void> acceptAnswer(String answer) async {
    await _pc!.setRemoteDescription(_description(answer));
    await _remoteReady();
  }

  @override
  Future<void> addRemoteCandidate(String candidate) async {
    final map = jsonDecode(candidate);
    if (map is! Map) return;
    final ice = RTCIceCandidate(
      map['candidate'] as String?,
      map['sdpMid'] as String?,
      map['sdpMLineIndex'] is num ? (map['sdpMLineIndex'] as num).toInt() : null,
    );
    if (!_remoteSet) {
      _early.add(ice);
      return;
    }
    await _pc?.addCandidate(ice);
  }

  @override
  Future<void> setMuted(bool muted) async {
    for (final track in _microphone?.getAudioTracks() ?? const <MediaStreamTrack>[]) {
      track.enabled = !muted;
    }
  }

  @override
  Future<void> setSpeaker(bool on) => Helper.setSpeakerphoneOn(on);

  @override
  Future<void> close() async {
    _quality?.cancel();
    _quality = null;
    try {
      for (final track in _microphone?.getTracks() ?? const <MediaStreamTrack>[]) {
        await track.stop();
      }
      await _microphone?.dispose();
    } catch (_) {}
    _microphone = null;
    try {
      await _pc?.close();
      await _pc?.dispose();
    } catch (_) {}
    _pc = null;
    if (!_events.isClosed) await _events.close();
  }

  Future<void> _remoteReady() async {
    _remoteSet = true;
    final early = List<RTCIceCandidate>.of(_early);
    _early.clear();
    for (final ice in early) {
      await _pc?.addCandidate(ice);
    }
  }

  static RTCSessionDescription _description(String json) {
    final map = jsonDecode(json);
    if (map is! Map) throw const FormatException('Not a session description.');
    return RTCSessionDescription(map['sdp'] as String?, map['type'] as String?);
  }

  /// Poor: more than one packet in twelve lost since the last check, or a
  /// round trip over 600 ms.
  Future<void> _checkQuality() async {
    final pc = _pc;
    if (pc == null) return;
    try {
      var lost = 0;
      var received = 0;
      double? rtt;
      for (final report in await pc.getStats()) {
        final values = report.values;
        if (report.type == 'inbound-rtp' && values['kind'] == 'audio') {
          lost += (values['packetsLost'] as num?)?.toInt() ?? 0;
          received += (values['packetsReceived'] as num?)?.toInt() ?? 0;
        }
        if (report.type == 'candidate-pair' && values['state'] == 'succeeded' && values['currentRoundTripTime'] is num) {
          rtt = (values['currentRoundTripTime'] as num).toDouble();
        }
      }
      final newLost = lost - _lastLost;
      final newReceived = received - _lastReceived;
      _lastLost = lost;
      _lastReceived = received;
      final total = newLost + newReceived;
      final poor = (total > 20 && newLost * 12 > total) || (rtt != null && rtt > 0.6);
      if (poor != _poor) {
        _poor = poor;
        _emit(QualityChanged(poor: poor));
      }
    } catch (_) {
      // Figures unavailable for a moment: nothing to say.
    }
  }

  void _emit(CallMediaEvent event) {
    if (!_events.isClosed) _events.add(event);
  }
}
