import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';

import '../session/customer_services.dart';
import 'open_street_map.dart';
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
/// And a map is the surface where inventing data is most tempting: a route
/// along the streets, a traffic-based arrival time, a marker pushed past
/// where the driver was last seen. None of that is here. The markers are
/// backend coordinates and the camera frames the ones that exist. When the
/// driver's position moves, the pin glides from the old fix to the new one
/// over a second (plan T1) and stops there - it never runs ahead of the
/// latest fix - and with "reduce motion" on it simply moves.
///
/// The line is the way still to go, as straight legs (package "After
/// ordering"): driver to the restaurant and on to the customer before the
/// food is collected, driver to the customer after. Dashed, because it shows
/// direction and distance, not the streets: the app has no routing provider
/// to ask.
class CustomerMap extends StatefulWidget {
  const CustomerMap({
    super.key,
    required this.markers,
    this.height = 240,
    this.configuredOverride,
    this.frameIds,
    this.fullBleed = false,
    this.bottomInset = 0,
    this.collected = false,
  });

  final List<MapMarker> markers;
  final double height;

  /// For tests and previews, so both paths can be exercised.
  final bool? configuredOverride;

  /// The markers the camera frames, by id (plan T1: the restaurant and home
  /// before pickup, the driver and home after). Null or none present: all.
  final List<String>? frameIds;

  /// Edge to edge at the top of a screen: no rounded corners, and the
  /// re-centre button at the top, clear of the sheet over the map's foot.
  final bool fullBleed;

  /// How much of the map's foot a sheet covers: the camera frames the
  /// places above it, and the map's own logo stays in sight.
  final double bottomInset;

  /// The driver has the food: the line goes straight to the customer.
  final bool collected;

  /// The dashed line's corners: the driver, the restaurant until the food
  /// is collected, then the customer. None without a driver, or with fewer
  /// than two places.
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

  /// The markers [frameIds] picks out of [markers], or all of them.
  static List<MapMarker> framedBy(List<MapMarker> markers, List<String>? frameIds) {
    if (frameIds == null) return markers;
    final picked = markers.where((m) => frameIds.contains(m.id)).toList();
    return picked.isEmpty ? markers : picked;
  }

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

  /// The customer moved the map themselves (audit CA-35). From then on a
  /// moving driver no longer drags the camera back; a button re-centres.
  bool _userMoved = false;

  /// The driver pin's glide from the last fix to the new one (plan T1).
  late final AnimationController _glide;
  MapMarker? _glideFrom;
  MapMarker? _glideTo;

  @override
  void initState() {
    super.initState();
    _glide = AnimationController(vsync: this, duration: const Duration(milliseconds: 900));
  }

  bool get _configured =>
      widget.configuredOverride ?? CustomerServices.instance.config.googleMapsConfigured;

  @override
  void dispose() {
    _glide.dispose();
    _controller?.dispose();
    super.dispose();
  }

  static MapMarker? _driverIn(List<MapMarker> markers) {
    for (final m in markers) {
      if (m.kind == MapMarkerKind.driver) return m;
    }
    return null;
  }

  /// Where the driver pin is drawn right now: part way along a glide, or at
  /// its fix.
  MapMarker? _drawnDriver() {
    final from = _glideFrom;
    final to = _glideTo;
    if (from == null || to == null || !_glide.isAnimating) return null;
    final t = Curves.easeInOut.transform(_glide.value);
    return MapMarker(
      id: to.id,
      lat: from.lat + (to.lat - from.lat) * t,
      lng: from.lng + (to.lng - from.lng) * t,
      label: to.label,
      kind: to.kind,
    );
  }

  /// The markers as drawn this frame: the driver mid-glide, the rest where
  /// the backend put them.
  List<MapMarker> _drawn() {
    final driver = _drawnDriver();
    if (driver == null) return widget.markers;
    return [for (final m in widget.markers) m.kind == MapMarkerKind.driver ? driver : m];
  }

