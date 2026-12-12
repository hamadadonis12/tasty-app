import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';

import '../../domain/models/driver_ops_models.dart';
import '../../l10n/app_localizations.dart';
import '../../services/location_service.dart';
import '../../ui/driver_map.dart';
import '../../ui/driver_ui.dart';
import '../../ui/map_sheet.dart';
import '../session/driver_session.dart';

// The demand layer on the home map (enterprise gaps B2): busy areas of the
// driver's city, by where orders are collected.
//
// - A button on the map switches it on and off ([DemandToggleButton]).
// - On a street map the areas are orange circles ([demandAreasOnMap]).
// - In the sheet, always, "Busy areas near you" ([BusyAreasCard]): the
//   list is the whole layer when the build has no Maps key, and is read by
//   screen readers either way.
//
// The driver's position is never sent for this. Nearness is worked out
// here, on the phone, and only when the driver has allowed the app to use
// their location; otherwise the list is in order of busyness and says how
// to see the nearest.

/// The circles for the map, when the layer is on.
List<DriverMapArea> demandAreasOnMap(DemandMap? map) => [
  if (map != null)
    for (final area in map.areas)
      DriverMapArea(
        id: area.cell,
        centre: DriverMapPoint(area.lat, area.lng),
        radiusMetres: map.radiusMetres.toDouble(),
        level: area.level,
      ),
];

/// The busy areas, nearest first when the driver's position is known (and
/// allowed), busiest first otherwise. At most [limit].
List<({DemandArea area, double? metres})> busyAreasInOrder(DemandMap map, DriverPosition? position, {int limit = 5}) {
  final rows = [
    for (final area in map.areas)
      (
        area: area,
        metres: position == null
            ? null
            : straightLineMetres(DriverMapPoint(position.lat, position.lng), DriverMapPoint(area.lat, area.lng)),
      ),
  ];

  rows.sort((a, b) {
    final da = a.metres, db = b.metres;
    if (da != null && db != null) return da.compareTo(db);
    final byLevel = b.area.level.compareTo(a.area.level);
    return byLevel != 0 ? byLevel : (b.area.busyNow ? 1 : 0).compareTo(a.area.busyNow ? 1 : 0);
  });

  return rows.take(limit).toList();
}

/// The map button that shows or hides busy areas.
class DemandToggleButton extends StatelessWidget {
  const DemandToggleButton({super.key, required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final on = session.showDemand;

    return Semantics(
      toggled: on,
      child: MapFloatingButton(
        key: const Key('demand-toggle'),
        icon: on ? Icons.local_fire_department : Icons.local_fire_department_outlined,
        tooltip: on ? l.demandHide : l.demandShow,
        onPressed: () => session.setShowDemand(!on),
      ),
    );
  }
}

/// "Busy areas near you", in the home sheet while the layer is on.
class BusyAreasCard extends StatelessWidget {
  const BusyAreasCard({super.key, required this.session});

  final DriverSession session;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final map = session.demandMap;
    // Only a position the driver allowed: the session has none otherwise.
    final allowed = session.locationAccess == LocationAccess.granted;
    final position = allowed ? session.location?.position : null;
    final separator = decimalSeparatorFor(context);

    final Widget body;
    if (map == null) {
      body = Padding(
        padding: const EdgeInsets.symmetric(vertical: 8),
        child: Text(
          session.demandFailed ? l.busyAreasFailed : l.busyAreasLoading,
          key: const Key('busy-areas-status'),
          style: const TextStyle(color: TastyColors.onSurfaceVariant),
        ),
      );
    } else if (map.areas.isEmpty) {
      body = Padding(
        padding: const EdgeInsets.symmetric(vertical: 8),
        child: Text(l.busyAreasNone, key: const Key('busy-areas-none'), style: const TextStyle(color: TastyColors.onSurfaceVariant)),
      );
    } else {
      body = Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          for (final row in busyAreasInOrder(map, position))
            _BusyAreaRow(area: row.area, distance: row.metres == null ? null : formatDistance(row.metres!, decimalSeparator: separator)),
        ],
      );
    }

    return Column(
      key: const Key('busy-areas'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        DriverSectionTitle(position == null ? l.busyAreasTitleCity : l.busyAreasTitle),
        if (map?.waitingOrders != null && map!.waitingOrders! > 0)
          Padding(
            padding: const EdgeInsets.only(bottom: 6),
            child: Text(
              l.busyAreasWaiting(map.waitingOrders!),
              key: const Key('busy-areas-waiting'),
              style: const TextStyle(fontWeight: FontWeight.w700, color: TastyColors.brandOrangeDeep),
            ),
          ),
        body,
        if (map != null && map.areas.isNotEmpty && position == null)
          Padding(
            padding: const EdgeInsets.only(top: 6),
            child: Text(l.busyAreasLocationNote, key: const Key('busy-areas-location-note'), style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant)),
          ),
        Padding(
          padding: const EdgeInsets.only(top: 6),
          child: Text(l.busyAreasPrivacy, style: const TextStyle(fontSize: 12, color: TastyColors.onSurfaceVariant)),
        ),
      ],
    );
  }
}

class _BusyAreaRow extends StatelessWidget {
  const _BusyAreaRow({required this.area, this.distance});

  final DemandArea area;
  final String? distance;

  @override
  Widget build(BuildContext context) {
    final l = AppLocalizations.of(context);
    final level = switch (area.level) {
      3 => l.busyAreaVeryBusy,
      2 => l.busyAreaBusy,
      _ => l.busyAreaSome,
    };
    final when = area.busyNow ? l.busyAreaNow : l.busyAreaUsually;
    final where = distance == null ? null : l.busyAreaAway(distance!);

    return Semantics(
      container: true,
      label: [level, when, ?where].join(', '),
      excludeSemantics: true,
      child: Container(
        key: Key('busy-area-${area.cell}'),
        constraints: const BoxConstraints(minHeight: 48),
        padding: const EdgeInsets.symmetric(vertical: 6),
        child: Row(
          children: [
            Container(
              width: 14,
              height: 14,
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                color: TastyColors.brandOrange.withValues(alpha: 0.35 + 0.2 * area.level.clamp(1, 3).toDouble()),
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(level, style: const TextStyle(fontWeight: FontWeight.w800)),
                  Text(when, style: const TextStyle(fontSize: 13, color: TastyColors.onSurfaceVariant)),
                ],
              ),
            ),
            if (where != null) Text(where, style: const TextStyle(fontWeight: FontWeight.w700)),
          ],
        ),
      ),
    );
  }
}
