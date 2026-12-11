import 'package:customer/features/catalogue/search_text.dart';
import 'package:flutter_test/flutter_test.dart';

/// Search, categories and moods forgive accents, apostrophes, hyphens and
/// plurals (QA TL-024, TL-044, TL-045), with the API's rules.
void main() {
  test('the search box placeholder examples find what they name', () {
    expect(SearchText.matches("Shawar'Mama", 'shawarma'), isTrue);
    expect(SearchText.matches('Crêpe au chocolat', 'crêpes'), isTrue);
    expect(SearchText.matches('Crêpe au chocolat', 'CREPE'), isTrue);
    expect(SearchText.matches('Cheese Burger EK', 'burgers'), isTrue);
    expect(SearchText.matches('Burger Lab', 'burger lab'), isTrue);
  });

  test('mood words find tag codes and names in either language', () {
    // A restaurant's tags as the app holds them: codes and names, lower case.
    const tags = 'cheap-eats petits prix date-night en amoureux cafe café late-night';
    expect(SearchText.matches(tags, 'Cheap eats'), isTrue);
    expect(SearchText.matches(tags, 'cheap-eats'), isTrue);
    expect(SearchText.matches(tags, 'Date night'), isTrue);
    expect(SearchText.matches(tags, 'Cafés'), isTrue);
    expect(SearchText.matches(tags, 'late-night'), isTrue);
    expect(SearchText.matches(tags, 'spicy'), isFalse);
  });

  test('every typed word must appear, and nothing typed matches nothing', () {
    expect(SearchText.matches('Burger Lab', 'burger pizza'), isFalse);
    expect(SearchText.matches('Burger Lab', ''), isFalse);
    expect(SearchText.matches('Burger Lab', "'-"), isFalse);
  });

  test('words are brought to a plain form', () {
    expect(SearchText.words('Crêpes'), ['crepe']);
    expect(SearchText.words('Cheap-eats'), ['cheap', 'eat']);
    expect(SearchText.words('bus'), ['bus']);
    expect(SearchText.compact('Shawarma de bœuf'), 'shawarmadeboeuf');
  });
}
