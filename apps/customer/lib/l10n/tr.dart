import 'package:flutter/cupertino.dart' show CupertinoLocalizations;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'strings_fr.dart';
import 'strings_ln.dart';

/// The customer app's words, in the customer's language.
///
/// Strings are written in English in the code and looked up here, the way the
/// API's JSON translation files work: `tr('Place order')`. A phrase with no
/// translation yet shows in English rather than as a key, and Lingala falls
/// back to French - the language most customers in Kinshasa read - before
/// English.
///
/// Placeholders are named: `tr('Sent to {name}', {'name': name})`.
String tr(String english, [Map<String, Object?> args = const {}]) {
  final code = AppLocale.active;

  var text =
      switch (code) {
        'fr' => frenchStrings[english],
        'ln' => lingalaStrings[english] ?? frenchStrings[english],
        _ => null,
      } ??
      english;

  for (final entry in args.entries) {
    text = text.replaceAll('{${entry.key}}', '${entry.value}');
  }

  return text;
}

/// Which language [tr] speaks.
class AppLocale {
  AppLocale._();

  static const supported = [Locale('fr'), Locale('en'), Locale('ln')];

  /// Set by AppState when the customer chooses or the app restores a choice.
  static String languageCode = 'fr';

  /// Tests read English; set once in test/flutter_test_config.dart.
  static String? override;

  static String get active => override ?? languageCode;

  static Locale get locale => Locale(active);

  /// Flutter's own widgets have no Lingala; they borrow French.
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
  bool isSupported(Locale locale) => locale.languageCode == 'ln';

  @override
  Future<T> load(Locale locale) => inner.load(const Locale('fr'));

  @override
  bool shouldReload(covariant LocalizationsDelegate<T> old) => false;
}
