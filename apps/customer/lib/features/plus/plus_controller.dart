import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../domain/models/plus_models.dart';
import '../../domain/repositories/plus_repository.dart';
import '../checkout/idempotency_key.dart';
import '../session/customer_session.dart';

/// TastyLife Plus for the signed-in customer (TastyLife Plus package): the
/// plans, their membership, joining and cancelling, kept between screens.
///
/// Whatever the server says. A guest has no overview at all, and nothing of
/// one customer's membership survives a sign-out.
class PlusController extends ChangeNotifier {
  PlusController({required CustomerSession session, required PlusRepository repository})
      : _session = session,
        _repository = repository {
    _session.addListener(_onSessionChanged);
  }

  final CustomerSession _session;
  final PlusRepository _repository;

  PlusOverview? _overview;
  ApiFailure? _failure;
  bool _loading = false;
  bool _busy = false;

  @override
  void dispose() {
    _session.removeListener(_onSessionChanged);
    super.dispose();
  }

  PlusOverview? get overview => _overview;
  ApiFailure? get failure => _failure;
  bool get isLoading => _loading;

  /// Joining or cancelling is on its way.
  bool get isBusy => _busy;
  bool get isGuest => !_session.isAuthenticated;
  bool get isMember => _overview?.isMember ?? false;

  void _onSessionChanged() {
    if (isGuest && _overview != null) {
      _overview = null;
      _failure = null;
      notifyListeners();
    }
  }

  Future<void> load() async {
    if (isGuest || _loading) return;
    _loading = true;
    _failure = null;
    // After the frame: screens ask for this from initState.
    scheduleMicrotask(notifyListeners);

    final result = await _repository.overview();
    _loading = false;
    result.fold((value) => _overview = value, (failure) => _failure = failure);
    notifyListeners();
  }

  /// Join and pay. Null when it went through, otherwise the failure to show.
  Future<ApiFailure?> join({required String planId, required String method, required String payerPhone}) async {
    if (isGuest || _busy) return null;
    _busy = true;
    notifyListeners();

    final result = await _repository.join(planId: planId, method: method, payerPhone: payerPhone, idempotencyKey: newIdempotencyKey());
    _busy = false;
    final failure = result.failureOrNull;
    final value = result.valueOrNull;
    if (value != null) _overview = value;
    notifyListeners();
    return failure;
  }

  /// Start the free trial. Null when it went through, otherwise the failure.
  Future<ApiFailure?> startTrial(String planId) async {
    if (isGuest || _busy) return null;
    _busy = true;
    notifyListeners();

    final result = await _repository.startTrial(planId: planId);
    _busy = false;
    final failure = result.failureOrNull;
    final value = result.valueOrNull;
    if (value != null) _overview = value;
    notifyListeners();
    unawaited(_session.refreshLoyalty());
    return failure;
  }

  /// Cancel. Null when it went through, otherwise the failure to show.
  Future<ApiFailure?> cancel() async {
    if (isGuest || _busy) return null;
    _busy = true;
    notifyListeners();

    final result = await _repository.cancel();
    _busy = false;
    final failure = result.failureOrNull;
    final value = result.valueOrNull;
    if (value != null) _overview = value;
    notifyListeners();
    // The points answer carries the Plus badge too.
    unawaited(_session.refreshLoyalty());
    return failure;
  }
}
