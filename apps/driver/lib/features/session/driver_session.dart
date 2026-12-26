import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../app/app_config.dart';
import '../../app/app_version.dart';
import '../../core/api_error.dart';
import '../../core/result.dart';
import '../../data/pending_action_store.dart';
import '../../domain/models/pending_action.dart';
import '../../domain/models/delivery_models.dart';
import '../../domain/models/driver_models.dart';
import '../../domain/models/driver_ops_models.dart';
import '../../domain/repositories/driver_repository.dart';
import '../../services/location_service.dart';
import '../../services/realtime_synchroniser.dart';
import '../../app/locale_controller.dart';
import '../../services/analytics.dart';

enum AuthState { unknown, signedOut, signedIn, sessionExpired }

/// What the app is doing, and what the server last said.
///
/// Every piece of delivery state here came from a response. Nothing is
/// predicted, and no action optimistically advances a stage - if a request
/// succeeds the app takes the stage from its response, and if it fails the
/// screen stays where the server last put it.
class DriverSession extends ChangeNotifier {
  DriverSession({
    required DriverRepository repository,
    required LocationService locationService,
    required this.config,
    RealtimeSynchroniser? synchroniser,
    PendingActionStore? pendingActionStore,
    String Function()? idempotencyKeys,
    DateTime Function()? clock,
    this.pollingEnabled = true,
    this.locationInterval = const Duration(seconds: 45),
  }) : _repository = repository,
       _locationService = locationService,
       _pendingStore = pendingActionStore ?? InMemoryPendingActionStore(),
       _newIdempotencyKey = idempotencyKeys ?? _defaultKeys,
       _clock = clock ?? DateTime.now {
    _sync =
        synchroniser ??
        RealtimeSynchroniser(
          repository: repository,
          onEvents: _onRealtimeEvents,
          onLiveEvent: _onLiveEvent,
          onStatusChanged: _onSyncStatus,
          isIdle: () => !isOnline && delivery == null,
          // The live-update socket (G-20), found through the feed. Not in
          // widget tests, which run no poller at all (see [pollingEnabled]).
          liveApiBaseUrl: pollingEnabled && config.liveUpdates ? config.apiBaseUrl : null,
        );
  }

  final DriverRepository _repository;
  final LocationService _locationService;
  final PendingActionStore _pendingStore;
  final AppConfig config;

  /// Whether signing in starts the realtime poller.
  ///
  /// Off in widget tests. The poller holds a periodic timer, and Flutter's
  /// test binding fails any test that finishes with one outstanding - a
  /// failure that says nothing about the screen under test. Behaviour around
  /// polling is covered directly in the synchroniser's own tests.
  final bool pollingEnabled;

  /// How often a position is sent while the driver is online.
  ///
  /// Comfortably inside the backend's 90-second freshness window. Reporting
  /// only on going online left a driver stale after a minute and a half:
  /// dispatch correctly skipped them while the app showed "Online — waiting
  /// for an order", which looks exactly like the system being broken. Found by
  /// running the app against the real backend rather than by any unit test.
  final Duration locationInterval;

  final String Function() _newIdempotencyKey;
  final DateTime Function() _clock;

  late final RealtimeSynchroniser _sync;

  AuthState _authState = AuthState.unknown;
  DriverProfile? _profile;
  DriverActivity? _activity;
  List<DispatchOffer> _offers = const [];
  LocationReading? _location;
  SyncStatus _syncStatus = SyncStatus.idle;
  Timer? _locationTimer;
  EarningsSummary? _earnings;
  List<DeliveryHistoryEntry> _history = const [];
  int _historyPage = 1;
  bool _historyHasMore = false;
  bool _loadingMoreHistory = false;

  bool _busy = false;
  String? _banner;
  ApiFailure? _lastFailure;

  AuthState get authState => _authState;

  DriverProfile? get profile => _profile;

  DriverActivity? get activity => _activity;

  ActiveDelivery? get delivery => _activity?.delivery;

  final Set<String> _seenEnded = {};

  ({String deliveryId, int left, ActiveDelivery basedOn})? _attemptsLeft;

  /// Tries left for the handover code: the latest the server said.
  ///
  /// A refused code's count is newer than the delivery loaded before it, so
  /// it wins until the delivery is loaded again; then the server's own
  /// figure does. This used to keep the lower of the two for good, so one
  /// stale "0" (staging report D2) stayed on screen even after the server
  /// said 5 - or after an administrator unlocked the code.
  int? get handoverAttemptsRemaining {
    final current = delivery;
    if (current == null) return null;
    final latest = _attemptsLeft;
    if (latest != null && latest.deliveryId == current.id && identical(latest.basedOn, current)) {
      return latest.left;
    }
    return current.handover.attemptsRemaining;
  }

  /// A delivery taken away recently, until the driver closes the notice
  /// (audit DA-08).
  EndedDelivery? get endedNotice {
    final ended = _activity?.ended;
    if (ended == null || _seenEnded.contains(ended.id)) return null;
    return ended;
  }

  void dismissEnded() {
    final ended = _activity?.ended;
    if (ended == null) return;
    _seenEnded.add(ended.id);
    notifyListeners();
  }

  /// The stage to render. Always the server's, never a guess.
  DeliveryStage get stage => _activity?.stage ?? DeliveryStage.offline;

  List<DispatchOffer> get offers => _offers;

  DispatchOffer? get pendingOffer {
    final live = _offers.where((o) => !o.hasExpired(_clock())).toList();
    return live.isEmpty ? null : live.first;
  }

  LocationReading? get location => _location;

  SyncStatus get syncStatus => _syncStatus;

  EarningsSummary? get earnings => _earnings;

  List<DeliveryHistoryEntry> get history => _history;

  /// Whether an older page may exist.
  bool get historyHasMore => _historyHasMore;

  bool get loadingMoreHistory => _loadingMoreHistory;

  /// True while a write is running.
  ///
  /// The UI disables its primary action on this, which is what stops a double
  /// tap becoming two requests. The idempotency key covers the retry that
  /// still gets through.
  bool get isBusy => _busy;

  /// A short sentence explaining what just happened - an offer taken by
  /// someone else, a code refused. Always the backend's wording.
  String? get banner => _banner;

  ApiFailure? get lastFailure => _lastFailure;

  bool get isOnline => _profile?.isOnline ?? false;

  bool _updateRequired = false;

  /// The server no longer serves this version; the shell asks for an update.
  bool get updateRequired => _updateRequired;

  bool get canWork => _profile?.kycStatus.permitsWork ?? false;

  bool get hasFreshLocation => _profile?.location?.isFresh ?? false;

  bool get isUsingSimulatedLocation => _location?.position?.isSimulated ?? false;

  // ------------------------------------------------- location permission --

  LocationAccess? _locationAccess;
  bool _locationExplainerDismissed = false;
  bool _disposed = false;

  /// Positions for the home map while offline, kept on the phone.
  StreamSubscription<DriverPosition>? _mapStream;

  /// The app is on screen (not put away in the background).
  bool _onScreen = true;

  /// Whether the phone lets the app read the position, as last checked
  /// (without a prompt). Null before the first check.
  LocationAccess? get locationAccess => _locationAccess;

  /// Show the screen that explains why the location is needed, before the
  /// phone's own prompt: a driver who can work, who has not allowed it yet,
  /// and who has not already said "not now" this time.
  bool get needsLocationExplainer =>
      canWork && _locationAccess == LocationAccess.notAsked && !_locationExplainerDismissed;

