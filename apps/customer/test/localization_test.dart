import 'dart:io';

import 'package:customer/api/api_client.dart';
import 'package:customer/data/token_store.dart';
import 'package:customer/l10n/strings_fr.dart';
import 'package:customer/l10n/strings_ln.dart';
import 'package:customer/l10n/strings_lua.dart';
import 'package:customer/l10n/strings_sw.dart';
import 'package:customer/l10n/tr.dart';
import 'package:customer/main.dart';
import 'package:customer/screens/customer/language_settings_screen.dart';
import 'package:customer/state/app_state.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Every phrase passed to tr() in lib/, read from the source.
Set<String> phrasesInCode() {
  final literal = RegExp(
    r'''\btr\(\s*('(?:[^'\\\n]|\\.)*'|"(?:[^"\\\n]|\\.)*")''',
  );
  final phrases = <String>{};

  for (final file in Directory(
    'lib',
  ).listSync(recursive: true).whereType<File>()) {
    if (!file.path.endsWith('.dart')) continue;
    for (final match in literal.allMatches(file.readAsStringSync())) {
      final raw = match.group(1)!;
      phrases.add(
        raw
            .substring(1, raw.length - 1)
            .replaceAll(r"\'", "'")
            .replaceAll(r'\"', '"')
            .replaceAll(r'\$', r'$')
            .replaceAll(r'\n', '\n'),
      );
    }
  }

  return phrases;
}

