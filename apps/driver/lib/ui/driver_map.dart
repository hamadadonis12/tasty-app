import 'dart:math' as math;

import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import 'street_map.dart';

/// The map behind every main screen (map-first layout).
///
/// Two ways of drawing it, behind one small interface (markers, the leg being
/// driven, the parts covered by the top bar and the sheet):
///
/// - **Google street map** ([StreetMap]) when the build has a Maps key
///   (`--dart-define=GOOGLE_MAPS_CONFIGURED=true` and the key in the native
///   configuration, as in the customer app). See [StreetMapAvailability].
/// - **The app's own drawn map** otherwise, and in tests: a to-scale plan on
///   a square grid with the same markers and line. It is not a street map; a
///   map view with no key would be a grey rectangle with a watermark.
///
/// Either way the line is straight, from the driver to the stop: the road
/// route is what Navigate is for (Google Maps or Waze). See docs/map-first.md.
class DriverMap extends StatelessWidget {
  const DriverMap({
    super.key,
    this.markers = const [],
    this.leg,
    this.padding = EdgeInsets.zero,
    this.emptyMessage,
  });

  /// What to show. The view is fitted so all of them are inside [padding].
  final List<DriverMapMarker> markers;

  /// The leg being driven now, drawn as a straight dashed line.
  final (DriverMapPoint from, DriverMapPoint to)? leg;

  /// The parts of the map covered by other things (the top bar, the bottom
  /// sheet). Markers are kept out of them.
  final EdgeInsets padding;

  /// Shown in the middle when there is nothing to put on the map.
  final String? emptyMessage;

  @override
  Widget build(BuildContext context) {
    if (StreetMapAvailability.enabledOf(context)) {
      return StreetMap(markers: markers, leg: leg, padding: padding, emptyMessage: emptyMessage);
    }

    return LayoutBuilder(
      builder: (context, constraints) {
        final size = constraints.biggest;
        final points = [for (final m in markers) m.point, if (leg != null) leg!.$1, if (leg != null) leg!.$2];
        final frame = MapFrame.fit(points, size, padding);

        return ClipRect(
          child: Stack(
            key: const Key('driver-map'),
            children: [
              Positioned.fill(
                child: CustomPaint(
                  painter: _GroundPainter(
                    frame: frame,
                    leg: leg == null ? null : (frame.toScreen(leg!.$1), frame.toScreen(leg!.$2)),
                  ),
                ),
              ),
              for (final marker in markers) _positioned(frame, marker),
              Positioned(
                left: padding.left + 16,
                bottom: padding.bottom + 12,
                child: ExcludeSemantics(child: _ScaleBar(frame: frame)),
              ),
              if (markers.isEmpty && emptyMessage != null)
                Positioned.fill(
                  child: Padding(
                    padding: padding + const EdgeInsets.all(24),
                    child: Center(child: MapNote(message: emptyMessage!)),
                  ),
                ),
            ],
          ),
        );
      },
    );
  }

  Widget _positioned(MapFrame frame, DriverMapMarker marker) {
    final at = frame.toScreen(marker.point);
    const box = _MarkerView.extent;

    return Positioned(
      left: at.dx - box / 2,
      top: at.dy - box / 2,
      child: _MarkerView(marker: marker),
    );
  }
}

/// Whether this build can show a Google street map: it was given a Maps key.
///
/// Set once, above the app, from `AppConfig.googleMapsConfigured`. Absent -
/// as in every widget test - means no, and the drawn map is used.
class StreetMapAvailability extends InheritedWidget {
  const StreetMapAvailability({super.key, required this.enabled, required super.child});

  final bool enabled;

  static bool enabledOf(BuildContext context) =>
      context.dependOnInheritedWidgetOfExactType<StreetMapAvailability>()?.enabled ?? false;

  @override
  bool updateShouldNotify(StreetMapAvailability oldWidget) => oldWidget.enabled != enabled;
}

/// The note under the map, and the empty message, shared by both maps.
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
        border: Border.all(color: TastyColors.brandInk, width: 1.5),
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

/// "350 m" or "1.2 km" ("1,2 km" in French and Lingala, which write a comma).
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

class _GroundPainter extends CustomPainter {
  _GroundPainter({required this.frame, required this.leg});

  final MapFrame frame;
  final (Offset, Offset)? leg;

