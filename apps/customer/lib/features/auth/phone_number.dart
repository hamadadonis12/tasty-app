/// Turning what somebody types into what the backend expects.
///
/// Kinshasa numbers get written a dozen ways - `0 89 123 4567`, `+243 89 123
/// 4567`, `243891234567`, with dots or dashes. The backend normalises too, but
/// doing it here as well means the customer sees their number echoed back the
/// way it will be stored, and the one-time code is requested for the same
/// string it will later be verified against.
class PhoneNumber {
  const PhoneNumber._(this.e164);

  final String e164;

  /// The Democratic Republic of the Congo. The only market this launches in,
  /// stated once rather than assumed in four places.
  static const defaultCallingCode = '243';

  static PhoneNumber? tryParse(String input) {
    final digitsOnly = input.replaceAll(RegExp(r'[^\d+]'), '');

    if (digitsOnly.isEmpty) return null;

    var national = digitsOnly;

    if (national.startsWith('+')) {
      national = national.substring(1);
    } else if (national.startsWith('00')) {
      national = national.substring(2);
    }

    // A local number written with its trunk prefix: 0 89 ... is 243 89 ...
    if (national.startsWith('0')) {
      national = '$defaultCallingCode${national.substring(1)}';
    } else if (!national.startsWith(defaultCallingCode)) {
      national = '$defaultCallingCode$national';
    }

    // 243 plus nine digits. Shorter is a half-typed number, longer is a typo,
    // and both are worth catching before an SMS is sent to nobody.
    if (national.length != defaultCallingCode.length + 9) return null;

    return PhoneNumber._('+$national');
  }

  static bool isValid(String input) => tryParse(input) != null;

  /// `+243 89 123 4567` - grouped for reading back to the customer.
  String get formatted {
    final national = e164.substring(1 + defaultCallingCode.length);

    return '+$defaultCallingCode ${national.substring(0, 2)} '
        '${national.substring(2, 5)} ${national.substring(5)}';
  }

  @override
  String toString() => e164;
}
