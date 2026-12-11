/// Forgiving matching for search, categories and moods (QA TL-024, TL-044,
/// TL-045). The same rules as the API's App\Support\SearchText:
///
/// - lower case, accents removed ("Crêpe" -> "crepe");
/// - apostrophes, hyphens and other punctuation dropped, and spaces ignored
///   when comparing ("Shawar'Mama" -> "shawarmama", "cheap-eats" ->
///   "cheapeats");
/// - a final "s" taken off each typed word of four letters or more, so
///   "crêpes" finds "crêpe" and "burgers" finds "burger".
///
/// Every typed word must appear somewhere in the text searched.
class SearchText {
  const SearchText._();

  static const _accents = {
    'à': 'a', 'á': 'a', 'â': 'a', 'ã': 'a', 'ä': 'a', 'å': 'a', 'æ': 'ae',
    'ç': 'c',
    'è': 'e', 'é': 'e', 'ê': 'e', 'ë': 'e',
    'ì': 'i', 'í': 'i', 'î': 'i', 'ï': 'i',
    'ñ': 'n',
    'ò': 'o', 'ó': 'o', 'ô': 'o', 'õ': 'o', 'ö': 'o', 'œ': 'oe',
    'ù': 'u', 'ú': 'u', 'û': 'u', 'ü': 'u',
    'ý': 'y', 'ÿ': 'y',
  };

  static final _apostrophes = RegExp("['’`]");
  static final _notLetters = RegExp(r'[^a-z0-9]+');

  /// Lower case, no accents, letters and digits only, one space between words.
  static String normalize(String text) {
    final lower = text.toLowerCase();
    final plain = StringBuffer();
    for (final rune in lower.runes) {
      final char = String.fromCharCode(rune);
      plain.write(_accents[char] ?? char);
    }
    return plain
        .toString()
        .replaceAll(_apostrophes, '')
        .replaceAll(_notLetters, ' ')
        .trim();
  }

  /// The same with no spaces at all: what typed words are looked for in.
  static String compact(String text) => normalize(text).replaceAll(' ', '');

  /// The typed words to look for.
  static List<String> words(String query) {
    final out = <String>[];
    for (var word in normalize(query).split(' ')) {
      if (word.isEmpty) continue;
      if (word.length >= 4 && word.endsWith('s')) {
        word = word.substring(0, word.length - 1);
      }
      if (!out.contains(word)) out.add(word);
    }
    return out;
  }

  /// Whether every word of [query] appears in [haystack]. An empty query
  /// matches nothing.
  static bool matches(String haystack, String query) {
    final wanted = words(query);
    if (wanted.isEmpty) return false;
    final hay = compact(haystack);
    return wanted.every(hay.contains);
  }
}
