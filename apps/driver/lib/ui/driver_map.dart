import 'dart:math' as math;

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../l10n/app_localizations.dart';
import 'driver_ui.dart';
import 'street_map.dart';

/// The map behind every main screen (map-first layout).
///
/// - **Google street map** ([StreetMap]) when the build has a Maps key. The
///   app asks the native side at launch (lib/services/maps_key.dart), so the
///   key in android/local.properties or ios/Flutter/Maps.xcconfig is enough.
///   See [StreetMapAvailability].
/// - **"Map unavailable"** otherwise, and in tests: a calm branded card over
///   a soft background. It used to be a drawn grid "map", which drivers took
///   for a broken screen. Everything the map would show is also in the sheet
///   over it, and Navigate still hands the road route to Google Maps or Waze.
///
/// The markers are still passed in either way, so a screen does not need to
/// know which one it is on. See docs/map-first.md.
class DriverMap extends StatelessWidget {
  const DriverMap({
    super.key,
    this.markers = const [],
    this.leg,
    this.padding = EdgeInsets.zero,
    this.emptyMessage,
    this.areas = const [],
  });

  /// Busy areas, drawn as coloured circles under the markers (the demand
  /// layer, enterprise gaps B2). Not used to fit the view: the driver stays
  /// in the middle. Without a Maps key the sheet lists them instead.
  final List<DriverMapArea> areas;

  /// What to show. The view is fitted so all of them are inside [padding].
  final List<DriverMapMarker> markers;

  /// The leg being driven now, drawn as a straight dashed line.
  final (DriverMapPoint from, DriverMapPoint to)? leg;

  /// The parts of the map covered by other things (the top bar, the bottom
  /// sheet). Markers, and the "Map unavailable" card, are kept out of them.
  final EdgeInsets padding;

  /// Shown in the middle of the street map when there is nothing on it yet.
  final String? emptyMessage;

  @override
  Widget build(BuildContext context) {
    if (StreetMapAvailability.enabledOf(context)) {
      return StreetMap(markers: markers, leg: leg, padding: padding, emptyMessage: emptyMessage, areas: areas);
    }

    return MapUnavailable(padding: padding);
  }
}

/// Whether this build can show a Google street map: it has a Maps key.
///
/// Set once, above the app, from what the native side reports (or the
/// `GOOGLE_MAPS_CONFIGURED` build switch). Absent - as in every widget test -
/// means no, and the "Map unavailable" card is shown.
class StreetMapAvailability extends InheritedWidget {
  const StreetMapAvailability({super.key, required this.enabled, required super.child});

  final bool enabled;

  static bool enabledOf(BuildContext context) =>
      context.dependOnInheritedWidgetOfExactType<StreetMapAvailability>()?.enabled ?? false;

  @override
  bool updateShouldNotify(StreetMapAvailability oldWidget) => oldWidget.enabled != enabled;
}

/// What fills the map's place when the build has no Maps key: a soft
/// branded background and one small card that says so plainly. Never a grid
/// pretending to be a map.
class MapUnavailable extends StatelessWidget {
  const MapUnavailable({super.key, this.padding = EdgeInsets.zero});