  /// "Not now" on the explainer. The home screen still says location is
  /// needed, with a button that asks again.
  void dismissLocationExplainer() {
    _locationExplainerDismissed = true;
    notifyListeners();
  }

  /// The phone's own prompt, after the explainer. Allowed: the map finds the
  /// driver straight away.
  Future<void> requestLocationAccess() async {
    _locationExplainerDismissed = true;
    try {
      _locationAccess = await _locationService.requestAccess();
    } catch (_) {
      _locationAccess = LocationAccess.unknown;
    }
    if (_locationAccess == LocationAccess.granted) await _readPositionForMap();
    _syncMapStream();
    if (!_disposed) notifyListeners();
  }

  /// Whatever stops the position being read, fixed the one way it can be:
  /// the prompt when the app may still ask, the phone's settings when it may
  /// not or location is switched off, otherwise a fresh reading.
  Future<void> fixLocation() async {
    final availability = _location?.availability;
    if (_locationAccess == LocationAccess.serviceOff || availability == LocationAvailability.serviceDisabled) {
      await _locationService.openSettings(LocationAvailability.serviceDisabled);
      return;
    }
    if (_locationAccess == LocationAccess.deniedForever ||
        availability == LocationAvailability.permissionDeniedForever) {
      await _locationService.openSettings(LocationAvailability.permissionDeniedForever);
      return;
    }
    if (_locationAccess == LocationAccess.notAsked || availability == LocationAvailability.permissionDenied) {
      await requestLocationAccess();
      if (_locationAccess == LocationAccess.granted && isOnline) await updateLocation();
      return;
    }
    await updateLocation();
  }

  /// Centre the map on the driver: a new reading, sent to the server only
  /// when online (it is reported only while working).
  Future<void> locateOnMap() async {
    await _checkLocationAccess();
    if (isOnline) {
      await _captureLocation();
    } else {
      await _readPositionForMap();
    }
    _syncMapStream();
    if (!_disposed) notifyListeners();
  }

  Future<void> _checkLocationAccess() async {
    try {
      _locationAccess = await _locationService.access();
    } catch (_) {
      _locationAccess = LocationAccess.unknown;
    }
  }

  /*
   * Where the driver is, for the map on the home screen while offline.
   *
   * Read on the phone and kept on the phone: nothing is sent to the server
   * until the driver goes online, so being off shift is still not being
   * tracked. Only when location is already allowed, so this never shows
   * the phone's prompt by surprise. It used to be read only on going
   * online, which left the home map saying "Your position is not known
   * yet" for every driver who had just opened the app.
   */
  Future<void> _readPositionForMap() async {
    if (_locationAccess != LocationAccess.granted || isOnline) return;
    final reading = await _locationService.current();
    // Gone online meanwhile: that reading is newer, and was reported.
    if (isOnline || _authState != AuthState.signedIn) return;
    _location = reading;
  }

  /// The checks above, after signing in or coming back to the app, without
  /// holding up the screen: a first fix can take several seconds.
  void _refreshLocationForMap() {
    unawaited(() async {
      await _checkLocationAccess();
      await _readPositionForMap();
      _syncMapStream();
      if (!_disposed) notifyListeners();
    }());
  }

  /*
   * Keep the driver's dot moving on the home map while offline.
   *
   * Only while signed in, offline, on screen and with location allowed.
   * Online, the reporting stream in [_updateLocationReporting] takes over;
   * put away, it stops, so nothing runs in the background off shift.
   */
  void _syncMapStream() {
    final wanted =
        !_disposed &&
        _onScreen &&
        _authState == AuthState.signedIn &&
        !isOnline &&
        _locationAccess == LocationAccess.granted;
    if (!wanted) {
      unawaited(_mapStream?.cancel());
      _mapStream = null;
      return;
    }
    _mapStream ??= _locationService.watchOnScreen().listen(_onMovedOffline);
  }

  void _onMovedOffline(DriverPosition position) {
    if (isOnline || _authState != AuthState.signedIn || _disposed) return;
    _location = LocationReading(availability: LocationAvailability.ready, position: position);
    notifyListeners();
  }

  /// The app was put away: stop the offline map positions until it is back
  /// (see [reconnect]).
  void appPaused() {
    _onScreen = false;
    _syncMapStream();
  }

  // ------------------------------------------------- waiting for a signal --

  List<PendingAction> _pending = const [];
  bool _sendingPending = false;
  bool _lastActionQueued = false;
  Timer? _pendingRetry;

  /// How long a kept action stays worth sending. Older ones are dropped when
  /// the queue is read back: a stage change from yesterday is no longer the
  /// driver's intention, and the server would refuse it anyway.
  static const pendingActionLifetime = Duration(hours: 3);

  /// Actions tapped with no signal, oldest first, waiting to be sent in that
  /// order (audit DA-17). The stage on screen stays the server's until they
  /// are; these only say what will be asked for.
  List<PendingAction> get pendingActions => _pending;

  List<PendingAction> pendingActionsFor(String deliveryId) =>
      _pending.where((a) => a.deliveryId == deliveryId).toList();

  /// True while the kept actions are being sent.
  bool get isSendingPending => _sendingPending;

  /// Whether the last action the driver took was kept for later rather than
  /// answered by the server - so a screen says "waiting to be sent", not
  /// "done".
  bool get lastActionQueued => _lastActionQueued;

  // -------------------------------------------------- two-step sign-in --

  String? _twoFactorChallenge;

  /// The password was right and the account has two-step sign-in on (audit
  /// DA-18): the sign-in screen asks for the code from the authenticator app.
  bool get needsTwoStepCode => _twoFactorChallenge != null;

  /// Whether the heartbeat that keeps the driver dispatchable is running.
  ///
  /// Exposed so a test can hold this app to its promise that handing the
  /// driving over to Google Maps does not quietly end TastyLife's tracking.
  bool get isReportingLocation => _locationTimer != null;

  // ---------------------------------------------------------------- session --

  /// Try to pick up an existing session on launch.
  Future<void> restore() async {
    // An app the server no longer serves stops here, with a clear message
    // rather than failing in strange ways later (audit G-116). No answer -
    // no signal - lets the driver carry on.
    try {
      final check = await _repository.updateRequired(appVersion);
      if (check.valueOrNull == true) {
        _updateRequired = true;
        _authState = AuthState.signedOut;
        notifyListeners();
        return;
      }
    } catch (_) {
      // Never a reason to keep a driver off the road.
    }

    await _checkStoredSignIn();
  }

  bool _waitingForSignal = false;
  Timer? _signalRetry;
  int _signalRetries = 0;

  /// A stored sign-in could not be checked because nothing answered: no
  /// signal at launch (audits DA-05, RM-49). The driver is still signed in;
  /// the splash says so and it is tried again, here and whenever the app
  /// comes back to the foreground.
  bool get waitingForSignal => _waitingForSignal;

  /// The waits between tries while [waitingForSignal], the last repeated.
  static const signalRetryDelays = [Duration(seconds: 5), Duration(seconds: 10), Duration(seconds: 20), Duration(seconds: 30)];

  /// Try the stored sign-in again now: the "Try again" button, and the app
  /// coming back to the foreground.
  Future<void> retryStoredSignIn() async {
    if (!_waitingForSignal) return;
    _signalRetry?.cancel();
    _signalRetry = null;
    await _checkStoredSignIn();
  }

