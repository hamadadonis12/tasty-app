import 'dart:async';

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';

import 'driver_map.dart';

/// The Google street map, for builds that have a Maps key (map-first
/// layout). [DriverMap] chooses it; screens never use it directly, so they
/// do not know which map they are on.
///
/// Shows the driver, the restaurant, the
/// customer once their address is released, and a dashed straight line for
/// the leg being driven. The line is straight on purpose: a road route needs
/// a routing service this app does not call, and Navigate already hands the
/// road route to Google Maps or Waze. The view moves to keep every marker in
/// the part of the map the top bar and the sheet leave visible.
class StreetMap extends StatefulWidget {
  const StreetMap({
    super.key,
    required this.markers,
    required this.leg,
    required this.padding,
    this.emptyMessage,
    this.areas = const [],
  });

  final List<DriverMapMarker> markers;

  /// Busy areas, as circles (enterprise gaps B2).
  final List<DriverMapArea> areas;
  final (DriverMapPoint from, DriverMapPoint to)? leg;
  final EdgeInsets padding;
  final String? emptyMessage;

  @override
  State<StreetMap> createState() => _StreetMapState();
}

class _StreetMapState extends State<StreetMap> {
  GoogleMapController? _controller;

  /// Kinshasa (Gombe), where the map opens before there is anything to show.
  static const _start = LatLng(-4.3167, 15.3);

  List<DriverMapPoint> get _points => [
    for (final m in widget.markers) m.point,
    if (widget.leg != null) widget.leg!.$1,
    if (widget.leg != null) widget.leg!.$2,
  ];

  @override
  void didUpdateWidget(covariant StreetMap oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (_signature(oldWidget) != _signature(widget) || oldWidget.padding != widget.padding) {
      _fit();
    }
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  static String _signature(StreetMap map) => [
    for (final m in map.markers) '${m.kind.name}:${m.point.lat},${m.point.lng}',
  ].join('|');

  /// Bring every marker into view: one point at street level, several fitted
  /// together.
  void _fit() {
    final controller = _controller;
    final points = _points;
    if (controller == null || points.isEmpty) return;

    var south = points.first.lat, north = points.first.lat;
    var west = points.first.lng, east = points.first.lng;
    for (final p in points) {
      if (p.lat < south) south = p.lat;
      if (p.lat > north) north = p.lat;
      if (p.lng < west) west = p.lng;
      if (p.lng > east) east = p.lng;
    }

    // All in one place (the driver standing at the restaurant): a bounds of
    // no size cannot be fitted, so centre on it instead.
    final update = (north - south).abs() < 0.0005 && (east - west).abs() < 0.0005
        ? CameraUpdate.newLatLngZoom(LatLng(points.first.lat, points.first.lng), 15)
        : CameraUpdate.newLatLngBounds(
            LatLngBounds(southwest: LatLng(south, west), northeast: LatLng(north, east)),
            56,
          );

    // The map may not have its size yet on the first frame; the next update
    // fits it again, so a refusal here is not worth stopping for.
    unawaited(controller.animateCamera(update).catchError((Object _) {}));
  }

  @override
  Widget build(BuildContext context) {
    final points = _points;
    final first = points.isEmpty ? _start : LatLng(points.first.lat, points.first.lng);
    final leg = widget.leg;

    return Stack(
      key: const Key('street-map'),
      children: [
        Positioned.fill(
          child: GoogleMap(
            initialCameraPosition: CameraPosition(target: first, zoom: 14),
            padding: widget.padding,
            // The driver is a marker of our own, the same on both maps; the
            // phone's own blue dot would need the location permission handled
            // a second time.
            myLocationEnabled: false,
            myLocationButtonEnabled: false,
            zoomControlsEnabled: false,
            mapToolbarEnabled: false,
            compassEnabled: false,
            markers: {
              for (final marker in widget.markers)
                Marker(
                  markerId: MarkerId(marker.kind.name),
                  position: LatLng(marker.point.lat, marker.point.lng),
                  icon: BitmapDescriptor.defaultMarkerWithHue(switch (marker.kind) {
                    DriverMapMarkerKind.driver => BitmapDescriptor.hueAzure,
                    DriverMapMarkerKind.restaurant => BitmapDescriptor.hueViolet,
                    DriverMapMarkerKind.customer => BitmapDescriptor.hueOrange,
                  }),
                  infoWindow: InfoWindow(title: marker.label),
                ),
            },
            // Busy areas: orange, stronger the busier, under the markers.
            circles: {
              for (final area in widget.areas)
                Circle(
                  circleId: CircleId('demand-${area.id}'),
                  center: LatLng(area.centre.lat, area.centre.lng),
                  radius: area.radiusMetres,
                  fillColor: TastyColors.brandOrange.withValues(alpha: 0.12 + 0.12 * area.level.clamp(1, 3).toDouble()),
                  strokeColor: TastyColors.brandOrangeDeep.withValues(alpha: 0.5),
                  strokeWidth: 1,
                  zIndex: 0,
                ),
            },
            polylines: {
              if (leg != null)
                Polyline(
                  polylineId: const PolylineId('leg'),
                  points: [LatLng(leg.$1.lat, leg.$1.lng), LatLng(leg.$2.lat, leg.$2.lng)],
                  color: TastyColors.brandInk,
                  width: 6,
                  patterns: [PatternItem.dash(24), PatternItem.gap(14)],
                ),
            },
            onMapCreated: (controller) {
              _controller = controller;
              _fit();
            },
          ),
        ),
        if (widget.markers.isEmpty && widget.emptyMessage != null)
          Positioned.fill(
            child: IgnorePointer(
              child: Padding(
                padding: widget.padding + const EdgeInsets.all(24),
                child: Center(child: MapNote(message: widget.emptyMessage!)),
              ),
            ),
          ),
      ],
    );
  }
}