  // Pale ground and dark lines: readable in full sun, which is where this is
  // used.
  static const _ground = TastyColors.surfaceContainer;
  static const _gridLine = TastyColors.surfaceDim;

  @override
  void paint(Canvas canvas, Size size) {
    canvas.drawRect(Offset.zero & size, Paint()..color = _ground);

    final stepPixels = frame.gridStepMetres() / frame.metresPerPixel;
    final grid = Paint()
      ..color = _gridLine
      ..strokeWidth = 1;

    // Anchored to the frame's centre, so the squares are true to scale.
    final start = Offset(frame.screenCentre.dx % stepPixels, frame.screenCentre.dy % stepPixels);
    for (var x = start.dx; x <= size.width; x += stepPixels) {
      canvas.drawLine(Offset(x, 0), Offset(x, size.height), grid);
    }
    for (var y = start.dy; y <= size.height; y += stepPixels) {
      canvas.drawLine(Offset(0, y), Offset(size.width, y), grid);
    }

    final leg = this.leg;
    if (leg != null) _dashed(canvas, leg.$1, leg.$2);
  }

  void _dashed(Canvas canvas, Offset from, Offset to) {
    final casing = Paint()
      ..color = TastyColors.surfaceContainerLowest
      ..strokeWidth = 9
      ..strokeCap = StrokeCap.round;
    final line = Paint()
      ..color = TastyColors.brandInk
      ..strokeWidth = 5
      ..strokeCap = StrokeCap.round;

    final length = (to - from).distance;
    if (length < 1) return;

    const dash = 14.0, gap = 10.0;
    final direction = (to - from) / length;
    for (final paint in [casing, line]) {
      for (var d = 0.0; d < length; d += dash + gap) {
        final end = math.min(d + dash, length);
        canvas.drawLine(from + direction * d, from + direction * end, paint);
      }
    }
  }

  @override
  bool shouldRepaint(covariant _GroundPainter old) =>
      old.frame.metresPerPixel != frame.metresPerPixel ||
      old.frame.screenCentre != frame.screenCentre ||
      old.leg != leg;
}

class _MarkerView extends StatelessWidget {
  const _MarkerView({required this.marker});

  final DriverMapMarker marker;

  /// The square each marker is centred in.
  static const double extent = 56;

  @override
  Widget build(BuildContext context) {
    final (icon, fill, ink) = switch (marker.kind) {
      DriverMapMarkerKind.driver => (Icons.navigation, TastyColors.info, Colors.white),
      DriverMapMarkerKind.restaurant => (Icons.storefront, TastyColors.brandInk, Colors.white),
      DriverMapMarkerKind.customer => (Icons.person_pin_circle, TastyColors.brandOrange, TastyColors.brandInk),
    };
    final size = marker.kind == DriverMapMarkerKind.driver ? 30.0 : 40.0;

    return Semantics(
      key: Key('map-marker-${marker.kind.name}'),
      label: marker.label,
      container: true,
      child: SizedBox(
        width: extent,
        height: extent,
        child: Center(
          child: Container(
            width: size,
            height: size,
            decoration: BoxDecoration(
              color: fill,
              shape: BoxShape.circle,
              border: Border.all(color: Colors.white, width: 3),
              boxShadow: const [BoxShadow(color: Color(0x55000000), blurRadius: 6, offset: Offset(0, 2))],
            ),
            child: Icon(icon, size: size * 0.55, color: ink),
          ),
        ),
      ),
    );
  }
}

/// How long one grid square is, so the plan can be read as distance.
class _ScaleBar extends StatelessWidget {
  const _ScaleBar({required this.frame});

  final MapFrame frame;

  @override
  Widget build(BuildContext context) {
    final metres = frame.gridStepMetres();
    final pixels = metres / frame.metresPerPixel;
    final label = metres >= 1000 ? '${(metres / 1000).toStringAsFixed(0)} km' : '${metres.toStringAsFixed(0)} m';

    return Column(
      key: const Key('driver-map-scale'),
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(
          label,
          style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w800, color: TastyColors.brandInk),
        ),
        Container(
          width: pixels,
          height: 6,
          decoration: const BoxDecoration(
            border: Border(
              left: BorderSide(color: TastyColors.brandInk, width: 2),
              right: BorderSide(color: TastyColors.brandInk, width: 2),
              bottom: BorderSide(color: TastyColors.brandInk, width: 2),
            ),
          ),
        ),
      ],
    );
  }
}