  Future<void> _checkStoredSignIn() async {
    Result<DriverProfile> result;

    try {
      result = await _repository.profile();

      // A failure that could be the network is tried again at once before
      // waiting longer.
      for (final wait in const [Duration(seconds: 1), Duration(seconds: 3)]) {
        final failure = result.failureOrNull;
        if (failure == null || !failure.code.isRetryable) break;
        await Future<void>.delayed(wait);
        result = await _repository.profile();
      }
    } catch (_) {
      // Secure storage or a platform channel failed: the sign-in screen, not
      // a splash screen for ever (audit NF-105).
      _stopWaitingForSignal();
      _authState = AuthState.signedOut;
      notifyListeners();
      return;
    }

    await result.fold(
      (profile) async {
        _stopWaitingForSignal();
        // An app reopened while already online resumes the heartbeat inside,
        // or the driver silently goes stale a minute and a half later.
        await _enterSession(profile);
      },
      (failure) async {
        /*
         * Nothing answered, or the server could not: the sign-in is kept
         * and checked again later (RM-49). Only the server saying the
         * sign-in is no good - or there being none on the phone - is a
         * sign-in screen. It used to be the sign-in screen either way, so a
         * driver who opened the app in a dead zone appeared signed out.
         */
        if (failure.code.isRetryable) {
          _waitForSignal();
          return;
        }
        _stopWaitingForSignal();
        _authState = AuthState.signedOut;
      },
    );

    notifyListeners();
  }

  void _waitForSignal() {
    _waitingForSignal = true;
    _signalRetry?.cancel();
    _signalRetry = null;
    if (!pollingEnabled) return;

    final wait = signalRetryDelays[_signalRetries.clamp(0, signalRetryDelays.length - 1)];
    _signalRetries++;
    _signalRetry = Timer(wait, () => unawaited(retryStoredSignIn()));
  }

  void _stopWaitingForSignal() {
    _waitingForSignal = false;
    _signalRetries = 0;
    _signalRetry?.cancel();
    _signalRetry = null;
  }

  /// The application id waiting for its code (audit DA-20).
  String? _applicationId;
  String? _applicationPhone;

  /// Apply to drive. True when a code was sent.
  /// Ask for a code to set a new password (audit NF-106). Returns the code
  /// only where codes are simulated; null otherwise, and on failure.
  Future<({bool ok, String? code})> forgotPassword(String phone) async {
    final result = await _repository.forgotPassword(phone);
    return result.fold((code) {
      _banner = null;
      notifyListeners();
      return (ok: true, code: code);
    }, (failure) {
      _fail(failure);
      return (ok: false, code: null);
    });
  }

  Future<bool> resetPassword({required String phone, required String code, required String password}) async {
    final result = await _repository.resetPassword(phone: phone, code: code, password: password);
    return result.fold((_) {
      _banner = null;
      notifyListeners();
      return true;
    }, (failure) {
      _fail(failure);
      return false;
    });
  }

  Future<bool> beginSignup(DriverApplication application) async {
    return _guard(whenBusy: false, () async {
      final result = await _repository.beginSignup(application);
      return result.fold((applicationId) async {
        _applicationId = applicationId;
        _applicationPhone = application.phone;
        _banner = null;
        Analytics.instance.track(AnalyticsEvent.signUpCodeSent, {'vehicle': application.vehicleType});
        return true;
      }, (failure) async {
        _fail(failure);
        return false;
      });
    });
  }

  /// The code from the text message: signs the new driver in, at the
  /// "being verified" stage, ready to send their documents.
  Future<bool> completeSignup(String code) async {
    final applicationId = _applicationId;
    final phone = _applicationPhone;
    if (applicationId == null || phone == null) return false;

    return _guard(whenBusy: false, () async {
      final result = await _repository.completeSignup(phone: phone, code: code, applicationId: applicationId);
      return result.fold((profile) async {
        _profile = profile;
        _authState = AuthState.signedIn;
        _banner = null;
        _applicationId = null;
        Analytics.instance.track(AnalyticsEvent.signUpComplete);
        await _refreshAuthoritativeState();
        _startPolling();
        return true;
      }, (failure) async {
        _fail(failure);
        return false;
      });
    });
  }

  Future<Result<List<DriverDocumentStatus>>> documents() => _repository.documents();

  /// The driver terms in force (tracker G-121).
  Future<Result<DriverAgreement?>> agreement() => _repository.agreement();

  /// Accept the version shown, then read the profile again so the
  /// dashboard stops asking.
  Future<Result<void>> acceptAgreement(String version) async {
    final result = await _repository.acceptAgreement(version);
    if (result.isSuccess) {
      Analytics.instance.track(AnalyticsEvent.agreementAccepted);
      await _refreshProfile();
      notifyListeners();
    }
    return result;
  }

  Future<Result<PayoutAccountSummary>> payoutAccount() => _repository.payoutAccount();

  Future<Result<PayoutAccountSummary>> submitPayoutAccount(PayoutAccountInput input) async {
    final result = await _repository.submitPayoutAccount(input, idempotencyKey: _newIdempotencyKey());
    if (result.isSuccess) Analytics.instance.track(AnalyticsEvent.payoutAdded);
    return result;
  }

  Future<Result<DriverDocumentStatus>> uploadDocument(String type, List<int> bytes, String filename) async {
    final result = await _repository.uploadDocument(type, bytes, filename);
    if (result.isSuccess) Analytics.instance.track(AnalyticsEvent.documentsUploaded, {'document': type});
    return result;
  }

  Future<bool> signIn({required String identifier, required String password}) async {
    return _guard(whenBusy: false, () async {
      final result = await _repository.login(
        identifier: identifier,
        password: password,
        deviceName: 'tastylife-driver',
      );

      return result.fold(
        (profile) async {
          _banner = null;
          await _enterSession(profile);
          return true;
        },
        (failure) async {
          /*
           * Two-step sign-in is on for this account (audit DA-18). Not an
           * error: the screen asks for the code, and the password is not
           * asked for again unless the challenge runs out.
           */
          if (failure.code == ApiErrorCode.twoFactorRequired) {
            final challenge = failure.details['challenge'];
            if (challenge is String && challenge.isNotEmpty) {
              _twoFactorChallenge = challenge;
              _banner = null;
              return false;
            }
          }

          // A wrong password is a message on the form, not "your session
          // has ended" (audit NF-104): there was no session yet.
          if (failure.code.endsSession) {
            _lastFailure = failure;
            _banner = failure.message;
            return false;
          }

          _fail(failure);
          return false;
        },
      );
    });
  }

  /// The code from the authenticator app, or a recovery code (audit DA-18).
  Future<bool> submitTwoStepCode(String code) async {
    final challenge = _twoFactorChallenge;
    final typed = code.trim();
    if (challenge == null || typed.isEmpty) return false;

    return _guard(whenBusy: false, () async {
      final result = await _repository.answerTwoFactor(challenge: challenge, code: typed);

      return result.fold(
        (profile) async {
          _banner = null;
          await _enterSession(profile);
          return true;
        },
        (failure) async {
          _lastFailure = failure;

          // Run out of time or tries: the password has to be entered again,
          // and the server's sentence says so.
          if (failure.code.endsSession) {
            _twoFactorChallenge = null;
            _banner = failure.message;
            return false;
          }

          // A wrong code: the server names the field ("That code is not
          // correct."), and the driver may try again.
          final detail = failure.details['code'];
          _banner = detail is List && detail.isNotEmpty ? detail.first.toString() : failure.message;
          return false;
        },
      );
    });
  }

