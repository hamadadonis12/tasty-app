import 'tr.dart';

/// A number of points as the app shows it (TastyLife Plus package), in the
/// customer's language: "1 pt", "250 pts", "10,000 pts" in English and
/// "10 000 pts" in French.
///
/// [compact] shortens a long number for small places such as the tab bar:
/// from 10,000 it reads "10k pts" ("10 k pts" in French), from a million
/// "1.2M pts" ("1,2 M pts").
String formatPoints(int points, {bool compact = false}) {
  final number = compact ? compactNumber(points) : groupedNumber(points);
  return points == 1 ? tr('{n} pt', {'n': number}) : tr('{n} pts', {'n': number});
}

/// Thousands grouped the way the language writes them: a comma in English,
/// a narrow space in French (and Lingala, which reads French numbers).
String groupedNumber(int value) {
  final separator = _french ? ' ' : ',';
  final digits = value.abs().toString();
  final buffer = StringBuffer(value < 0 ? '−' : '');
  for (var i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) buffer.write(separator);
    buffer.write(digits[i]);
  }
  return buffer.toString();
}

/// [groupedNumber] below 10,000; above, "10k", "125k", "1.2M" (French
/// "10 k", "1,2 M"), never more than one decimal and none when it is .0.
String compactNumber(int value) {
  final size = value.abs();
  if (size < 10000) return groupedNumber(value);

  final (scaled, unit) = size >= 1000000 ? (value / 1000000, 'M') : (value / 1000, 'k');
  final oneDecimal = scaled.abs() < 100 ? (scaled * 10).truncate() / 10 : scaled.truncateToDouble();
  var text = oneDecimal == oneDecimal.truncateToDouble() ? oneDecimal.toStringAsFixed(0) : oneDecimal.toStringAsFixed(1);
  if (_french) text = text.replaceAll('.', ',');
  return _french ? '$text $unit' : '$text$unit';
}

bool get _french => AppLocale.active != 'en';