  @override
  void didUpdateWidget(CustomerMap oldWidget) {
    super.didUpdateWidget(oldWidget);

    final before = _driverIn(oldWidget.markers);
    final after = _driverIn(widget.markers);
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    if (before != null && after != null && (before.lat != after.lat || before.lng != after.lng) && !still) {
      // From wherever the pin is drawn now, so a fix arriving mid-glide does
      // not make it jump back first.
      _glideFrom = _drawnDriver() ?? before;
      _glideTo = after;
      _glide.forward(from: 0);
    } else if (after == null || still) {
      _glide.stop();
    }

    // Re-frame only when a real position actually moved. Re-framing on every
    // rebuild would make the camera twitch while nothing had changed.
    if (!_sameMarkers(oldWidget.markers, widget.markers) || !_sameIds(oldWidget.frameIds, widget.frameIds)) _frame();
  }

  static bool _sameIds(List<String>? a, List<String>? b) {
    if (a == null || b == null) return a == b;
    if (a.length != b.length) return false;
    for (var i = 0; i < a.length; i++) {
      if (a[i] != b[i]) return false;
    }
    return true;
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
    final framing = CustomerMap.framedBy(widget.markers, widget.frameIds);
    final bounds = CustomerMap.boundsFor(framing);

    if (controller == null || bounds == null) return;
    if (_sameMarkers(_framed, framing)) return;
    // A new kind of place (the driver appearing) is still shown; the driver
    // merely moving is not worth taking the map away from the customer.
    if (_userMoved && _framed.length == framing.length) return;

    _framed = List.of(framing);

    // A single marker has no area to fit, so the camera centres on it instead
    // of being asked to frame a zero-size box.
    if (framing.length == 1) {
      await controller.animateCamera(
        CameraUpdate.newLatLngZoom(
          LatLng(framing.single.lat, framing.single.lng),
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

  /// The way still to go from where the driver pin is drawn, dashed.
  Set<Polyline> _route(BuildContext context, List<MapMarker> drawn) {
    final points = CustomerMap.routeFor(drawn, collected: widget.collected);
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
      // No Google key: OpenStreetMap needs none, so the build still has a
      // real map. Only a build that turns that off (and the tests) get the
      // places as words.
      if (widget.configuredOverride == null && CustomerServices.instance.config.keyFreeMap && CustomerMap.boundsFor(widget.markers) != null) {
        return OpenStreetMapView(
          markers: _drawn(),
          framing: CustomerMap.framedBy(widget.markers, widget.frameIds),
          route: CustomerMap.routeFor(_drawn(), collected: widget.collected),
          height: widget.height,
          fullBleed: widget.fullBleed,
          bottomInset: widget.bottomInset,
        );
      }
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
          borderRadius: widget.fullBleed ? null : TastyRadii.cardRadius,
        ),
        alignment: Alignment.center,
        child: Semantics(
          label: tr('Map with no locations to show yet'),
          child: const CircularProgressIndicator(),
        ),
      );
    }

    final drawn = _drawn();

    return ClipRRect(
      borderRadius: widget.fullBleed ? BorderRadius.zero : TastyRadii.cardRadius,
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
                child: AnimatedBuilder(
                  animation: _glide,
                  builder: (context, _) => GoogleMap(
            initialCameraPosition: CameraPosition(
              target: LatLng(
                (bounds.south + bounds.north) / 2,
                (bounds.west + bounds.east) / 2,
              ),
              zoom: 13,
            ),
            markers: CustomerMap.markersFor(drawn),
            // The way still to go, dashed: direction, not the streets.
            polylines: _route(context, drawn),
            myLocationEnabled: false,
            myLocationButtonEnabled: false,
            zoomControlsEnabled: false,
            padding: EdgeInsets.only(bottom: widget.bottomInset),
            onMapCreated: (controller) {
              _controller = controller;
              _frame();
            },
                  ),
                ),
              ),
              Positioned(
                right: 8,
                bottom: widget.fullBleed ? null : 8,
                top: widget.fullBleed ? 8 : null,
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
        borderRadius: TastyRadii.cardRadius,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Column(
        // As tall as the addresses, not the whole screen (P0-8).
        mainAxisSize: MainAxisSize.min,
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
