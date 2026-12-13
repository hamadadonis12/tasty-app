import '../../l10n/tr.dart';

/// The time in the city TastyLife serves, whatever clock the phone keeps
/// (staging QA P10, D15, P11).
///
/// The portal and admin show Kinshasa time; the app showed the phone's own,
/// so a phone set to another zone saw 10:25 where the restaurant saw 09:25,
/// and Home said "Good morning" by the phone's clock. Restaurant and order
/// times now use the city's clock, labelled with the city's name when the
/// phone keeps another one.
///
/// The cities served keep one offset all year (Central and East Africa have
/// no summer time), so a fixed table is exact and needs no time-zone
/// database. A zone not in it falls back to the phone's own clock rather
/// than to a guess.
class CityClock {
  CityClock._();

  /// UTC offset, in minutes, of each zone a TastyLife city is in.
  static const offsets = <String, int>{
    'Africa/Kinshasa': 60,
    'Africa/Brazzaville': 60,
    'Africa/Lubumbashi': 120,
    'Africa/Luanda': 60,
    'Africa/Douala': 60,
    'Africa/Lagos': 60,
    'Africa/Kigali': 120,
    'Africa/Bujumbura': 120,
    'Africa/Kampala': 180,
    'Africa/Nairobi': 180,
    'UTC': 0,
  };

  /// The zone of the city being browsed. Kinshasa, the launch city, until
  /// an order or a restaurant says otherwise.
  static String zone = 'Africa/Kinshasa';

  /// Used by [now]; tests set it.
  static DateTime Function() clock = DateTime.now;

  /// Read every time on the phone's own clock, as before. Only for tests
  /// written before the city's clock was used, which build their times on
  /// the machine's clock (test/flutter_test_config.dart turns it on; the
  /// city-clock tests turn it off).
  static bool followPhone = false;

  static int? _offsetOf(String? z) => followPhone ? null : offsets[z ?? zone];

  /// Whether times for [z] (the city's zone by default) are read on the
  /// city's clock rather than the phone's.
  static bool knows(String? z) => _offsetOf(z) != null;

  /// "Kinshasa", from "Africa/Kinshasa".
  static String cityOf(String? z) => (z ?? zone).split('/').last.replaceAll('_', ' ');

  /// [at] as the city's wall clock reads it. The result's hour and minute
  /// are the city's; it is not a moment to compare with others.
  static DateTime wall(DateTime at, {String? timezone}) {
    final offset = _offsetOf(timezone);
    if (offset == null) return at.toLocal();
    final utc = at.toUtc().add(Duration(minutes: offset));
    return DateTime(utc.year, utc.month, utc.day, utc.hour, utc.minute, utc.second);
  }

  /// Now, on the city's clock.
  static DateTime now({String? timezone}) => wall(clock(), timezone: timezone);

  /// Whether the phone's clock reads differently from the city's at [at].
  static bool phoneDiffers(DateTime at, {String? timezone}) {
    final offset = _offsetOf(timezone);
    if (offset == null) return false;
    return at.toLocal().timeZoneOffset.inMinutes != offset;
  }

  /// "09:25" on the city's clock.
  static String hhmm(DateTime at, {String? timezone}) {
    final w = wall(at, timezone: timezone);
    return '${w.hour.toString().padLeft(2, '0')}:${w.minute.toString().padLeft(2, '0')}';
  }

  /// "09:25", or "09:25 Kinshasa time" when the phone keeps another clock,
  /// so nobody reads a restaurant's time as their own.
  static String labelled(DateTime at, {String? timezone}) {
    final time = hhmm(at, timezone: timezone);
    if (!phoneDiffers(at, timezone: timezone)) return time;
    return tr('{time} {city} time', {'time': time, 'city': cityOf(timezone)});
  }
}