  /// Back to the password, from the code step.
  void cancelTwoStep() {
    _twoFactorChallenge = null;
    _banner = null;
    notifyListeners();
  }

  /*
   * Everything that follows a sign-in, whichever way it came: a stored token,
   * a password, or a password and a code. All of them have to do the same
   * things; when only one did, a freshly signed-in online driver went stale
   * after ninety seconds because the heartbeat was started on restore only.
   */
  Future<void> _enterSession(DriverProfile profile) async {
    _profile = profile;
    _authState = AuthState.signedIn;
    _twoFactorChallenge = null;

    // Anything this driver tapped with no signal before the app closed.
    await _loadPending();

    await _refreshAuthoritativeState();
    _startPolling();
    // The cash held, for the "Hand in cash" banner (B2).
    unawaited(refreshCash());
    unawaited(refreshShifts());
    unawaited(refreshNotices());

    if (profile.isOnline) {
      await _captureLocation();
      _updateLocationReporting(true);
    }

    // The map finds the driver while offline too, and the explainer knows
    // whether location was ever allowed.
    _refreshLocationForMap();

    await _sendPending();
  }

  Future<void> signOut() async {
    _sync.stop();
    await _repository.logout();
    _resetToSignedOut(AuthState.signedOut);
    notifyListeners();
  }

  // ----------------------------------------------------------- availability --

  Future<void> setOnline(bool online) async {
    await _guard(whenBusy: false, () async {
      // A position before going online, so the driver is dispatchable the
      // moment they are marked available rather than a poll later.
      if (online) await _captureLocation();

      /*
       * No position, no going online (audit DA-14). The driver used to show
       * as online and simply never be sent an order. The card below says why
       * and how to fix it.
       */
      if (online && _location?.position == null && (_profile?.location?.isFresh != true)) {
        _banner = LocaleController.strings().locationNeededToGoOnline;
        notifyListeners();
        return false;
      }

      final result = await _repository.setAvailability(online: online);

      await result.fold((profile) async {
        _profile = profile;
        _banner = null;
        // Start or stop the heartbeat that keeps the driver dispatchable.
        _updateLocationReporting(profile.isOnline);
        // Back to the normal pace at once: the feed was read slowly while
        // off shift (DA-12), and the first offer should not wait for it.
        if (profile.isOnline) _sync.wake();
        Analytics.instance.track(profile.isOnline ? AnalyticsEvent.goOnline : AnalyticsEvent.goOffline);
        await _refreshAuthoritativeState();
      }, (failure) async {
        _fail(failure);
        // New terms to accept (tracker G-121): read the profile again so the
        // dashboard shows them.
        if (failure.details['agreement_required'] == true) {
          await _refreshProfile();
          notifyListeners();
        }
      });

      return true;
    });
  }

  /// Open the phone's location settings when the app cannot fix it itself.
  Future<bool> openLocationSettings() async {
    final availability = _location?.availability;
    if (availability == null) return false;
    return _locationService.openSettings(availability);
  }

  /// Read the device position and report it.
  Future<void> updateLocation() async {
    await _captureLocation();
    notifyListeners();
  }

  /// Start or stop the heartbeat that keeps the driver dispatchable.
  ///
  /// Only while online. Collecting a position from someone who is off shift
  /// would be tracking them for no operational reason, so the timer is
  /// cancelled rather than merely ignored.
  void _updateLocationReporting(bool online) {
    _locationTimer?.cancel();
    _locationTimer = null;
    unawaited(_positionStream?.cancel());
    _positionStream = null;
    // Offline, the home map keeps its own on-phone positions; online, the
    // reporting stream below replaces them.
    _syncMapStream();

    if (!online || !pollingEnabled) return;

    // Positions while moving, also with another app on screen (DA-07);
    // the timer below still covers a driver standing still.
    _positionStream = _locationService.watch().listen(_onMoved);

    _locationTimer = Timer.periodic(locationInterval, (_) async {
      if (_authState != AuthState.signedIn || !isOnline) {
        _updateLocationReporting(false);
        return;
      }

      await _captureLocation();
      notifyListeners();
    });
  }

  StreamSubscription<DriverPosition>? _positionStream;
  DateTime? _lastReported;

  /// Sends a moving position: every 10 seconds on a delivery, so the
  /// customer's map moves smoothly (audit NF-107), and every 30 while waiting.
  Future<void> _onMoved(DriverPosition position) async {
    final now = _clock();
    final gap = delivery != null ? const Duration(seconds: 10) : const Duration(seconds: 30);
    if (_lastReported != null && now.difference(_lastReported!) < gap) return;
    if (_authState != AuthState.signedIn || !isOnline) return;

    _lastReported = now;
    _location = LocationReading(availability: LocationAvailability.ready, position: position);
    final result = await _repository.reportLocation(
      lat: position.lat,
      lng: position.lng,
      accuracyMetres: position.accuracyMetres,
      madeUpBySoftware: position.madeUpBySoftware,
    );
    result.fold((status) {
      final profile = _profile;
      if (profile != null) _profile = profile.withLocation(status);
      notifyListeners();
    }, (_) {});
  }

  Future<void> _captureLocation() async {
    final reading = await _locationService.current();
    _location = reading;

    final position = reading.position;
    if (position == null) return;

    final result = await _repository.reportLocation(
      lat: position.lat,
      lng: position.lng,
      accuracyMetres: position.accuracyMetres,
      madeUpBySoftware: position.madeUpBySoftware,
    );

    // The server's view of freshness is what dispatch uses. Its answer to
    // the report carries it, so no second request is made each time
    // (audit NF-107).
    result.fold((status) {
      final profile = _profile;
      if (profile != null) _profile = profile.withLocation(status);
    }, (_) {});
  }

  // ----------------------------------------------------------------- offers --

  /// A push arrived while the app is open (a new offer, a cancelled
  /// delivery): ask the server now rather than at the next poll.
  Future<void> refreshFromPush() async {
    await _refreshAuthoritativeState();
    await refreshOffers();
  }

  Future<void> refreshOffers() async {
    final result = await _repository.offers();

    result.fold((offers) => _offers = offers, (failure) => _fail(failure, silent: true));

    notifyListeners();
  }

  Future<bool> acceptOffer(DispatchOffer offer) async {
    return _guard(whenBusy: false, () async {
      final result = await _repository.acceptOffer(
        offer.id,
        // One key per attempt at *this* offer, generated once, so a retry of
        // the same tap replays rather than repeating.
        idempotencyKey: _newIdempotencyKey(),
      );

      return result.fold(
        (delivery) async {
          _offers = const [];
          _banner = null;
          Analytics.instance.track(AnalyticsEvent.offerAccepted, {'offer_id': offer.id, 'grouped': offer.isGrouped});
          await _refreshAuthoritativeState();
          return true;
        },
        (failure) async {
          _fail(failure);

          // Lost, expired or no longer eligible: the offer is gone and the
          // driver goes back to idle rather than staring at a dead card.
          if (failure.code.endsOffer) {
            _offers = const [];
            await _refreshAuthoritativeState();
          }

          return false;
        },
      );
    });
  }

  Future<void> declineOffer(DispatchOffer offer) async {
    await _guard(whenBusy: false, () async {
      final result = await _repository.declineOffer(offer.id, idempotencyKey: _newIdempotencyKey());

      result.fold((_) => _banner = null, (failure) => _fail(failure));
      if (result.isSuccess) Analytics.instance.track(AnalyticsEvent.offerDeclined, {'offer_id': offer.id, 'grouped': offer.isGrouped});

      _offers = _offers.where((o) => o.id != offer.id).toList();
      await _refreshAuthoritativeState();

      return true;
    });
  }

