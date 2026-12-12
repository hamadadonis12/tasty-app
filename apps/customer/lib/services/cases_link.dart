/// Opening My cases from a tapped push about a support case: a reply, or a
/// report or request that changed status (plan S2).
///
/// The same wait as [OrderLink]: the tap that launched the app arrives while
/// the splash is still playing, so the case is kept until Home is on screen,
/// then opened once.
class CasesLink {
  CasesLink();

  /// The app's one link. Tests make their own.
  static CasesLink instance = CasesLink();

  /// The push type the API sends when a case moves (`support.case_changed`).
  static const pushType = 'support.case_changed';

  void Function(String? caseId)? _opener;
  bool _waiting = false;
  String? _waitingCaseId;

  /// Whether a tapped case is waiting for Home.
  bool get hasPending => _waiting;

  /// Opens My cases for a tapped push about a case. False, and nothing
  /// opened, when the push is about something else.
  bool openFromPush(Map<String, String> data) {
    if (data['type'] != pushType) return false;
    final caseId = data['case_id'];
    open(caseId == null || caseId.isEmpty ? null : caseId);
    return true;
  }

  /// Open My cases now if Home is ready, or as soon as it is. Only the
  /// latest tap is kept.
  void open(String? caseId) {
    final opener = _opener;
    if (opener != null) {
      opener(caseId);
      return;
    }

    _waiting = true;
    _waitingCaseId = caseId;
  }

  /// Home is on screen and can open My cases: a case tapped earlier opens
  /// now.
  void attach(void Function(String? caseId) opener) {
    _opener = opener;

    if (_waiting) {
      final caseId = _waitingCaseId;
      _waiting = false;
      _waitingCaseId = null;
      opener(caseId);
    }
  }

  /// Home has gone; taps wait again.
  void detach(void Function(String? caseId) opener) {
    if (identical(_opener, opener)) _opener = null;
  }
}
