import 'dart:async';
import 'dart:collection';

import 'package:firebase_analytics/firebase_analytics.dart';
import 'package:flutter/foundation.dart';
import 'package:tastylife_push/tastylife_push.dart' show FirebaseSettings;

/// Every event the customer app sends (close-out B3). The list, with what
/// each one means and carries, is docs/events/client-events.md; a test keeps
/// the two the same.
enum AnalyticsEvent {
  appOpen('app_open'),
  viewRestaurant('view_restaurant'),
  addToBag('add_to_bag'),
  beginCheckout('begin_checkout'),
  checkoutProblem('checkout_problem'),
  placeOrder('place_order'),
  paymentSuccess('payment_success'),
  paymentFailed('payment_failed'),
  orderDelivered('order_delivered'),
  rateOrder('rate_order'),
  reorder('reorder'),
  search('search'),
  bannerView('banner_view'),
  bannerTap('banner_tap');

  const AnalyticsEvent(this.wireName);

  /// The name Firebase shows.
  final String wireName;
}

/// Where events go. Firebase in the app; a list in tests.
abstract class AnalyticsSink {
  /// Turn sending on or off on the phone.
  Future<void> setCollection(bool on);

  /// Delete what the phone kept for analytics (its random analytics id),
  /// after the customer said no.
  Future<void> forget();

  Future<void> send(String name, Map<String, Object> parameters);
}

class FirebaseAnalyticsSink implements AnalyticsSink {
  FirebaseAnalyticsSink([FirebaseAnalytics? analytics]) : _analytics = analytics ?? FirebaseAnalytics.instance;

  final FirebaseAnalytics _analytics;

  @override
  Future<void> setCollection(bool on) => _analytics.setAnalyticsCollectionEnabled(on);

  @override
  Future<void> forget() => _analytics.resetAnalyticsData();

  @override
  Future<void> send(String name, Map<String, Object> parameters) =>
      _analytics.logEvent(name: name, parameters: parameters.isEmpty ? null : parameters);
}

/// Product analytics for the customer app, behind the customer's consent
/// (close-out B3).
///
/// Screens call [track] with one line. What happens next depends on the
/// customer's answer to "Help improve TastyLife?" (ConsentPrompts):
///
/// - yes: the event goes to Firebase Analytics;
/// - no: nothing is sent or kept, and the phone's analytics id is deleted;
/// - not answered yet: up to [maxWaiting] events wait in memory (never on
///   disk, never sent). A yes sends them, so the first visit counts; a no,
///   or closing the app, throws them away.
///
/// Only release builds with Firebase settings send anything; debug runs and
/// tests never do. Firebase's own automatic collection is off in the Android
/// manifest and Info.plist until this turns it on.
///
/// No personal data: only the parameter names in [allowedParameters] get
/// through (ids, counts, amounts, short codes), anything else is dropped.
/// No user id is set: Firebase counts with its own random id for the
/// installation, which the customer can reset by saying no.
class Analytics {
  Analytics();

  /// The app's one instance. Tests may replace it.
  static Analytics instance = Analytics();

  /// The most events kept while the customer has not answered yet.
  static const maxWaiting = 50;

  /// The parameter names that may be sent. Ids, counts, amounts and short
  /// codes only: never a name, phone number, address, position or free text.
  static const allowedParameters = <String>{
    'restaurant_id',
    'branch_id',
    'item_id',
    'order_id',
    'banner_id',
    'placement',
    'quantity',
    'items',
    'missing',
    'value',
    'currency',
    'reason',
    'method',
    'fulfilment',
    'rating',
    'driver_rating',
    'results',
    'no_results',
    'query_length',
    'source',
  };

  AnalyticsSink? _sink;
  bool? _allowed;
  final Queue<(String, Map<String, Object>)> _waiting = Queue();
  final Set<String> _once = {};

  /// Turn analytics on for this run when the build may use it: a release
  /// build with Firebase settings. [consent] is the customer's answer kept on
  /// the phone (ConsentPrompts.analyticsAllowed). True when Firebase is
  /// attached; never throws.
  static Future<bool> start({
    required Future<bool?> Function() consent,
    bool release = kReleaseMode,
    FirebaseSettings? settings,
    TargetPlatform? platform,
  }) async {
    if (!release) return false;
    if (!await (settings ?? FirebaseSettings.fromEnvironment()).start(platform: platform)) return false;
    try {
      await instance.attach(FirebaseAnalyticsSink(), allowed: await consent());
      return true;
    } catch (_) {
      return false;
    }
  }

  /// Send to [sink] from now on, with the customer's answer so far.
  Future<void> attach(AnalyticsSink sink, {required bool? allowed}) async {
    _sink = sink;
    _allowed = null;
    await setAllowed(allowed);
  }

  /// The customer's answer: true, false, or null while not answered.
  bool? get allowed => _allowed;

  /// The customer answered (first-launch question, or Settings).
  Future<void> setAllowed(bool? allowed) async {
    final before = _allowed;
    _allowed = allowed;
    if (allowed == false) _waiting.clear();

    final sink = _sink;
    if (sink == null) return;
    if (allowed == null) {
      // Asked again (a new wording): nothing goes until the new answer.
      if (before == true) {
        try {
          await sink.setCollection(false);
        } catch (_) {}
      }
      return;
    }
    try {
      await sink.setCollection(allowed);
      if (!allowed && before == true) await sink.forget();
    } catch (_) {
      // Analytics must never be why something else fails.
    }
    if (allowed) {
      while (_waiting.isNotEmpty) {
        final (name, parameters) = _waiting.removeFirst();
        _send(sink, name, parameters);
      }
    }
  }

  /// Record [event]. Safe to call anywhere: it never throws or waits.
  void track(AnalyticsEvent event, [Map<String, Object?> parameters = const {}]) {
    final allowed = _allowed;
    if (allowed == false) return;
    final clean = cleanParameters(parameters);
    if (allowed == null) {
      _waiting.addLast((event.wireName, clean));
      while (_waiting.length > maxWaiting) {
        _waiting.removeFirst();
      }
      return;
    }
    final sink = _sink;
    if (sink != null) _send(sink, event.wireName, clean);
  }

  /// Record [event] once per [key] in this run, for screens that rebuild.
  void trackOnce(AnalyticsEvent event, String key, [Map<String, Object?> parameters = const {}]) {
    if (_once.length > 500) _once.clear();
    if (!_once.add('${event.wireName}:$key')) return;
    track(event, parameters);
  }

  /// The parameters as they may be sent: allowed names only, text cut to
  /// Firebase's 100 characters, yes/no as 1/0, empty values left out.
  static Map<String, Object> cleanParameters(Map<String, Object?> parameters) {
    final clean = <String, Object>{};
    parameters.forEach((key, value) {
      // Not on the list: left out, whatever it holds.
      if (!allowedParameters.contains(key)) return;
      switch (value) {
        case final String text when text.isNotEmpty:
          clean[key] = text.length > 100 ? text.substring(0, 100) : text;
        case final num number:
          clean[key] = number;
        case final bool flag:
          clean[key] = flag ? 1 : 0;
        default:
          break;
      }
    });
    return clean;
  }

  void _send(AnalyticsSink sink, String name, Map<String, Object> parameters) {
    unawaited(sink.send(name, parameters).catchError((Object _) {}));
  }

  /// Forget everything (tests).
  @visibleForTesting
  void reset() {
    _sink = null;
    _allowed = null;
    _waiting.clear();
    _once.clear();
  }

  /// The events waiting for an answer (tests).
  @visibleForTesting
  List<String> get waiting => [for (final (name, _) in _waiting) name];
}