  /// The parts covered by the top bar and the sheet; the card sits in what
  /// is left.
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);

    return LayoutBuilder(
      builder: (context, constraints) {
        final size = constraints.biggest;
        var visible = padding.deflateRect(Offset.zero & size);
        // A sheet that covers nearly everything on a small phone: centre the
        // card in the whole area instead, where it is at least not squeezed.
        if (visible.width < 120 || visible.height < 72) visible = Offset.zero & size;

        return Stack(
          key: const Key('map-unavailable'),
          children: [
            const Positioned.fill(child: ExcludeSemantics(child: CustomPaint(painter: _SoftBackground()))),
            Positioned.fromRect(
              rect: visible.deflate(16),
              child: Center(
                // Scaled down, never cut off, whatever room the sheet leaves.
                child: FittedBox(
                  fit: BoxFit.scaleDown,
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxWidth: 300),
                    child: Container(
                      padding: const EdgeInsets.fromLTRB(18, 14, 20, 14),
                      decoration: BoxDecoration(
                        color: TastyColors.surfaceContainerLowest,
                        borderRadius: TastyRadii.xlRadius,
                        boxShadow: DriverShadows.float,
                      ),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Container(
                            width: 44,
                            height: 44,
                            decoration: const BoxDecoration(color: TastyColors.brandOrangeSoft, shape: BoxShape.circle),
                            child: const Icon(Icons.map_outlined, color: TastyColors.brandOrangeDeep, size: 24),
                          ),
                          const SizedBox(width: 12),
                          Flexible(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              mainAxisSize: MainAxisSize.min,
                              children: [
                                Text(
                                  l.mapUnavailable,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w800,
                                    fontSize: 16,
                                    color: TastyColors.brandInk,
                                  ),
                                ),
                                const SizedBox(height: 2),
                                Text(
                                  l.mapUnavailableBody,
                                  style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant, height: 1.3),
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ],
        );
      },
    );
  }
}

/// Warm white with two faint orange rounds: reads as "the brand", not as a
/// map, and stays calm behind the sheet.
class _SoftBackground extends CustomPainter {
  const _SoftBackground();

  @override
  void paint(Canvas canvas, Size size) {
    canvas.drawRect(Offset.zero & size, Paint()..color = TastyColors.brandOrangeTint);
    final round = Paint()..color = TastyColors.brandOrangeSoft.withValues(alpha: 0.55);
    canvas.drawCircle(Offset(size.width * 0.92, size.height * 0.12), size.width * 0.42, round);
    canvas.drawCircle(Offset(size.width * 0.05, size.height * 0.48), size.width * 0.30, round);
  }

  @override
  bool shouldRepaint(covariant _SoftBackground oldDelegate) => false;
}

/// The note in the middle of the street map while there is nothing on it.
class MapNote extends StatelessWidget {
  const MapNote({super.key, required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 10),
      decoration: BoxDecoration(
        color: TastyColors.surfaceContainerLowest,
        borderRadius: TastyRadii.pillRadius,
        boxShadow: DriverShadows.float,
      ),
      child: Text(
        message,
        key: const Key('driver-map-empty'),
        textAlign: TextAlign.center,
        style: const TextStyle(fontWeight: FontWeight.w700, color: TastyColors.brandInk),
      ),
    );
  }
}

/// A place, in degrees.
class DriverMapPoint {
  const DriverMapPoint(this.lat, this.lng);

  final double lat;
  final double lng;
}

enum DriverMapMarkerKind { driver, restaurant, customer }

/// A busy area on the map: a circle around [centre], darker the busier
/// (level 1 to 3).
class DriverMapArea {
  const DriverMapArea({required this.id, required this.centre, required this.radiusMetres, required this.level});

  final String id;
  final DriverMapPoint centre;
  final double radiusMetres;
  final int level;
}

class DriverMapMarker {
  const DriverMapMarker({required this.kind, required this.point, required this.label});

  final DriverMapMarkerKind kind;
  final DriverMapPoint point;

  /// Read out by screen readers, and written under the restaurant and
  /// customer pins.
  final String label;
}

/// How coordinates land on the screen: a flat projection centred on the
/// points shown, which is accurate to a few metres across a city.
class MapFrame {
  MapFrame._({
    required this.originLat,
    required this.originLng,
    required this.metresPerPixel,
    required this.centreMetres,
    required this.screenCentre,
  });

  /// Fit [points] into [size] less [padding], never closer than
  /// [minimumSpanMetres] across, so a driver alone on the map still sees the
  /// streets-worth of grid around them rather than one enormous dot.
  factory MapFrame.fit(
    List<DriverMapPoint> points,
    Size size,
    EdgeInsets padding, {
    double minimumSpanMetres = 1500,
  }) {
    var visible = padding.deflateRect(Offset.zero & size);
    // Never fit into nothing: a sheet that covers most of a small phone
    // still leaves the markers somewhere sensible.
    if (visible.width < 80 || visible.height < 80) visible = Offset.zero & size;

    if (points.isEmpty) {
      final width = visible.width <= 0 ? 1.0 : visible.width;
      return MapFrame._(
        originLat: 0,
        originLng: 0,
        metresPerPixel: minimumSpanMetres / width,
        centreMetres: Offset.zero,
        screenCentre: visible.center,
      );
    }

    var minLat = points.first.lat, maxLat = points.first.lat;
    var minLng = points.first.lng, maxLng = points.first.lng;
    for (final p in points) {
      minLat = math.min(minLat, p.lat);
      maxLat = math.max(maxLat, p.lat);
      minLng = math.min(minLng, p.lng);
      maxLng = math.max(maxLng, p.lng);
    }

    final originLat = (minLat + maxLat) / 2;
    final originLng = (minLng + maxLng) / 2;
    final frame = MapFrame._(
      originLat: originLat,
      originLng: originLng,
      metresPerPixel: 1,
      centreMetres: Offset.zero,
      screenCentre: visible.center,
    );

    final corner1 = frame._metres(DriverMapPoint(minLat, minLng));
    final corner2 = frame._metres(DriverMapPoint(maxLat, maxLng));
    final spanX = math.max((corner2.dx - corner1.dx).abs(), minimumSpanMetres);
    final spanY = math.max((corner2.dy - corner1.dy).abs(), minimumSpanMetres);

    // A quarter more than the points need, so pins are not on the edge.
    final metresPerPixel = math.max(spanX / math.max(visible.width, 1), spanY / math.max(visible.height, 1)) * 1.25;

    return MapFrame._(
      originLat: originLat,
      originLng: originLng,
      metresPerPixel: metresPerPixel,
      centreMetres: Offset.zero,
      screenCentre: visible.center,
    );
  }

  final double originLat;
  final double originLng;
  final double metresPerPixel;
  final Offset centreMetres;
  final Offset screenCentre;

  static const _metresPerDegreeLat = 110574.0;

  double get _metresPerDegreeLng => 111320.0 * math.cos(originLat * math.pi / 180);

  /// East and south of the origin, in metres (south, because the screen's y
  /// grows downwards).
  Offset _metres(DriverMapPoint p) => Offset(
    (p.lng - originLng) * _metresPerDegreeLng,
    -(p.lat - originLat) * _metresPerDegreeLat,
  );

  Offset toScreen(DriverMapPoint p) => screenCentre + (_metres(p) - centreMetres) / metresPerPixel;

  /// The grid's square size: a round number of metres, at least [minPixels]
  /// across on screen.
  double gridStepMetres({double minPixels = 64}) {
    const steps = [50.0, 100.0, 200.0, 500.0, 1000.0, 2000.0, 5000.0, 10000.0, 20000.0, 50000.0];
    for (final step in steps) {
      if (step / metresPerPixel >= minPixels) return step;
    }
    return steps.last;
  }
}

/// Straight-line ("as the crow flies") distance between two points, in metres.
double straightLineMetres(DriverMapPoint a, DriverMapPoint b) {
  const earthRadius = 6371000.0;
  double rad(double degrees) => degrees * math.pi / 180;

  final dLat = rad(b.lat - a.lat);
  final dLng = rad(b.lng - a.lng);
  final h = math.sin(dLat / 2) * math.sin(dLat / 2) +
      math.cos(rad(a.lat)) * math.cos(rad(b.lat)) * math.sin(dLng / 2) * math.sin(dLng / 2);

  return earthRadius * 2 * math.atan2(math.sqrt(h), math.sqrt(1 - h));
}

/// "350 m" or "1.2 km" ("1,2 km" in every language but English, which write a comma).
///
/// Rounded to 50 m below a kilometre: a straight-line figure is a guide, and
/// more digits would suggest a precision it does not have.
String formatDistance(double metres, {String decimalSeparator = '.'}) {
  if (metres < 1000) {
    final rounded = math.max(50, (metres / 50).round() * 50);
    return rounded >= 1000 ? '1${decimalSeparator}0 km' : '$rounded m';
  }

  final km = (metres / 100).round() / 10;
  return '${km.toStringAsFixed(1).replaceAll('.', decimalSeparator)} km';
}

/// The decimal separator for the app's language.
String decimalSeparatorFor(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'en' ? '.' : ',';