  /// Drop offers whose deadline has passed.
  ///
  /// The countdown reaching zero is not the app deciding anything - the offer
  /// is already gone server-side, and this only stops the screen showing a
  /// card that cannot be accepted.
  void dropExpiredOffers() {
    final now = _clock();
    final live = _offers.where((o) => !o.hasExpired(now)).toList();

    if (live.length == _offers.length) return;

    _offers = live;
    _banner = LocaleController.strings().offerExpired;
    notifyListeners();
  }

  // --------------------------------------------------------------- delivery --

  Future<bool> advance(DeliveryStage toStage) async {
    final current = delivery;
    if (current == null) return false;

    return _guard(whenBusy: false, () async {
      _lastActionQueued = false;

      // One key per tap, kept with the action if it has to wait, so the
      // server recognises it however many times it is sent (audit DA-17).
      final action = PendingAction(
        key: _newIdempotencyKey(),
        kind: PendingActionKind.advance,
        deliveryId: current.id,
        toStage: toStage,
        label: current.primaryAction,
        queuedAt: _clock(),
      );

      // Behind actions still waiting: in line after them, so the server
      // receives them in the order they were tapped.
      if (_pending.isNotEmpty) {
        await _enqueue(action);
        return true;
      }

      final result = await _repository.advance(
        current.id,
        toStage: toStage,
        idempotencyKey: action.key,
      );

      return result.fold(
        (updated) async {
          final several = _carryingSeveral;
          _applyDelivery(current.id, updated);
          _banner = null;
          if (several) await _refreshAuthoritativeState();
          return true;
        },
        (failure) async {
          // No answer at all: kept on the phone and sent when the signal
          // returns, rather than lost (audit DA-17).
          if (failure.code == ApiErrorCode.network) {
            await _enqueue(action);
            return true;
          }

          _fail(failure);

          // The server refused, which usually means our picture is out of
          // date - an admin cancelled it, or another request already moved it.
          // Re-reading is the only way back to the truth.
          await _refreshAuthoritativeState();
          return false;
        },
      );
    });
  }

  /// Ask operations for help with the current delivery (audit NF-102). The
  /// server's reply is shown as the banner either way.
  Future<bool> requestHelp({String? reason}) async {
    final current = delivery;
    if (current == null) return false;

    _lastActionQueued = false;
    final action = PendingAction(
      key: _newIdempotencyKey(),
      kind: PendingActionKind.help,
      deliveryId: current.id,
      reason: reason,
      queuedAt: _clock(),
    );

    if (_pending.isNotEmpty) {
      await _enqueue(action);
      notifyListeners();
      return true;
    }

    final result = await _repository.requestHelp(current.id, reason: reason, idempotencyKey: action.key);
    return result.fold((message) async {
      _banner = message.isEmpty ? null : message;
      notifyListeners();
      return true;
    }, (failure) async {
      // Kept and sent when the signal returns (audit DA-17): a driver stuck
      // at a door with no signal is the case this button exists for.
      if (failure.code == ApiErrorCode.network) {
        await _enqueue(action);
        notifyListeners();
        return true;
      }

      _fail(failure);
      notifyListeners();
      return false;
    });
  }

  /// The handover failed: report it, with a photo where it helps (audit
  /// G-131). On success the delivery is over for this driver - the server
  /// releases them and says what to do with the food, which is shown as the
  /// banner - and the screen goes back to waiting for the next order.
  ///
  /// Not queued without signal like a help request: the server checks how
  /// long the driver has waited at the door, and a report sent later would
  /// be judged against the wrong time. The driver is told to try again.
  Future<FailedDeliveryReport?> reportFailedDelivery({
    required String reason,
    String? note,
    List<int>? photo,
    String? photoName,
  }) async {
    final current = delivery;
    if (current == null) return null;

    final result = await _repository.reportFailedDelivery(
      current.id,
      reason: reason,
      note: note,
      photo: photo,
      photoName: photoName,
    );

    return result.fold((report) async {
      _banner = report.message.isEmpty ? null : report.message;
      await _refreshAuthoritativeState();
      notifyListeners();
      return report;
    }, (failure) async {
      _fail(failure);
      notifyListeners();
      return null;
    });
  }

  /// A photo of the hand-over (feature #41). True once the server has it;
  /// it strips the photo's location data and keeps it private.
  Future<bool> uploadProofPhoto(List<int> bytes, String filename) async {
    final current = delivery;
    if (current == null) return false;

    final result = await _repository.uploadProofPhoto(current.id, bytes, filename);

    return result.fold(
      (updated) {
        _applyDelivery(current.id, updated);
        _banner = null;
        notifyListeners();
        return true;
      },
      (failure) {
        _fail(failure);
        notifyListeners();
        return false;
      },
    );
  }

  /// Leave the order at the door, as the customer asked (feature #41). The
  /// server needs the photo first and nothing left to collect in cash.
  Future<bool> leaveAtDoor() async {
    final current = delivery;
    if (current == null) return false;

    return _guard(whenBusy: false, () async {
      _lastActionQueued = false;
      final result = await _repository.leaveAtDoor(current.id, idempotencyKey: _newIdempotencyKey());

      return result.fold(
        (completed) async {
          _applyDelivery(current.id, completed);
          _banner = null;
          await refreshEarnings();
          return true;
        },
        (failure) async {
          _fail(failure);
          return false;
        },
      );
    });
  }

  /// [cashCollectedCentimes]: what the driver confirmed taking at the door
  /// for a cash order (staging report D3); the server checks it matches.
  Future<bool> submitHandoverCode(String code, {int? cashCollectedCentimes}) async {
    final current = delivery;
    if (current == null) return false;

    return _guard(whenBusy: false, () async {
      _lastActionQueued = false;

      /*
       * The code goes with a key (audit DA-17). If its answer is lost it is
       * kept and sent again with the same key, and cannot complete the
       * delivery twice. Only a success is ever replayed by the server, so a
       * wrong code sent again still counts as a try.
       */
      final action = PendingAction(
        key: _newIdempotencyKey(),
        kind: PendingActionKind.handover,
        deliveryId: current.id,
        code: code,
        cashCollectedCentimes: cashCollectedCentimes,
        queuedAt: _clock(),
      );

      if (_pending.isNotEmpty) {
        await _enqueue(action);
        return true;
      }

      final result = await _repository.verifyHandover(
        current.id,
        code: code,
        idempotencyKey: action.key,
        cashCollectedCentimes: cashCollectedCentimes,
      );

      return result.fold(
        (completed) async {
          final several = _carryingSeveral;
          _applyDelivery(current.id, completed);
          _banner = null;
          if (several) await _refreshAuthoritativeState();

          // Earnings are re-read from the ledger rather than added up here, so
          // the figure shown is the one the backend recorded.
          await refreshEarnings();
          return true;
        },
        (failure) async {
          if (failure.code == ApiErrorCode.network) {
            await _enqueue(action);
            return true;
          }

          // The server says how many tries are left with every wrong code
          // (audit DA-11); the sheet used to keep showing the old number.
          final left = failure.details['attempts_remaining'];
          final shown = delivery;
          if (left is int && shown != null) {
            _attemptsLeft = (deliveryId: current.id, left: left, basedOn: shown);
          }

          _fail(failure);

          if (failure.code == ApiErrorCode.handoverLocked) {
            await _refreshAuthoritativeState();
          }

          return false;
        },
      );
    });
  }

