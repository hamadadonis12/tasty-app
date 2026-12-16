import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../api/api_error.dart';
import '../../api/result.dart';
import '../session/customer_session.dart';
import 'wallet_models.dart';
import 'wallet_repository.dart';

/// The customer's wallet, kept between screens (docs/ops/wallet.md).
///
/// The balance is always the server's: nothing here adds or takes money. A
/// guest has no wallet, and nothing of one customer's wallet survives their
/// sign-out. While finance keeps the wallet switched off, [isVisible] is
/// false and no screen shows it.
class WalletController extends ChangeNotifier {
  WalletController({required CustomerSession session, required WalletRepository repository})
      : _session = session,
        _repository = repository {
    _session.addListener(_onSessionChanged);
  }

  final CustomerSession _session;
  final WalletRepository _repository;

  WalletSummary? _summary;
  final List<WalletLine> _lines = [];
  String? _filter;
  int _page = 0;
  int? _total;
  bool _loading = false;
  ApiFailure? _failure;

  @override
  void dispose() {
    _session.removeListener(_onSessionChanged);
    super.dispose();
  }

  /// Null before the first answer and for a guest.
  WalletSummary? get summary => _summary;

  /// Signed in, and the wallet switched on.
  bool get isVisible => _session.isAuthenticated && (_summary?.enabled ?? false);

  int get balance => _summary?.balanceCentimes ?? 0;

  List<WalletLine> get lines => List.unmodifiable(_lines);

  /// The history filter chip chosen: null for all.
  String? get filter => _filter;

  bool get isLoading => _loading;

  bool get hasMore => _total != null && _lines.length < _total!;

  ApiFailure? get failure => _failure;

  WalletRepository get repository => _repository;

  void _onSessionChanged() {
    if (!_session.isAuthenticated && (_summary != null || _lines.isNotEmpty)) {
      _summary = null;
      _lines.clear();
      _total = null;
      notifyListeners();
    } else if (_session.isAuthenticated && _summary == null && !_loading) {
      unawaited(refresh());
    }
  }

  /// The balance and switches only: cheap, for Profile and checkout.
  Future<void> refresh() async {
    if (!_session.isAuthenticated) return;
    final result = await _repository.summary();
    result.fold((value) => _summary = value, (failure) => _failure = failure);
    notifyListeners();
  }

  /// The balance and the first page of history, for the Wallet page.
  Future<void> load({String? filter, bool reset = true}) async {
    if (!_session.isAuthenticated || _loading) return;

    if (reset) {
      _filter = filter;
      _page = 0;
      _total = null;
    }

    _loading = true;
    _failure = null;
    // Announced after the frame: this is asked for from initState.
    scheduleMicrotask(notifyListeners);

    final summary = reset ? await _repository.summary() : null;
    summary?.fold((value) => _summary = value, (failure) => _failure = failure);

    if (_summary?.enabled ?? false) {
      final page = await _repository.history(kind: _filter, page: _page + 1);
      page.fold(
        (value) {
          if (reset) _lines.clear();
          for (final line in value.items) {
            if (!_lines.any((existing) => existing.id == line.id && existing.kind == line.kind)) _lines.add(line);
          }
          _page = value.page;
          _total = value.total;
        },
        (failure) => _failure ??= failure,
      );
    } else if (reset) {
      _lines.clear();
    }

    _loading = false;
    notifyListeners();
  }

  Future<void> loadMore() async {
    if (!hasMore || _loading) return;
    await load(reset: false);
  }

  Future<void> choose(String? filter) => load(filter: filter);

  /// After a top-up, a transfer or an order: the server's new balance.
  void balanceChanged(int balance) {
    final current = _summary;
    if (current == null) return;
    _summary = WalletSummary(
      enabled: current.enabled,
      balanceCentimes: balance,
      currency: current.currency,
      canTopUp: current.canTopUp,
      canSend: current.canSend,
      canPay: current.canPay,
      mobileMoneyTopUp: current.mobileMoneyTopUp,
      cardTopUp: current.cardTopUp,
      simulated: current.simulated,
      topUpMinCentimes: current.topUpMinCentimes,
      topUpMaxCentimes: current.topUpMaxCentimes,
      transferMinCentimes: current.transferMinCentimes,
      transferMaxCentimes: current.transferMaxCentimes,
      cards: current.cards,
    );
    notifyListeners();
  }

  Future<Result<bool>> removeCard(String cardId) async {
    final result = await _repository.removeCard(cardId);
    if (result.isSuccess) await load(filter: _filter);
    return result;
  }
}
