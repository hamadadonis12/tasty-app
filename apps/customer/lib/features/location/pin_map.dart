import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';

import '../session/customer_services.dart';
import '../../l10n/tr.dart';

/// A point on the map, in the app's own terms.
@immutable
class MapPoint {
  const MapPoint(this.lat, this.lng);

  final double lat;
  final double lng;

  @override
  bool operator ==(Object other) => other is MapPoint && other.lat == lat && other.lng == lng;

  @override
  int get hashCode => Object.hash(lat, lng);
}

/// A city TastyLife delivers in, and where its map opens.
///
/// Only used to point the camera somewhere sensible when the customer has
/// given no position at all. It is never a delivery point: the pin has to be
/// moved onto a door before anything can be confirmed.
@immutable
class ServiceCity {
  const ServiceCity(this.name, this.centre);

  final String name;
  final MapPoint centre;

  static const all = [
    ServiceCity('Kinshasa', MapPoint(-4.3217, 15.3125)),
    ServiceCity('Brazzaville', MapPoint(-4.2634, 15.2429)),
  ];
}

/// What a map surface is asked to do.
@immutable
class PinMapRequest {
  const PinMapRequest({required this.camera, required this.onPinned, this.height = 260});

  /// Where the camera should be. Changes when the customer jumps to a city,
  /// uses the phone's location or picks a saved address to edit.
  final MapPoint camera;

  /// The point under the pin, each time the customer has moved the map
  /// themselves. Camera moves the app makes do not count.
  final ValueChanged<MapPoint> onPinned;

  final double height;
}

/// Builds the map. Tests swap in a surface they can drive without Google
/// Maps' platform view.
typedef PinMapBuilder = Widget Function(BuildContext context, PinMapRequest request);

/// Drop a pin by moving the map under a fixed marker (audit CA-01).
///
/// The customer used to be able to choose where to deliver only from the
/// phone's GPS. Indoors, with location switched off, or ordering for someone
/// else, that left them with nothing to choose. There is no geocoding provider
/// to turn a typed street into coordinates, so the coordinates come from the
/// map and the words from the customer.
class PinMap extends StatefulWidget {
  const PinMap({super.key, required this.request, this.configuredOverride});

  final PinMapRequest request;

  /// For tests, so the no-key fallback can be checked.
  final bool? configuredOverride;

  @override
  State<PinMap> createState() => _PinMapState();
}

class _PinMapState extends State<PinMap> {
  GoogleMapController? _controller;
  LatLng? _centre;

  /// True from the moment the customer touches the map until the camera
  /// settles. Only then is the centre their choice rather than ours.
  bool _touched = false;

  bool get _configured =>
      widget.configuredOverride ?? CustomerServices.instance.config.googleMapsConfigured;

  @override
  void didUpdateWidget(PinMap oldWidget) {
    super.didUpdateWidget(oldWidget);
    final camera = widget.request.camera;
    if (camera != oldWidget.request.camera) {
      _touched = false;
      _controller?.animateCamera(CameraUpdate.newLatLngZoom(LatLng(camera.lat, camera.lng), 16));
    }
  }

  @override
  void dispose() {
    _controller?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final height = widget.request.height;
    if (!_configured) return _MapUnavailable(height: height);

    final camera = widget.request.camera;
    return ClipRRect(
      borderRadius: TastyRadii.cardRadius,
      child: SizedBox(
        key: const Key('pin-map-google'),
        height: height,
        child: Stack(
          children: [
            Listener(
              onPointerDown: (_) => _touched = true,
              child: GoogleMap(
                initialCameraPosition: CameraPosition(target: LatLng(camera.lat, camera.lng), zoom: 15),
                onMapCreated: (controller) => _controller = controller,
                onCameraMove: (position) => _centre = position.target,
                onCameraIdle: () {
                  final centre = _centre;
                  if (!_touched || centre == null) return;
                  _touched = false;
                  widget.request.onPinned(MapPoint(centre.latitude, centre.longitude));
                },
                myLocationEnabled: false,
                myLocationButtonEnabled: false,
                zoomControlsEnabled: false,
                mapToolbarEnabled: false,
              ),
            ),
            // The pin stays still; the map moves under it. Its point sits on
            // the centre of the map.
            const IgnorePointer(child: Center(child: _CentrePin())),
          ],
        ),
      ),
    );
  }
}

class _CentrePin extends StatelessWidget {
  const _CentrePin();

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Padding(
      // Lifts the icon so its tip, not its middle, marks the point.
      padding: const EdgeInsets.only(bottom: 40),
      child: Icon(Icons.location_on, size: 44, color: scheme.primary),
    );
  }
}

class _MapUnavailable extends StatelessWidget {
  const _MapUnavailable({required this.height});

  final double height;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    return Container(
      key: const Key('pin-map-unavailable'),
      height: height,
      padding: const EdgeInsets.all(TastySpacing.gutterCard),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHighest,
        borderRadius: TastyRadii.cardRadius,
      ),
      child: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.map_outlined, size: 28, color: scheme.onSurfaceVariant),
            const SizedBox(height: TastySpacing.stackSm),
            Text(tr('The map is not available right now'), style: text.titleSmall, textAlign: TextAlign.center),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              tr('Use your location or one of your saved addresses instead.'),
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              textAlign: TextAlign.center,
            ),
          ],
        ),
      ),
    );
  }
}
