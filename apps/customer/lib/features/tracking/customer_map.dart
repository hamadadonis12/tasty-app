import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../session/customer_services.dart';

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
}

enum MapMarkerKind { pickup, dropoff, driver }

/// The map on the tracking screen.
///
/// An abstraction rather than a Google Maps widget used directly, for two
/// reasons. The journey has to work in a build with no Maps key - and most
/// builds have none, because the key is not committed - so there has to be a
/// fallback that says so rather than a grey rectangle that looks like a bug.
/// And a map is the one surface where inventing data is most tempting: a
/// smooth animation between two stale positions, a drawn route, a
/// traffic-based arrival time. None of that is available here, because none of
/// it comes from the backend.
class CustomerMap extends StatelessWidget {
  const CustomerMap({
    super.key,
    required this.markers,
    this.height = 240,
    this.configuredOverride,
  });

  final List<MapMarker> markers;
  final double height;

  /// For tests and previews, so the fallback can be exercised either way.
  final bool? configuredOverride;

  bool get _configured =>
      configuredOverride ?? CustomerServices.instance.config.googleMapsConfigured;

  @override
  Widget build(BuildContext context) {
    if (!_configured) {
      return _Unavailable(key: const Key('map-unavailable'), height: height);
    }

    /*
     * The real map goes here, behind the same contract.
     *
     * Deliberately not wired to google_maps_flutter yet: the plugin needs a
     * key in native configuration on both platforms, and claiming a map works
     * before it has rendered on a device with a valid key would be the one
     * thing this class exists to prevent. The markers it would draw - and the
     * bounds it would frame - are already decided here, from backend
     * coordinates only.
     *
     * See docs/demo/google-maps-setup.md.
     */
    return _Placeholder(
      key: const Key('map-pending-implementation'),
      height: height,
      markers: markers,
    );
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
}

class _Unavailable extends StatelessWidget {
  const _Unavailable({super.key, required this.height});

  final double height;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Semantics(
      container: true,
      label: 'Map unavailable in this build. The status timeline below is live.',
      child: Container(
        height: height,
        decoration: BoxDecoration(
          color: scheme.surfaceContainerHighest,
          borderRadius: TastyRadii.xxlRadius,
        ),
        child: Center(
          child: Padding(
            padding: const EdgeInsets.all(TastySpacing.gutterCard),
            child: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                Icon(Icons.map_outlined, size: 28, color: scheme.onSurfaceVariant),
                const SizedBox(height: TastySpacing.stackSm),
                Text(
                  'Map unavailable in this build',
                  style: text.titleSmall,
                  textAlign: TextAlign.center,
                ),
                const SizedBox(height: TastySpacing.stackSm),
                Text(
                  // Said plainly, so nobody reads a missing map as a missing
                  // order. The facts below it are live either way.
                  'No Google Maps key is configured. Your order status below is '
                      'live from TastyLife.',
                  style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
                  textAlign: TextAlign.center,
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// What a keyed build shows until the Maps plugin is wired in.
class _Placeholder extends StatelessWidget {
  const _Placeholder({super.key, required this.height, required this.markers});

  final double height;
  final List<MapMarker> markers;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Container(
      height: height,
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHighest,
        borderRadius: TastyRadii.xxlRadius,
      ),
      child: Center(
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Icon(Icons.place_outlined, color: scheme.primary),
            const SizedBox(height: TastySpacing.stackSm),
            Text(
              '${markers.length} live ${markers.length == 1 ? 'point' : 'points'}',
              style: text.labelLarge,
            ),
            for (final marker in markers)
              Text(
                marker.label,
                style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant),
              ),
          ],
        ),
      ),
    );
  }
}
