/// The sound of a call: microphone, speaker and the connection between the
/// two phones (WebRTC). [WebRtcCallMedia] is the real one; tests use a fake.
abstract class CallMedia {
  /// What happens on the connection.
  Stream<CallMediaEvent> get events;

  /// Opens the microphone and prepares a connection through [iceServers].
  /// Throws [CallMediaException] when the microphone is not allowed.
  Future<void> open(List<Map<String, dynamic>> iceServers);

  /// The caller's opening message (an SDP offer, as JSON).
  Future<String> createOffer();

  /// Answers the caller's offer; returns the answer (as JSON).
  Future<String> acceptOffer(String offer);

  Future<void> acceptAnswer(String answer);

  /// A network candidate from the other phone. Kept until the other phone's
  /// offer or answer is in, if it comes first.
  Future<void> addRemoteCandidate(String candidate);

  Future<void> setMuted(bool muted);

  Future<void> setSpeaker(bool on);

  Future<void> close();
}

sealed class CallMediaEvent {
  const CallMediaEvent();
}

/// A network candidate of this phone, to send to the other one.
class LocalCandidate extends CallMediaEvent {
  const LocalCandidate(this.payload);
  final String payload;
}

/// The state of the connection between the two phones.
class LinkChanged extends CallMediaEvent {
  const LinkChanged(this.state);
  final MediaLink state;
}

/// Whether the sound is getting through badly (loss, long delays).
class QualityChanged extends CallMediaEvent {
  const QualityChanged({required this.poor});
  final bool poor;
}

enum MediaLink { connecting, connected, disconnected, failed, closed }

class CallMediaException implements Exception {
  const CallMediaException(this.reason);

  /// 'microphone' when the microphone was refused, otherwise 'media'.
  final String reason;

  @override
  String toString() => 'CallMediaException($reason)';
}