  // ------------------------------------------------- waiting for a signal --

  /// Take a delivery the server returned, if it is still the one on screen.
  void _applyDelivery(String deliveryId, ActiveDelivery updated) {
    final current = delivery;
    if (current != null && current.id != deliveryId) return;
    if (updated.stage == DeliveryStage.delivered && current?.stage != DeliveryStage.delivered) {
      Analytics.instance.track(AnalyticsEvent.deliveryCompleted, {'delivery_id': deliveryId});
    }

    _activityWrites++;
    // The other orders on the trip stay listed until the server is asked
    // again (grouped deliveries, G-124).
    _activity = DriverActivity(
      stage: updated.stage,
      stageLabel: updated.stageLabel,
      delivery: updated,
      alsoCarrying: _activity?.alsoCarrying ?? const [],
      // Still open to a second order until the food is collected: a step
      // towards the restaurant must not stop the app asking for offers.
      groupedOffersPossible: (_activity?.groupedOffersPossible ?? false) &&
          const {DeliveryStage.assigned, DeliveryStage.toRestaurant, DeliveryStage.atRestaurant}.contains(updated.stage),
    );
  }

  /// Carrying more than one order (G-124): after a step on one, ask the
  /// server which to show next - a driver who collected the first order is
  /// sent to collect the second before leaving the restaurant.
  bool get _carryingSeveral => (_activity?.alsoCarrying.isNotEmpty ?? false);

  Future<void> _enqueue(PendingAction action) async {
    _pending = [..._pending, action];
    _lastActionQueued = true;
    // Not an error: being out of signal is normal in this job. The delivery
    // screen lists what is waiting instead.
    _banner = null;
    await _savePending();
    _schedulePendingRetry();
  }

  Future<void> _loadPending() async {
    final driverId = _profile?.id;
    if (driverId == null) return;

    final oldest = _clock().subtract(pendingActionLifetime);
    final saved = (await _pendingStore.read(driverId)).where((a) => a.queuedAt.isAfter(oldest)).toList();
    final known = saved.map((a) => a.key).toSet();

    _pending = [...saved, ..._pending.where((a) => !known.contains(a.key))];
    await _savePending();
  }

  Future<void> _savePending() async {
    final driverId = _profile?.id;
    if (driverId == null) return;
    await _pendingStore.write(driverId, _pending);
  }

  /// Send what is waiting now - the "try now" button, and the tests.
  Future<void> sendPendingActions() => _sendPending();

  /*
   * Send the kept actions, oldest first, one at a time (audit DA-17).
   *
   * Each goes with the key it was given when tapped, so an action that
   * reached the server but whose answer was lost is answered again rather
   * than carried out twice. An action leaves the queue only when the server
   * has answered it:
   * - no answer, or a server in trouble: it stays, in its place, and the
   *   rest wait behind it, so the order is never changed;
   * - refused: the server's picture has moved on (an administrator
   *   reassigned the delivery, a wrong code). It is dropped with every later
   *   action for the same delivery, which depended on it, and the driver is
   *   told why.
   */
  Future<void> _sendPending() async {
    if (_sendingPending || _pending.isEmpty || _authState != AuthState.signedIn) return;

    _sendingPending = true;
    notifyListeners();

    var answered = false;
    var delivered = false;

    try {
      while (_pending.isNotEmpty && _authState == AuthState.signedIn) {
        final action = _pending.first;
        final failure = await _sendOne(action);

        if (failure == null) {
          answered = true;
          if (action.kind == PendingActionKind.handover) delivered = true;
          _pending = _pending.where((a) => a.key != action.key).toList();
          await _savePending();
          continue;
        }

        if (failure.code.endsSession) {
          // Kept on the phone for this driver's next sign-in.
          _fail(failure);
          break;
        }

        if (failure.code.isRetryable) break;

        answered = true;
        _pending = _pending.where((a) => a.deliveryId != action.deliveryId).toList();
        await _savePending();
        _lastFailure = failure;
        _banner = LocaleController.strings().pendingActionRefused(failure.message);
      }
    } finally {
      _sendingPending = false;
    }

    if (_pending.isEmpty) {
      _pendingRetry?.cancel();
      _pendingRetry = null;
    } else {
      _schedulePendingRetry();
    }

    if (answered && _authState == AuthState.signedIn) {
      await _refreshAuthoritativeState();
      if (delivered) await refreshEarnings();
    }

    notifyListeners();
  }

  /// One kept action; null when the server accepted it.
  Future<ApiFailure?> _sendOne(PendingAction action) async {
    if (action.kind == PendingActionKind.advance) {
      final stage = action.toStage;
      if (stage == null) return null;
      final result = await _repository.advance(action.deliveryId, toStage: stage, idempotencyKey: action.key);
      return result.fold<ApiFailure?>((updated) {
        _applyDelivery(action.deliveryId, updated);
        return null;
      }, (failure) => failure);
    }

    if (action.kind == PendingActionKind.handover) {
      final code = action.code;
      if (code == null) return null;
      final result = await _repository.verifyHandover(
        action.deliveryId,
        code: code,
        idempotencyKey: action.key,
        cashCollectedCentimes: action.cashCollectedCentimes,
      );
      return result.fold<ApiFailure?>((completed) {
        _applyDelivery(action.deliveryId, completed);
        return null;
      }, (failure) {
        final left = failure.details['attempts_remaining'];
        final shown = delivery;
        if (left is int && shown != null) _attemptsLeft = (deliveryId: action.deliveryId, left: left, basedOn: shown);
        return failure;
      });
    }

    final result = await _repository.requestHelp(
      action.deliveryId,
      reason: action.reason,
      idempotencyKey: action.key,
    );
    return result.fold<ApiFailure?>((message) {
      if (message.isNotEmpty) _banner = message;
      return null;
    }, (failure) => failure);
  }

  /// Try again every so often while something waits, besides when the
  /// realtime feed reconnects. Not in widget tests (see [pollingEnabled]).
  void _schedulePendingRetry() {
    if (!pollingEnabled || _pending.isEmpty || _pendingRetry != null) return;
    _pendingRetry = Timer.periodic(const Duration(seconds: 15), (_) => unawaited(_sendPending()));
  }

  // --------------------------------------------------------------- earnings --

  bool _earningsFailed = false;
  String _earningsPeriod = 'today';
  int _earningsRequests = 0;

  /// The last earnings load failed: the screen says so instead of showing
  /// "0 CDF", which read as having earned nothing (audit DA-13).
  bool get earningsFailed => _earningsFailed;

  /// The period the earnings screen shows: today, week or month.
  String get earningsPeriod => _earningsPeriod;

  /// Load the earnings for [period], or for the period already shown.
  ///
  /// A delivery completing reloads the period the driver is looking at; it
  /// used to switch the figures back to today under a "This week" button
  /// (RM-49). Only the latest request counts, so a slow answer for the
  /// period the driver just left cannot replace the one they chose.
  Future<void> refreshEarnings({String? period}) async {
    if (period != null && period != _earningsPeriod) {
      _earningsPeriod = period;
      // Not the old period's figures under the new period's name.
      _earnings = null;
      _earningsFailed = false;
      notifyListeners();
    }

    // The cash held changes with the same deliveries (enterprise gaps B2).
    unawaited(refreshCash());
    unawaited(refreshShifts());
    unawaited(refreshNotices());

    final request = ++_earningsRequests;
    final result = await _repository.earnings(period: _earningsPeriod);
    if (request != _earningsRequests) return;

    result.fold((summary) {
      _earnings = summary;
      _earningsFailed = false;
    }, (f) {
      _earnings = null;
      _earningsFailed = true;
      _fail(f, silent: true);
    });
    notifyListeners();
  }

