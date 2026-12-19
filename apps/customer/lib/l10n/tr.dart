import 'package:flutter/cupertino.dart' show CupertinoLocalizations;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'strings_fr.dart';
import 'strings_ln.dart';
import 'strings_lua.dart';
import 'strings_sw.dart';

/// The customer app's words, in the customer's language.
///
/// Strings are written in English in the code and looked up here, the way the
/// API's JSON translation files work: `tr('Place order')`. A phrase with no
/// translation yet shows in English rather than as a key. Lingala, Swahili
/// and Tshiluba fall back to French - the language most customers in the DRC
/// read - before English.
///
/// Placeholders are named: `tr('Sent to {name}', {'name': name})`.
///
/// One English word can need two French ones - "Home" the tab is "Accueil",
/// "Home" the address is "Domicile". The second is written `'Home @address'`:
/// the part after ` @` picks the translation and is never shown.
String tr(String english, [Map<String, Object?> args = const {}]) {
  final code = AppLocale.active;

  var text =
      switch (code) {
        'fr' => frenchStrings[english],
        'ln' => lingalaStrings[english] ?? frenchStrings[english],
        'sw' => swahiliStrings[english] ?? frenchStrings[english],
        'lua' => tshilubaStrings[english] ?? frenchStrings[english],
        _ => null,
      } ??
      english.replaceFirst(_context, '');

  for (final entry in args.entries) {
    text = text.replaceAll('{${entry.key}}', '${entry.value}');
  }

  return text;
}

final _context = RegExp(r' @\w+$');

/// The label an address is saved under (the server keeps Home, Work or
/// Other), in the customer's language (audit CA-33).
String addressLabelText(String? label) => switch (label) {
      'Home' => tr('Home @address'),
      'Work' => tr('Work'),
      'Other' => tr('Other'),
      null || '' => tr('Address'),
      _ => label,
    };

/// Which language [tr] speaks.
class AppLocale {
  AppLocale._();

  static const supported = [Locale('fr'), Locale('en'), Locale('ln'), Locale('sw'), Locale('lua')];

  /// Set by AppState when the customer chooses or the app restores a choice.
  static String languageCode = 'fr';

  /// Tests read English; set once in test/flutter_test_config.dart.
  static String? override;

  static String get active => override ?? languageCode;

  static Locale get locale => Locale(active);

  /// Flutter's own widgets have no Lingala or Tshiluba; they borrow French.
  /// Swahili has its own.
  static const delegates = <LocalizationsDelegate<dynamic>>[
    _FrenchForLingala<MaterialLocalizations>(
      GlobalMaterialLocalizations.delegate,
    ),
    _FrenchForLingala<CupertinoLocalizations>(
      GlobalCupertinoLocalizations.delegate,
    ),
    _FrenchForLingala<WidgetsLocalizations>(
      GlobalWidgetsLocalizations.delegate,
    ),
    GlobalMaterialLocalizations.delegate,
    GlobalCupertinoLocalizations.delegate,
    GlobalWidgetsLocalizations.delegate,
  ];
}

class _FrenchForLingala<T> extends LocalizationsDelegate<T> {
  const _FrenchForLingala(this.inner);

  final LocalizationsDelegate<T> inner;

  @override
  bool isSupported(Locale locale) => locale.languageCode == 'ln' || locale.languageCode == 'lua';

  @override
  Future<T> load(Locale locale) => inner.load(const Locale('fr'));

  @override
  bool shouldReload(covariant LocalizationsDelegate<T> old) => false;
}
