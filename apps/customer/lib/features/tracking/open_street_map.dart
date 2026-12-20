import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_map/flutter_map.dart' as fm;
import 'package:latlong2/latlong.dart' as ll;

import '../../l10n/tr.dart';
import 'customer_map.dart';

/// The map when the build has no Google Maps key: OpenStreetMap tiles, which
/// need no key, so a test build still shows the restaurant, the address and
/// the driver on a real map instead of a card of words.
///
/// The same markers and the same dashed way still to go as the Google map.
/// A store build should still be given a Google key: OpenStreetMap's own
/// tile servers are for light use (docs/demo/google-maps-setup.md).
class OpenStreetMapView extends StatefulWidget {
  const OpenStreetMapView({
    super.key,
    required this.markers,
    required this.framing,
    required this.route,
    required this.height,
    required this.fullBleed,
    required this.bottomInset,
  });

  final List<MapMarker> markers;
  final List<MapMarker> framing;
  final List<({double lat, double lng})> route;
  final double height;
  final bool fullBleed;
  final double bottomInset;

  @override
  State<OpenStreetMapView> createState() => _OpenStreetMapViewState();
}

class _OpenStreetMapViewState extends State<OpenStreetMapView> {
  final _controller = fm.MapController();
  bool _ready = false;
  bool _userMoved = false;

  static ll.LatLng _at(double lat, double lng) => ll.LatLng(lat, lng);

  EdgeInsets get _padding => EdgeInsets.fromLTRB(48, 96, 48, 48 + widget.bottomInset);

  fm.CameraFit? _fit() {
    final points = [for (final m in widget.framing) _at(m.lat, m.lng)];
    if (points.isEmpty) return null;
    if (points.length == 1) {
      return fm.CameraFit.coordinates(coordinates: points, padding: _padding, maxZoom: 15);
    }
    return fm.CameraFit.coordinates(coordinates: points, padding: _padding, maxZoom: 16);
  }

  void _frame() {
    final fit = _fit();
    if (!_ready || fit == null) return;
    _controller.fitCamera(fit);
  }

  @override
  void didUpdateWidget(OpenStreetMapView oldWidget) {
    super.didUpdateWidget(oldWidget);
    final kindsChanged = oldWidget.framing.length != widget.framing.length;
    if (kindsChanged || !_userMoved) {
      if (kindsChanged) _userMoved = false;
      WidgetsBinding.instance.addPostFrameCallback((_) => _frame());
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  static IconData _icon(MapMarkerKind kind) => switch (kind) {
        MapMarkerKind.pickup => Icons.storefront,
        MapMarkerKind.dropoff => Icons.home_rounded,
        MapMarkerKind.driver => Icons.delivery_dining,
      };

  Widget _pin(BuildContext context, MapMarker m) {
    final scheme = Theme.of(context).colorScheme;
    final color = switch (m.kind) {
      MapMarkerKind.pickup => scheme.primary,
      MapMarkerKind.dropoff => const Color(0xFF1E6FD9),
      MapMarkerKind.driver => const Color(0xFF1B8A3A),
    };
    return Semantics(
      label: '${m.kind.role}: ${m.label}',
      child: Container(
        decoration: BoxDecoration(
          color: color,
          shape: BoxShape.circle,
          border: Border.all(color: Colors.white, width: 3),
          boxShadow: const [BoxShadow(color: Color(0x40000000), blurRadius: 6, offset: Offset(0, 2))],
        ),
        alignment: Alignment.center,
        child: Icon(_icon(m.kind), color: Colors.white, size: 20),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final fit = _fit();
    final first = widget.markers.isNotEmpty ? widget.markers.first : null;

    return ClipRRect(
      key: const Key('map-open-street-map'),
      borderRadius: widget.fullBleed ? BorderRadius.zero : TastyRadii.cardRadius,
      child: SizedBox(
        height: widget.height,
        child: Semantics(
          container: true,
          label: tr('Map showing {places}', {'places': widget.markers.map((m) => m.kind.role).join(', ')}),
          child: Stack(
            children: [
              Listener(
                onPointerDown: (_) => _userMoved = true,
                child: fm.FlutterMap(
                  mapController: _controller,
                  options: fm.MapOptions(
                    // Kinshasa until there is something to frame.
                    initialCenter: first != null ? _at(first.lat, first.lng) : _at(-4.3217, 15.3125),
                    initialZoom: 14,
                    initialCameraFit: fit,
                    onMapReady: () => _ready = true,
                    interactionOptions: const fm.InteractionOptions(
                      flags: fm.InteractiveFlag.all & ~fm.InteractiveFlag.rotate,
                    ),
                  ),
                  children: [
                    fm.TileLayer(
                      urlTemplate: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
                      userAgentPackageName: 'com.tastylife.customer',
                      maxZoom: 19,
                    ),
                    if (widget.route.length >= 2)
                      fm.PolylineLayer(
                        polylines: [
                          fm.Polyline(
                            points: [for (final p in widget.route) _at(p.lat, p.lng)],
                            color: scheme.primary,
                            strokeWidth: 4,
                            pattern: const fm.StrokePattern.dashed(segments: [14, 8]),
                          ),
                        ],
                      ),
                    fm.MarkerLayer(
                      markers: [
                        for (final m in widget.markers)
                          fm.Marker(
                            key: ValueKey('map-pin-${m.id}'),
                            point: _at(m.lat, m.lng),
                            width: 40,
                            height: 40,
                            child: _pin(context, m),
                          ),
                      ],
                    ),
                    Padding(
                      padding: EdgeInsets.only(bottom: widget.bottomInset),
                      child: const fm.SimpleAttributionWidget(source: Text('OpenStreetMap contributors')),
                    ),
                  ],
                ),
              ),
              Positioned(
                right: 8,
                bottom: widget.fullBleed ? null : 8,
                top: widget.fullBleed ? 8 + MediaQuery.paddingOf(context).top + 56 : null,
                child: IconButton.filledTonal(
                  key: const Key('map-recentre'),
                  tooltip: tr('Show everyone on the map'),
                  icon: const Icon(Icons.center_focus_strong),
                  onPressed: () {
                    _userMoved = false;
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