void main() {
  setUp(() => AppLocale.override = null);
  tearDown(() {
    AppLocale.override = 'en';
    AppLocale.languageCode = 'fr';
  });

  test('every phrase on screen has a French translation', () {
    final missing = phrasesInCode()
        .where((p) => !frenchStrings.containsKey(p))
        .toList();

    expect(missing, isEmpty, reason: 'Add these to lib/l10n/strings_fr.dart');
  });

  // The app speaks five languages: English, French, Lingala, Swahili and
  // Tshiluba. Each one has every phrase, with the same {placeholders}.
  final languages = <String, Map<String, String>>{
    'Lingala': lingalaStrings,
    'Swahili': swahiliStrings,
    'Tshiluba': tshilubaStrings,
  };
  final placeholder = RegExp(r'\{[^}]+\}');
  List<String> placeholdersOf(String text) =>
      placeholder.allMatches(text).map((m) => m.group(0)!).toList()..sort();

  for (final MapEntry(key: name, value: strings) in languages.entries) {
    test('every phrase on screen has a $name translation', () {
      final missing = phrasesInCode().where((p) => !strings.containsKey(p)).toList();
      expect(missing, isEmpty, reason: 'Add these to l10n/translations.json, then run tool/l10n_gen.py');
    });

    test('$name has every French phrase, none empty', () {
      final missing = frenchStrings.keys.where((p) => (strings[p] ?? '').trim().isEmpty).toList();
      expect(missing, isEmpty);
    });

    test('$name keeps every placeholder', () {
      final wrong = [
        for (final MapEntry(:key, :value) in strings.entries)
          if (placeholdersOf(key).join() != placeholdersOf(value).join()) key,
      ];
      expect(wrong, isEmpty);
    });
  }

  test('with nothing chosen, the phone\'s language is followed (G-51)', () {
    expect(
      AppState.languageFromPhone(const [Locale('de'), Locale('en', 'US')]),
      AppLanguage.english,
    );
    // Lingala is hidden until its file is complete (staging QA R6): a phone
    // in Lingala gets French, which is what it mostly showed anyway.
    expect(
      AppState.languageFromPhone(const [Locale('ln')]),
      AppLanguageX.lingalaReady ? AppLanguage.lingala : AppLanguage.francais,
    );
    expect(AppState.languageFromPhone(const [Locale('de')]), isNull);
  });

  test('French is used before anything is chosen', () {
    expect(tr('Try again'), 'Réessayer');
  });

  test('placeholders are filled in every language', () {
    AppLocale.languageCode = 'en';
    expect(tr('Sent to {name}', {'name': 'Gombe'}), 'Sent to Gombe');

    AppLocale.languageCode = 'fr';
    expect(tr('Sent to {name}', {'name': 'Gombe'}), 'Envoyée à Gombe');
  });

  test('Lingala, Swahili and Tshiluba each speak their own words', () {
    AppLocale.languageCode = 'ln';
    expect(tr('Try again'), 'Meka lisusu');
    expect(tr('Your bag'), 'Saki na yo');
    expect(tr('Sent to {name}', {'name': 'Gombe'}), 'Etindami na Gombe');

    AppLocale.languageCode = 'sw';
    expect(tr('Try again'), 'Jaribu tena');
    expect(tr('Sent to {name}', {'name': 'Gombe'}), 'Imetumwa kwa Gombe');

    AppLocale.languageCode = 'lua';
    expect(tr('Try again'), 'Teta kabidi');

    // A phrase nobody translated yet still reads (French first, then English).
    AppLocale.languageCode = 'sw';
    expect(tr('Your bag @untranslated'), 'Your bag');
    AppLocale.languageCode = 'ln';
    expect(
      lingalaStrings.keys.where((k) => !frenchStrings.containsKey(k)),
      isEmpty,
    );
  });

  test('a phrase nobody has translated yet still reads, in English', () {
    expect(tr('A sentence added yesterday'), 'A sentence added yesterday');
  });

  test('every request tells the server which language to answer in', () async {
    final sent = <http.BaseRequest>[];
    final client = ApiClient(
      baseUrl: 'https://api.test/api/v1',
      tokenStore: InMemoryTokenStore(),
      httpClient: MockClient((request) async {
        sent.add(request);
        return http.Response(
          '{"data":{}}',
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );

    AppLocale.languageCode = 'ln';
    await client.get('/customer/profile');

    expect(sent.single.headers['Accept-Language'], 'ln');
  });

  testWidgets('choosing a language relabels the screen you are on', (
    tester,
  ) async {
    await tester.binding.setSurfaceSize(const Size(400, 900));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    AppState.instance.setLanguage(AppLanguage.english);
    addTearDown(() => AppState.instance.setLanguage(AppLanguage.francais));

    await tester.pumpWidget(const CustomerApp());
    rootNavigatorKey.currentState!.push(
      MaterialPageRoute<void>(builder: (_) => const LanguageSettingsScreen()),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 500));
    expect(find.text('Choose your language'), findsOneWidget);
    expect(find.text('Language'), findsOneWidget);

    await tester.tap(find.text('Français'));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 500));

    // Still on the same screen - the navigation stack survived - in French.
    expect(find.text('Choisissez votre langue'), findsOneWidget);
    // The app bar does not listen to anything; only the app-wide rebuild
    // reaches it.
    expect(find.text('Langue'), findsOneWidget);
    expect(AppLocale.active, 'fr');

    // Flutter's own widgets follow: the back button's tooltip is French.
    expect(find.byTooltip('Retour'), findsWidgets);

    // Let the splash timers behind the pushed route finish.
    await tester.pump(const Duration(seconds: 5));
  });

  testWidgets('even a widget that depends on nothing is relabelled', (
    tester,
  ) async {
    await tester.binding.setSurfaceSize(const Size(400, 900));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    AppState.instance.setLanguage(AppLanguage.english);
    addTearDown(() => AppState.instance.setLanguage(AppLanguage.francais));

    await tester.pumpWidget(const CustomerApp());
    rootNavigatorKey.currentState!.push(
      MaterialPageRoute<void>(builder: (_) => const _NoDependencies()),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 500));
    expect(find.text('Try again'), findsOneWidget);

    AppState.instance.setLanguage(AppLanguage.francais);
    await tester.pump();
    await tester.pump();

    expect(find.text('Réessayer'), findsOneWidget);
    await tester.pump(const Duration(seconds: 5));
  });
}

/// Reads no theme, no media query, no localisations: nothing but tr() would
/// tell it the language changed.
class _NoDependencies extends StatelessWidget {
  const _NoDependencies();

  @override
  Widget build(BuildContext context) => const _Label();
}

class _Label extends StatelessWidget {
  const _Label();

  @override
  Widget build(BuildContext context) => Directionality(
    textDirection: TextDirection.ltr,
    child: Text(tr('Try again')),
  );
}
