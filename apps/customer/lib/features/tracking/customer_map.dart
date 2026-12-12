import 'dart:math' as math;

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';

import '../session/customer_services.dart';
import '../../l10n/tr.dart';

/// One thing to draw on the map.
///
/// Every marker comes from a coordinate the backend supplied. There is no
/// constructor for a guessed position.
@immutable
class MapMarker {
  const MapMarker({
    required this.id,
    required this.lat,
    required this.lng,
    required this.label,
    required this.kind,
  });

  final String id;
  final double lat;
  final double lng;
  final String label;
  final MapMarkerKind kind;

  @override
  bool operator ==(Object other) =>
      other is MapMarker &&
      other.id == id &&
      other.lat == lat &&
      other.lng == lng &&
      other.kind == kind;

  @override
  int get hashCode => Object.hash(id, lat, lng, kind);
}

enum MapMarkerKind {
  pickup,
  dropoff,
  driver;

  /// Read aloud by a screen reader, and shown when a marker is tapped.
  String get role => switch (this) {
        MapMarkerKind.pickup => tr('Restaurant'),
        MapMarkerKind.dropoff => tr('Your address'),
        MapMarkerKind.driver => tr('Your driver'),
      };

  /// Distinct hues, so the three are told apart without reading a label.
  double get hue => switch (this) {
        MapMarkerKind.pickup => BitmapDescriptor.hueOrange,
        MapMarkerKind.dropoff => BitmapDescriptor.hueAzure,
        MapMarkerKind.driver => BitmapDescriptor.hueGreen,
      };
}

/// The map on the tracking screen.
///
/// An abstraction rather than a Google Maps widget used directly, for two
/// reasons. The journey has to work in a build with no Maps key - and most
/// builds have none, because the key is not committed - so there has to be a
/// fallback that says so rather than a grey rectangle that looks like a bug.
///
/// And a map is the surface where inventing data is most tempting. What is
/// drawn stays honest (package "After ordering"):
/// - the driver's marker glides from the last position the server gave to
///   the new one, over about a second, and stops there - it never runs ahead
///   of the latest real position, and a jump of more than [glideUpToMetres]
///   (a fix after a long gap) is shown as a jump;
/// - the line is the way still to go, as straight legs: driver to the
///   restaurant and on to the customer before the food is collected, driver
///   to the customer after. Dashed, because it shows direction and distance,
///   not the streets: the app has no routing provider to ask.
class CustomerMap extends StatefulWidget {
  const CustomerMap({
    super.key,
    required this.markers,
    this.height = 240,
    this.configuredOverride,
    this.collected = false,
  });

  final List<MapMarker> markers;
  final double height;

  /// The driver has the food: the line goes straight to the customer.
  final bool collected;

  /// How long the driver's marker takes to move to a new position.
  static const glide = Duration(milliseconds: 1200);

  /// Further than this between two positions is shown as a jump.
  static const glideUpToMetres = 2000.0;

  /// The way still to go, as the points of straight legs, from the markers
  /// that exist. Nothing without the driver's position: a line from the
  /// restaurant alone would suggest someone is on it.
  static List<({double lat, double lng})> routeFor(List<MapMarker> markers, {required bool collected}) {
    MapMarker? find(MapMarkerKind kind) => markers.where((m) => m.kind == kind).firstOrNull;
    final driver = find(MapMarkerKind.driver);
    final pickup = find(MapMarkerKind.pickup);
    final dropoff = find(MapMarkerKind.dropoff);

    if (driver == null) return const [];

    final points = [
      (lat: driver.lat, lng: driver.lng),
      if (!collected && pickup != null) (lat: pickup.lat, lng: pickup.lng),
      if (dropoff != null) (lat: dropoff.lat, lng: dropoff.lng),
    ];

    return points.length < 2 ? const [] : points;
  }

  /// Straight-line distance in metres (haversine), to tell a glide from a
  /// jump.
  static double metresBetween(double lat1, double lng1, double lat2, double lng2) {
    const earth = 6371000.0;
    double rad(double d) => d * math.pi / 180;
    final dLat = rad(lat2 - lat1);
    final dLng = rad(lng2 - lng1);
    final a = math.sin(dLat / 2) * math.sin(dLat / 2) +
        math.cos(rad(lat1)) * math.cos(rad(lat2)) * math.sin(dLng / 2) * math.sin(dLng / 2);
    return earth * 2 * math.atan2(math.sqrt(a), math.sqrt(1 - a));
  }

  /// A point [t] of the way (0 to 1) from one real position to the next.
  static ({double lat, double lng}) between(({double lat, double lng}) from, ({double lat, double lng}) to, double t) {
    final k = t.clamp(0.0, 1.0);
    return (lat: from.lat + (to.lat - from.lat) * k, lng: from.lng + (to.lng - from.lng) * k);
  }

  /// For tests and previews, so both paths can be exercised.
  final bool? configuredOverride;

