import 'package:url_launcher/url_launcher.dart';

import '../domain/models/delivery_models.dart';
import '../domain/models/driver_models.dart';

/// Which half of the journey the driver is on.
enum NavigationLeg { toRestaurant, toCustomer }

/// Somewhere to drive to, with the words to put on the button.
class NavigationTarget {
  const NavigationTarget({
    required this.leg,
    required this.lat,
    required this.lng,
    required this.label,
  });

  final NavigationLeg leg;
  final double lat;
  final double lng;

  /// What is at those coordinates, as the backend named it.
  final String label;

  /// The Google Maps directions link for this target.
  ///
  /// A plain https link rather than a `comgooglemaps://` one: it opens the
  /// Google Maps app when it is installed, on either platform, and the website
  /// when it is not. A scheme-specific URL would simply fail on a phone
  /// without the app, which for a working driver is the worst possible moment
  /// to be told to install something.
  ///
  /// No origin is sent. Google Maps uses the phone's own position, which is
  /// better than the last fix TastyLife happened to take, and it means this
  /// link does not carry the driver's location to a third party.
  Uri get googleMapsUri => Uri.parse(
    'https://www.google.com/maps/dir/?api=1'
    '&destination=${lat.toStringAsFixed(6)},${lng.toStringAsFixed(6)}'
    '&travelmode=driving',
  );

  /// The Waze link for this target, for drivers who use Waze instead.
  ///
  /// Also a plain https link: it opens the Waze app when it is installed and
  /// Waze's website when it is not. Like the Google Maps link it carries the
  /// destination only, never the driver's own position.
  Uri get wazeUri => Uri.parse(
    'https://waze.com/ul'
    '?ll=${lat.toStringAsFixed(6)},${lng.toStringAsFixed(6)}'
    '&navigate=yes',
  );
}

/// The navigation apps TastyLife can hand a driver over to.
enum NavigationApp { googleMaps, waze }

/// Where this delivery is heading right now.
///
/// Before the order is collected that is the restaurant; after it, the
/// customer. The switch is [DeliveryStage.hasCustomerOrder], the same
/// predicate the rest of the app uses, so navigation cannot start pointing at
/// the customer before the backend has released their address.
///
/// Null when there is nowhere honest to send anyone: no active work, or a
/// party the backend sent without coordinates. An "Open in Google Maps" button
/// that opens Google Maps on nothing is worse than no button.
NavigationTarget? navigationTargetFor(ActiveDelivery delivery) {
  if (!delivery.stage.isWorking) return null;

  if (delivery.stage.hasCustomerOrder) {
    final dropoff = delivery.dropoff;
    if (dropoff?.lat == null || dropoff?.lng == null) return null;

    return NavigationTarget(
      leg: NavigationLeg.toCustomer,
      lat: dropoff!.lat!,
      lng: dropoff.lng!,
      label: dropoff.address ?? dropoff.title,
    );
  }

  final pickup = delivery.pickup;
  if (pickup.lat == null || pickup.lng == null) return null;

  return NavigationTarget(
    leg: NavigationLeg.toRestaurant,
    lat: pickup.lat!,
    lng: pickup.lng!,
    label: pickup.address ?? '${pickup.title} — ${pickup.subtitle}',
  );
}

/// Opening a link in whatever app the phone has for it.
///
/// An interface because the plugin behind it needs a platform, and the rule
/// worth testing - which coordinates get handed over, and when - does not.
abstract class UrlOpener {
  Future<bool> open(Uri url);
}

class ExternalUrlOpener implements UrlOpener {
  const ExternalUrlOpener();

  @override
  Future<bool> open(Uri url) => launchUrl(url, mode: LaunchMode.externalApplication);
}

enum NavigationHandoffOutcome {
  opened,

  /// Nothing to navigate to: no active delivery, or no coordinates for this
  /// leg of it.
  noDestination,

  /// The phone refused the link. Nothing on the device could handle it, or the
  /// launch failed.
  couldNotOpen,
}

class NavigationHandoffResult {
  const NavigationHandoffResult(this.outcome, {this.target});

  final NavigationHandoffOutcome outcome;
  final NavigationTarget? target;

  bool get opened => outcome == NavigationHandoffOutcome.opened;
}

/// Handing the driver over to Google Maps for the driving itself.
///
/// TastyLife does not draw a route. Turn-by-turn navigation in a traffic-aware
/// map is a product in its own right, and a rider in Kinshasa is better served
/// by the one they already know than by a worse copy inside this app.
///
/// What this does *not* do is stop TastyLife. The location heartbeat and the
/// event feed are timers on this isolate; leaving for another app does not
/// touch them, and nothing here cancels them. The real limit is the operating
/// system: see [backgroundLimitation].
class NavigationHandoff {
  const NavigationHandoff({UrlOpener opener = const ExternalUrlOpener()}) : _opener = opener;

  final UrlOpener _opener;

  /// The honest sentence to show beside the button.
  ///
  /// Neither platform lets an app keep reporting location from the background
  /// without a background-location entitlement, which this build does not
  /// declare and which a demo should not be claiming. So while the driver is
  /// in Google Maps their position may stop updating, and the customer's map
  /// shows the last fix TastyLife received. Coming back to TastyLife sends a
  /// new one immediately.
  static const backgroundLimitation =
      'TastyLife keeps your delivery open while you navigate. Your position '
      'may stop updating while you are in Google Maps — it is sent again as '
      'soon as you come back.';

  /// Open [app] on the stop this delivery is heading to. Google Maps unless
  /// the driver chose Waze.
  Future<NavigationHandoffResult> start(
    ActiveDelivery? delivery, {
    NavigationApp app = NavigationApp.googleMaps,
  }) async {
    if (delivery == null) {
      return const NavigationHandoffResult(NavigationHandoffOutcome.noDestination);
    }

    final target = navigationTargetFor(delivery);

    if (target == null) {
      return const NavigationHandoffResult(NavigationHandoffOutcome.noDestination);
    }

    final opened = await _opener.open(switch (app) {
      NavigationApp.googleMaps => target.googleMapsUri,
      NavigationApp.waze => target.wazeUri,
    });

    return NavigationHandoffResult(
      opened ? NavigationHandoffOutcome.opened : NavigationHandoffOutcome.couldNotOpen,
      target: target,
    );
  }
}
