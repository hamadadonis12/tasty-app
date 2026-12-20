import 'package:flutter/cupertino.dart' show CupertinoLocalizations;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../l10n/app_localizations.dart';

/// The language the driver chose, kept on the phone.
///
/// One instance for the app. The API client reads [current] so every request
/// carries the same language as the screen, and the server's messages - a
/// refused code, an expired offer - arrive in it rather than in English.
class LocaleController extends ChangeNotifier {
  LocaleController({
    LanguageStore? store,
    Locale initial = const Locale('fr'),
    List<Locale> Function()? deviceLocales,
  }) : _store = store ?? SecureLanguageStore(),
       _deviceLocales = deviceLocales ?? _phoneLocales,
       _locale = initial {
    current = this;
  }

  final List<Locale> Function() _deviceLocales;

  static List<Locale> _phoneLocales() => WidgetsBinding.instance.platformDispatcher.locales;

  /// The first of the phone's languages that the app has, if any (audits
  /// G-52, DA-21). The app used to start in French whatever the phone said.
  static Locale? fromPhone(List<Locale> phone) {
    for (final locale in phone) {
      for (final ours in supported) {
        if (ours.languageCode == locale.languageCode) return ours;
      }
    }
    return null;
  }

  /// French first: it is the language most drivers in Kinshasa read.
  static const supported = [Locale('fr'), Locale('en'), Locale('ln'), Locale('sw'), Locale('lua')];

  /// The instance the API client asks. Null only before the app has started.
  static LocaleController? current;

  final LanguageStore _store;
  Locale _locale;

  Locale get locale => _locale;

  String get languageCode => _locale.languageCode;

  Future<void> restore() async {
    final saved = await _store.read();

    if (saved != null && supported.any((l) => l.languageCode == saved)) {
      _locale = Locale(saved);
      notifyListeners();
      return;
    }

    // Nothing chosen yet: follow the phone, French if it speaks none of ours.
    final phone = fromPhone(_deviceLocales());
    if (phone != null && phone != _locale) {
      _locale = phone;
      notifyListeners();
    }
  }

  Future<void> choose(Locale locale) async {
    if (!supported.contains(locale) || locale == _locale) return;

    _locale = locale;
    notifyListeners();
    await _store.write(locale.languageCode);
  }

  /// How each language names itself, which is how a language list should read.
  static String nativeName(Locale locale) => switch (locale.languageCode) {
    'fr' => 'Français',
    'en' => 'English',
    'ln' => 'Lingála',
    'sw' => 'Kiswahili',
    'lua' => 'Tshiluba',
    _ => locale.languageCode,
  };

  /// Strings for code with no BuildContext - the API client's own messages.
  static AppLocalizations strings() =>
      lookupAppLocalizations(Locale(current?.languageCode ?? 'fr'));

  /// Everything a MaterialApp needs to speak the five languages (English,
  /// French, Lingala, Swahili, Tshiluba).
  ///
  /// Flutter's own widgets - date pickers, "OK" buttons, screen-reader labels -
  /// have no Lingala or Tshiluba. For them, those borrow French: the first
  /// delegate below answers only for `ln` and `lua` and loads the French one,
  /// and the rest are the standard delegates (Swahili has its own).
  static const delegates = <LocalizationsDelegate<dynamic>>[
    AppLocalizations.delegate,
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

abstract class LanguageStore {
  Future<String?> read();

  Future<void> write(String code);
}

class SecureLanguageStore implements LanguageStore {
  SecureLanguageStore([FlutterSecureStorage? storage])
    : _storage = storage ?? const FlutterSecureStorage();

  final FlutterSecureStorage _storage;
  static const _key = 'tastylife.language';

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String code) => _storage.write(key: _key, value: code);
}

/// For tests.
class MemoryLanguageStore implements LanguageStore {
  MemoryLanguageStore([this.value]);

  String? value;

  @override
  Future<String?> read() async => value;

  @override
  Future<void> write(String code) async => value = code;
}