  /// The camera frame, from the markers that actually exist.
  ///
  /// No padding invented around a single marker and no default city view: with
  /// one point the map centres on it, and with none there is nothing to frame.
  static ({double south, double west, double north, double east})? boundsFor(
    List<MapMarker> markers,
  ) {
    if (markers.isEmpty) return null;

    var south = markers.first.lat;
    var north = markers.first.lat;
    var west = markers.first.lng;
    var east = markers.first.lng;

    for (final marker in markers) {
      south = marker.lat < south ? marker.lat : south;
      north = marker.lat > north ? marker.lat : north;
      west = marker.lng < west ? marker.lng : west;
      east = marker.lng > east ? marker.lng : east;
    }

    return (south: south, west: west, north: north, east: east);
  }

  /// Google Maps markers from backend coordinates.
  static Set<Marker> markersFor(List<MapMarker> markers) {
    return {
      for (final marker in markers)
        Marker(
          markerId: MarkerId(marker.id),
          position: LatLng(marker.lat, marker.lng),
          icon: BitmapDescriptor.defaultMarkerWithHue(marker.kind.hue),
          // Both the role and the name, so a screen reader and a tapped
          // marker each say which of the three this is.
          infoWindow: InfoWindow(title: marker.kind.role, snippet: marker.label),
        ),
    };
  }

  @override
  State<CustomerMap> createState() => _CustomerMapState();
}

class _CustomerMapState extends State<CustomerMap> with SingleTickerProviderStateMixin {
  GoogleMapController? _controller;
  List<MapMarker> _framed = const [];

  /// The driver's marker gliding between two real positions.
  late final AnimationController _glide = AnimationController(vsync: this, duration: CustomerMap.glide)
    ..addListener(() => setState(() {}));
  ({double lat, double lng})? _glideFrom;
  ({double lat, double lng})? _glideTo;

  /// Where the driver's marker is drawn now: on its way from the previous
  /// position to the latest one, never beyond it.
  ({double lat, double lng})? get _driverShown {
    final to = _glideTo;
    final from = _glideFrom;
    if (to == null) return null;
    if (from == null || !_glide.isAnimating) return to;
    return CustomerMap.between(from, to, Curves.easeInOut.transform(_glide.value));
  }

  /// The markers with the driver where the glide has got to.
  List<MapMarker> get _drawn {
    final shown = _driverShown;
    if (shown == null) return widget.markers;
    return [
      for (final m in widget.markers)
        m.kind == MapMarkerKind.driver
            ? MapMarker(id: m.id, lat: shown.lat, lng: shown.lng, label: m.label, kind: m.kind)
            : m,
    ];
  }

  void _follow(List<MapMarker> markers) {
    final driver = markers.where((m) => m.kind == MapMarkerKind.driver).firstOrNull;
    if (driver == null) {
      // No position: no marker, and nothing to glide from next time.
      _glide.stop();
      _glideFrom = null;
      _glideTo = null;
      return;
    }

    final next = (lat: driver.lat, lng: driver.lng);
    final previous = _driverShown;
    if (previous != null && previous.lat == next.lat && previous.lng == next.lng) return;

    final far = previous == null ||
        CustomerMap.metresBetween(previous.lat, previous.lng, next.lat, next.lng) > CustomerMap.glideUpToMetres;
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;

    _glideFrom = far || still ? null : previous;
    _glideTo = next;
    if (_glideFrom == null) {
      _glide.stop();
    } else {
      _glide.forward(from: 0);
    }
  }

  @override
  void initState() {
    super.initState();
    final driver = widget.markers.where((m) => m.kind == MapMarkerKind.driver).firstOrNull;
    if (driver != null) _glideTo = (lat: driver.lat, lng: driver.lng);
  }

  /// The customer moved the map themselves (audit CA-35). From then on a
  /// moving driver no longer drags the camera back; a button re-centres.
  bool _userMoved = false;

  bool get _configured =>
      widget.configuredOverride ?? CustomerServices.instance.config.googleMapsConfigured;

  @override
  void dispose() {
    _glide.dispose();
    _controller?.dispose();
    super.dispose();
  }

  @override
  void didUpdateWidget(CustomerMap oldWidget) {
    super.didUpdateWidget(oldWidget);
    _follow(widget.markers);

    // Re-frame only when a real position actually moved. Re-framing on every
    // rebuild would make the camera twitch while nothing had changed.
    if (!_sameMarkers(oldWidget.markers, widget.markers)) _frame();
  }

  static bool _sameMarkers(List<MapMarker> a, List<MapMarker> b) {
    if (a.length != b.length) return false;

    for (var i = 0; i < a.length; i++) {
      if (a[i] != b[i]) return false;
    }

    return true;
  }