  // ------------------------------------------------- cash and demand (B2) --

  CashStatus? _cash;
  int _cashRequests = 0;

  /// The cash held against the city's limit (`GET /driver/cash`). Null until
  /// loaded, and after a failed load: the banner is then left out rather
  /// than guessed.
  CashStatus? get cashStatus => _cash;

  /// Reload the cash status. Done with every earnings load (cash changes
  /// with each delivery paid in cash) and when the home screen is pulled.
  Future<void> refreshCash() async {
    if (_authState != AuthState.signedIn) return;
    final request = ++_cashRequests;
    final result = await _repository.cashStatus();
    if (request != _cashRequests || _disposed) return;

    result.fold<void>((status) {
      _cash = status;
    }, (_) {
      _cash = null;
    });
    notifyListeners();
  }

  DriverShiftSchedule? _shifts;
  int _shiftRequests = 0;

  /// The shifts the driver's fleet booked. Null until loaded and after a
  /// failed load (the card is then left out); empty for TastyLife drivers.
  DriverShiftSchedule? get shiftSchedule => _shifts;

  /// Reload the shifts, with the cash status.
  Future<void> refreshShifts() async {
    if (_authState != AuthState.signedIn) return;
    final request = ++_shiftRequests;
    final result = await _repository.shifts();
    if (request != _shiftRequests || _disposed) return;

    result.fold<void>((schedule) {
      _shifts = schedule;
    }, (_) {
      _shifts = null;
    });
    notifyListeners();
  }

  /// Ask the company to give a shift away or for a day off. Null when it
  /// worked; otherwise the server's sentence to show.
  Future<String?> askShiftChange({required ShiftRequestKind kind, String? shiftId, String? day, String? note}) async {
    final result = await _repository.askShiftChange(kind: kind, shiftId: shiftId, day: day, note: note);
    if (_disposed) return null;
    final error = result.fold<String?>((_) => null, (failure) => failure.message.isEmpty ? null : failure.message);
    if (result.isSuccess) await refreshShifts();
    return result.isSuccess ? null : (error ?? '');
  }

  /// Take back a request the company has not answered yet.
  Future<void> withdrawShiftRequest(String id) async {
    await _repository.withdrawShiftRequest(id);
    if (_disposed) return;
    await refreshShifts();
  }

  List<DriverNotice>? _notices;
  int _noticeRequests = 0;

  /// The inbox: the company's messages, answers to requests, cash recorded.
  /// Null until loaded.
  List<DriverNotice>? get notices => _notices;

  /// Lines not read yet, for the dot on the bell.
  int get unreadNotices => _notices?.where((n) => !n.read).length ?? 0;

  Future<void> refreshNotices() async {
    if (_authState != AuthState.signedIn) return;
    final request = ++_noticeRequests;
    final result = await _repository.notices();
    if (request != _noticeRequests || _disposed) return;
    result.fold<void>((list) => _notices = list, (_) {});
    notifyListeners();
  }

  Future<void> markNoticesRead() async {
    if (unreadNotices == 0) return;
    await _repository.markNoticesRead();
    if (_disposed) return;
    await refreshNotices();
  }

  DemandMap? _demand;
  bool _showDemand = false;
  bool _demandFailed = false;
  Timer? _demandTimer;
  int _demandRequests = 0;

  /// Busy areas of the city, while the driver has the layer switched on.
  DemandMap? get demandMap => _showDemand ? _demand : null;

  /// The busy-areas layer is on (the button on the home map).
  bool get showDemand => _showDemand;

  /// The last load of busy areas failed.
  bool get demandFailed => _demandFailed;

  /// Switch the busy-areas layer on or off. On, the map is loaded now and
  /// again as often as the server works it out (every few minutes); off,
  /// nothing more is asked.
  Future<void> setShowDemand(bool show) async {
    if (show == _showDemand) return;
    _showDemand = show;
    _demandTimer?.cancel();
    _demandTimer = null;
    // Off, the old map is forgotten: switched on again later, it is read
    // afresh rather than shown as if it were current.
    if (!show) {
      _demand = null;
      _demandFailed = false;
    }
    notifyListeners();
    if (show) await refreshDemand();
  }

  Future<void> refreshDemand() async {
    if (!_showDemand || _authState != AuthState.signedIn) return;
    final request = ++_demandRequests;
    final result = await _repository.demandMap();
    if (request != _demandRequests || _disposed || !_showDemand) return;

    result.fold<void>((map) {
      _demand = map;
      _demandFailed = false;
    }, (_) {
      _demandFailed = true;
    });

    _demandTimer?.cancel();
    _demandTimer = null;
    // Not in widget tests, which run no timers (see [pollingEnabled]).
    if (pollingEnabled) {
      final seconds = (_demand?.refreshSeconds ?? 180).clamp(60, 900).toInt();
      _demandTimer = Timer(Duration(seconds: seconds), () => unawaited(refreshDemand()));
    }
    notifyListeners();
  }

  bool _historyFailed = false;

  /// The delivery history could not be loaded. Saying "no deliveries yet" to
  /// a driver with hundreds of them reads as lost pay.
  bool get historyFailed => _historyFailed && _history.isEmpty;

  Future<void> refreshHistory() async {
    final result = await _repository.history();
    result.fold((entries) {
      _history = entries;
      _historyPage = 1;
      _historyHasMore = entries.length >= historyPageSize;
      _historyFailed = false;
    }, (f) {
      _historyFailed = true;
      _fail(f, silent: true);
    });
    notifyListeners();
  }

  /// The next page of past deliveries (audit NF-114). Only the latest 25 used
  /// to be reachable, so older trips - and disputes about them - were not.
  Future<void> loadMoreHistory() async {
    if (!_historyHasMore || _loadingMoreHistory) return;
    _loadingMoreHistory = true;
    notifyListeners();

    final result = await _repository.history(page: _historyPage + 1);
    result.fold((entries) {
      final known = _history.map((e) => e.id).toSet();
      _history = [..._history, ...entries.where((e) => !known.contains(e.id))];
      _historyPage++;
      _historyHasMore = entries.length >= historyPageSize;
    }, (f) => _fail(f, silent: true));

    _loadingMoreHistory = false;
    notifyListeners();
  }

  // --------------------------------------------------------------- realtime --

  Future<void>? _refreshing;
  int _activityWrites = 0;
  bool _refreshAgain = false;

  /// Refetch everything the server owns.
  ///
  /// Called on sign-in, after any action the server refused, and on reconnect.
  /// Events say *that* something changed; this is what finds out what it is.
  ///
  /// One at a time (audit NF-111): overlapping refreshes let a slow, older
  /// answer overwrite a newer one - flipping back to the home screen just
  /// after Accept. A request made while one runs queues exactly one more.
  Future<void> _refreshAuthoritativeState() {
    final running = _refreshing;
    if (running != null) {
      _refreshAgain = true;
      return running;
    }

    final run = () async {
      do {
        _refreshAgain = false;
        await _refreshOnce();
      } while (_refreshAgain);
    }();

    final tracked = run.whenComplete(() => _refreshing = null);
    _refreshing = tracked;
    return tracked;
  }

