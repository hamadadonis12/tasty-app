import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../data/api_ads_repository.dart';
import '../../domain/models/ad_models.dart';
import '../session/customer_session.dart';
import '../../services/analytics.dart';

/// The promoted banners for where the customer is, and the views and taps
/// to send back (owner request, like HungerStation).
///
/// Banners are read again when the delivery point changes and on a pull to
/// refresh; a failed read keeps what was shown (or shows none) - banners are
/// never worth an error on Home.
///
/// Views and taps are queued and sent in batches: every [flushEvery], or as
/// soon as [batchSize] are waiting. A banner counts as seen once per app
/// session here (the server also counts a viewer once a day). A batch that
/// fails stays queued for the next try, up to [maxQueued].
class AdsController extends ChangeNotifier {
  AdsController({
    required CustomerSession session,
    required AdsRepository repository,
    this.flushEvery = const Duration(seconds: 20),
  })  : _session = session,
        _repository = repository {
    _session.addListener(_onSession);
    _lastPoint = _pointKey;
  }

  final CustomerSession _session;
  final AdsRepository _repository;
  final Duration flushEvery;

  /// What the API takes in one request.
  static const batchSize = 50;

  /// Kept while offline; older events are dropped beyond this.
  static const maxQueued = 200;

  PromotedBanners _banners = PromotedBanners.empty;
  PromotedBanners get banners => _banners;

  String? _lastPoint;
  bool _loading = false;
  bool _disposed = false;

  final List<AdEvent> _queue = [];
  final Set<String> _seen = {};
  Timer? _timer;
  bool _sending = false;

  /// What is waiting to be sent, for tests.
  @visibleForTesting
  List<AdEvent> get queued => List.unmodifiable(_queue);

  String? get _pointKey {
    final point = _session.deliveryPoint;
    return point == null ? null : '${point.lat},${point.lng}';
  }

  void _onSession() {
    final key = _pointKey;
    if (key == _lastPoint) return;
    _lastPoint = key;
    // Banners from the previous address may be for restaurants that do not
    // reach this one.
    _banners = PromotedBanners.empty;
    notifyListeners();
    unawaited(load());
  }

  /// Read the banners for the current delivery point.
  Future<void> load() async {
    final point = _session.deliveryPoint;
    if (point == null || _loading) return;
    _loading = true;

    final result = await _repository.banners(lat: point.lat, lng: point.lng);
    _loading = false;
    if (_disposed) return;

    // The customer moved while this was on its way: the answer is for the
    // wrong place.
    final now = _session.deliveryPoint;
    if (now == null || now.lat != point.lat || now.lng != point.lng) return;

    final next = result.valueOrNull;
    if (next != null) {
      _banners = next;
      notifyListeners();
    }
  }

  /// A banner came into view. Counted once per app session.
  void seen(PromotedBanner banner) {
    if (!_seen.add(banner.id)) return;
    Analytics.instance.track(AnalyticsEvent.bannerView, {'banner_id': banner.id, 'placement': banner.placement});
    _enqueue(AdEvent(banner.id, AdEventKind.impression));
  }

  /// A banner was tapped.
  void tapped(PromotedBanner banner) {
    // A tap on a banner never reported as seen still counts as a view.
    seen(banner);
    _enqueue(AdEvent(banner.id, AdEventKind.tap));
    Analytics.instance.track(AnalyticsEvent.bannerTap, {'banner_id': banner.id, 'placement': banner.placement});
  }

  void _enqueue(AdEvent event) {
    _queue.add(event);
    // Not while a batch is on its way: it is still at the front of the queue.
    if (!_sending && _queue.length > maxQueued) _queue.removeRange(0, _queue.length - maxQueued);
    if (_queue.length >= batchSize) {
      unawaited(flush());
    } else {
      _timer ??= Timer(flushEvery, () {
        _timer = null;
        unawaited(flush());
      });
    }
  }

  /// Send what is waiting, one batch at a time.
  Future<void> flush() async {
    if (_sending || _queue.isEmpty) return;
    _sending = true;
    _timer?.cancel();
    _timer = null;

    try {
      while (_queue.isNotEmpty) {
        final batch = _queue.take(batchSize).toList(growable: false);
        final result = await _repository.sendEvents(batch);
        if (!result.isSuccess) {
          // Kept for the next try; refused as too many (rate limit) or
          // offline alike.
          if (!_disposed) {
            _timer ??= Timer(flushEvery * 3, () {
              _timer = null;
              unawaited(flush());
            });
          }
          break;
        }
        _queue.removeRange(0, batch.length);
      }
    } finally {
      _sending = false;
    }
  }

  @override
  void dispose() {
    _disposed = true;
    _timer?.cancel();
    _session.removeListener(_onSession);
    super.dispose();
  }
}