  Future<void> _frame() async {
    final controller = _controller;
    final bounds = CustomerMap.boundsFor(widget.markers);

    if (controller == null || bounds == null) return;
    if (_sameMarkers(_framed, widget.markers)) return;
    // A new kind of place (the driver appearing) is still shown; the driver
    // merely moving is not worth taking the map away from the customer.
    if (_userMoved && _framed.length == widget.markers.length) return;

    _framed = List.of(widget.markers);

    // A single marker has no area to fit, so the camera centres on it instead
    // of being asked to frame a zero-size box.
    if (widget.markers.length == 1) {
      await controller.animateCamera(
        CameraUpdate.newLatLngZoom(
          LatLng(widget.markers.single.lat, widget.markers.single.lng),
          15,
        ),
      );
      return;
    }

    await controller.animateCamera(
      CameraUpdate.newLatLngBounds(
        LatLngBounds(
          southwest: LatLng(bounds.south, bounds.west),
          northeast: LatLng(bounds.north, bounds.east),
        ),
        48,
      ),
    );
  }

  Set<Polyline> _route(BuildContext context) {
    final points = CustomerMap.routeFor(_drawn, collected: widget.collected);
    if (points.length < 2) return const {};

    return {
      Polyline(
        polylineId: const PolylineId('route'),
        points: [for (final p in points) LatLng(p.lat, p.lng)],
        color: Theme.of(context).colorScheme.primary,
        width: 4,
        patterns: [PatternItem.dash(18), PatternItem.gap(10)],
        geodesic: true,
      ),
    };
  }

  @override
  Widget build(BuildContext context) {
    if (!_configured) {
      return _Unavailable(key: const Key('map-unavailable'), markers: widget.markers);
    }

    final bounds = CustomerMap.boundsFor(widget.markers);

    // Nothing to show yet: a calm placeholder, not a world map centred on
    // the Gulf of Guinea (audit CA-35).
    if (bounds == null) {
      return Container(
        key: const Key('map-waiting'),
        height: widget.height,
        decoration: BoxDecoration(
          color: Theme.of(context).colorScheme.surfaceContainerHighest,
          borderRadius: TastyRadii.xxlRadius,
        ),
        alignment: Alignment.center,
        child: Semantics(
          label: tr('Map with no locations to show yet'),
          child: const CircularProgressIndicator(),
        ),
      );
    }

    return ClipRRect(
      borderRadius: TastyRadii.xxlRadius,
      child: SizedBox(
        key: const Key('map-google'),
        height: widget.height,
        child: Semantics(
          container: true,
          label: widget.markers.isEmpty
              ? tr('Map with no locations to show yet')
              : tr('Map showing {places}', {'places': widget.markers.map((m) => m.kind.role).join(', ')}),
          child: Stack(
            children: [
              Listener(
                // Any touch on the map is the customer taking over the camera.
                onPointerDown: (_) => _userMoved = true,
                child: GoogleMap(
            initialCameraPosition: CameraPosition(
              target: LatLng(
                (bounds.south + bounds.north) / 2,
                (bounds.west + bounds.east) / 2,
              ),
              zoom: 13,
            ),
            markers: CustomerMap.markersFor(_drawn),
            // The way still to go, dashed: direction, not the streets.
            polylines: _route(context),
            myLocationEnabled: false,
            myLocationButtonEnabled: false,
            zoomControlsEnabled: false,
            onMapCreated: (controller) {
              _controller = controller;
              _frame();
            },
                ),
              ),
              Positioned(
                right: 8,
                bottom: 8,
                child: IconButton.filledTonal(
                  key: const Key('map-recentre'),
                  tooltip: tr('Show everyone on the map'),
                  icon: const Icon(Icons.center_focus_strong),
                  onPressed: () {
                    setState(() => _userMoved = false);
                    _framed = const [];
                    _frame();
                  },
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// No map in this build (no Google Maps key): the places as plain text
/// instead, in a small card (customer app audit P0 item 8). It used to say
/// "Map unavailable in this build - no Google Maps key is configured" in a
/// grey box a third of the screen tall: developer wording, shown to
/// customers.
class _Unavailable extends StatelessWidget {
  const _Unavailable({super.key, required this.markers});

  final List<MapMarker> markers;

  static IconData _icon(MapMarkerKind kind) => switch (kind) {
        MapMarkerKind.pickup => Icons.storefront_outlined,
        MapMarkerKind.dropoff => Icons.home_outlined,
        MapMarkerKind.driver => Icons.delivery_dining_outlined,
      };

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    // The driver's moving position means nothing as text; the two fixed
    // places do.
    final places = markers.where((m) => m.kind != MapMarkerKind.driver).toList();

    if (places.isEmpty) return const SizedBox.shrink();

    return Container(
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerLowest,
        borderRadius: TastyRadii.xxlRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          for (final place in places)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 4),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(_icon(place.kind), size: 20, color: scheme.primary),
                  const SizedBox(width: TastySpacing.stackSm),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(place.kind.role, style: text.labelMedium?.copyWith(color: scheme.onSurfaceVariant)),
                        Text(place.label, style: text.bodyMedium),
                      ],
                    ),
                  ),
                ],
              ),
            ),
        ],
      ),
    );
  }
}