  Future<void> _refreshOnce() async {
    await _refreshProfile();

    final before = _activityWrites;
    final activity = await _repository.currentActivity();
    activity.fold((value) {
      // An action answered while this was in flight is newer than this
      // answer; the queued refresh will fetch the state after it.
      if (_activityWrites == before) {
        _activity = value;
      } else {
        _refreshAgain = true;
      }
    }, (f) => _fail(f, silent: true));

    // Offers only matter when there is nothing in progress - or when the
    // server says a second order may still be offered (G-124).
    if (delivery == null || (_activity?.groupedOffersPossible ?? false)) {
      await refreshOffers();
    } else {
      _offers = const [];
    }

    notifyListeners();
  }

  Future<void> _refreshProfile() async {
    final result = await _repository.profile();
    result.fold((value) => _profile = value, (f) => _fail(f, silent: true));
  }

  /// Refetch after a disconnection, whatever happened while we were away.
  ///
  /// Also sends a position, and re-arms the heartbeat.
  ///
  /// Both matter after the driver has been in Google Maps. Neither platform
  /// runs this isolate's timers while the app is suspended, so an online
  /// driver can come back with a location the server considers stale - and a
  /// stale driver is skipped by dispatch, which looks like the app being
  /// broken rather than the phone having been asleep. Waiting out the next
  /// interval would leave that gap open for as long as the interval is.
  Future<void> reconnect() async {
    _onScreen = true;
    // What was tapped while away goes first, in order, then the state after it.
    await _sendPending();
    await _refreshAuthoritativeState();
    _startPolling();
    // Pulled down, or back from another app: the cash held and the busy
    // areas too (B2).
    unawaited(refreshCash());
    unawaited(refreshShifts());
    unawaited(refreshNotices());
    if (_showDemand) unawaited(refreshDemand());

    if (_authState == AuthState.signedIn && isOnline) {
      _updateLocationReporting(true);
      await _captureLocation();
      notifyListeners();
    } else if (_authState == AuthState.signedIn) {
      // Back from the phone's settings, perhaps with location now allowed.
      _refreshLocationForMap();
    }
  }

  void _startPolling() {
    if (!pollingEnabled) return;
    _sync.start();
  }

  /// In-app calls (docs/ops/in-app-calls.md, features/calls): told when a
  /// call event arrives on the feed. Null in tests and without calls.
  static void Function()? onCallEvents;

  /// The chat with the customer (docs/ops/order-chat.md, features/chat):
  /// told about chat events from the socket. Set by the chat screen while
  /// it is open.
  static void Function(String type, Map<String, dynamic> data)? onChatEvent;

  void _onLiveEvent(String type, Map<String, dynamic> data) {
    if (!type.startsWith('chat.') && !type.startsWith('order_chat.')) return;
    onChatEvent?.call(type, data);
    // A new message changes the unread count on the delivery's Message
    // button: the delivery is read again.
    if (type == 'chat.message') unawaited(_refreshAuthoritativeState());
  }

  void _onRealtimeEvents(Set<String> types) {
    // A call ringing, answered or ended says nothing about deliveries.
    if (types.any((type) => type.startsWith('call.'))) onCallEvents?.call();
    if (types.every((type) => type.startsWith('call.'))) return;

    // Deliberately coarse: any of these means the server's picture has moved,
    // and the cheapest correct response is to ask it again rather than try to
    // apply a payload we were careful not to trust.
    unawaited(_refreshAuthoritativeState());
  }

  /// Handle one batch synchronously. Used by tests, which should not have to
  /// race a fire-and-forget refresh.
  @visibleForTesting
  Future<void> handleRealtimeEvents(Set<String> types) => _refreshAuthoritativeState();

  void _onSyncStatus(SyncStatus status) {
    _syncStatus = status;
    notifyListeners();

    // The feed answered: the signal is back, so whatever waited is sent now
    // rather than at the next retry (audit DA-17).
    if (status == SyncStatus.connected && _pending.isNotEmpty) unawaited(_sendPending());
  }

  // ------------------------------------------------------------------ misc --

  /// The API client saw a response that ends the session.
  ///
  /// Routed here so the decision lives in one place: any call, from any
  /// screen, that comes back unauthenticated or suspended puts the driver on
  /// the sign-in screen rather than leaving them tapping a dead UI.
  void handleSessionEnded() {
    if (_authState != AuthState.signedIn) return;

    _sync.stop();
    _resetToSignedOut(AuthState.sessionExpired);
    notifyListeners();
  }

  void clearBanner() {
    if (_banner == null) return;
    _banner = null;
    notifyListeners();
  }

  /// Run a write, refusing to start a second one while the first is in flight.
  ///
  /// This is what makes a double tap harmless: the second call returns
  /// [whenBusy] without reaching the network. The idempotency key covers the
  /// other case, a retry that does reach the server because the first response
  /// was lost.
  ///
  /// [whenBusy] is required rather than defaulted to null: an earlier version
  /// returned `null as T`, which is fine for a `Future<void>` and throws a
  /// TypeError for a `Future<bool>` - so the double-tap guard would have crashed
  /// precisely when it was doing its job.
  Future<T> _guard<T>(Future<T> Function() action, {required T whenBusy}) async {
    if (_busy) return whenBusy;

    _busy = true;
    notifyListeners();

    try {
      return await action();
    } finally {
      _busy = false;
      notifyListeners();
    }
  }

  void _fail(ApiFailure failure, {bool silent = false}) {
    _lastFailure = failure;

    if (failure.code.endsSession) {
      _sync.stop();
      _resetToSignedOut(AuthState.sessionExpired);
      _banner = failure.message;
      return;
    }

    if (!silent) {
      final hint = failure.hint;
      _banner = hint == null ? failure.message : '${failure.message} $hint';
    }
  }

  void _resetToSignedOut(AuthState state) {
    _locationTimer?.cancel();
    _locationTimer = null;
    unawaited(_positionStream?.cancel());
    _positionStream = null;
    unawaited(_mapStream?.cancel());
    _mapStream = null;
    _authState = state;
    _profile = null;
    // The queue stays saved for this driver's next sign-in; only the copy
    // in memory goes, so it is never sent under another account.
    _pending = const [];
    _pendingRetry?.cancel();
    _pendingRetry = null;
    _lastActionQueued = false;
    _twoFactorChallenge = null;
    _activityWrites++;
    _activity = null;
    _offers = const [];
    _earnings = null;
    _earningsFailed = false;
    _earningsPeriod = 'today';
    _earningsRequests++;
    _cash = null;
    _shifts = null;
    _notices = null;
    _noticeRequests++;
    _cashRequests++;
    _demand = null;
    _showDemand = false;
    _demandFailed = false;
    _demandTimer?.cancel();
    _demandTimer = null;
    _demandRequests++;
    _history = const [];
    _historyPage = 1;
    _historyHasMore = false;
    _historyFailed = false;
    _location = null;
    _locationAccess = null;
    _locationExplainerDismissed = false;
  }

  @override
  void dispose() {
    _disposed = true;
    _sync.stop();
    _signalRetry?.cancel();
    _pendingRetry?.cancel();
    _locationTimer?.cancel();
    _demandTimer?.cancel();
    unawaited(_positionStream?.cancel());
    unawaited(_mapStream?.cancel());
    super.dispose();
  }

  static String _defaultKeys() => 'drv-${DateTime.now().microsecondsSinceEpoch}-${_counter++}';

  static int _counter = 0;
}
