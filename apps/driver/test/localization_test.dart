import 'package:driver/app/locale_controller.dart';
import 'package:driver/data/api_client.dart';
import 'package:driver/data/token_store.dart';
import 'package:driver/l10n/app_localizations.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  tearDown(
    () => LocaleController(
      store: MemoryLanguageStore('en'),
      initial: const Locale('en'),
    ),
  );

  test('French is the default, before anything is chosen', () {
    final controller = LocaleController(store: MemoryLanguageStore());

    expect(controller.locale, const Locale('fr'));
    expect(LocaleController.strings().goOnline, 'Se mettre en ligne');
  });

  test('a saved choice is restored and a new one is stored', () async {
    final store = MemoryLanguageStore('ln');
    final controller = LocaleController(store: store);

    await controller.restore();
    expect(controller.locale, const Locale('ln'));

    await controller.choose(const Locale('en'));
    expect(store.value, 'en');
    expect(LocaleController.strings().goOnline, 'Go online');
  });

  test('an unsupported saved language is ignored', () async {
    final controller = LocaleController(
      store: MemoryLanguageStore('de'),
      deviceLocales: () => const [Locale('de')],
    );

    await controller.restore();

    expect(controller.locale, const Locale('fr'));
  });

  test('with nothing chosen, the phone\'s language is followed (G-52)', () async {
    final controller = LocaleController(
      store: MemoryLanguageStore(),
      deviceLocales: () => const [Locale('de'), Locale('en', 'GB')],
    );

    await controller.restore();

    expect(controller.locale, const Locale('en'));
  });

  test('a saved choice wins over the phone', () async {
    final controller = LocaleController(
      store: MemoryLanguageStore('ln'),
      deviceLocales: () => const [Locale('en')],
    );

    await controller.restore();

    expect(controller.locale, const Locale('ln'));
  });

  test('Lingala, Swahili and Tshiluba each have their own words', () {
    final ln = lookupAppLocalizations(const Locale('ln'));
    final sw = lookupAppLocalizations(const Locale('sw'));
    final lua = lookupAppLocalizations(const Locale('lua'));

    expect(ln.goOnline, 'Kota na ligne');
    expect(ln.offerExpired, 'Offre wana esili.');
    expect(sw.attemptsLeft(1), 'Jaribio 1 limebaki');
    expect(sw.attemptsLeft(3), 'Majaribio 3 yamebaki');
    expect(lua.hello('Ana'), 'Moyo, Ana');
  });

  test('all five languages are offered, each named in its own words', () {
    expect(
      LocaleController.supported.map(LocaleController.nativeName),
      ['Français', 'English', 'Lingála', 'Kiswahili', 'Tshiluba'],
    );
    for (final locale in LocaleController.supported) {
      expect(AppLocalizations.delegate.isSupported(locale), isTrue);
    }
  });

  test('every request carries the chosen language', () async {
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

    await LocaleController(
      store: MemoryLanguageStore(),
    ).choose(const Locale('ln'));
    await client.get('/driver/profile');

    expect(sent.single.headers['Accept-Language'], 'ln');
  });

  testWidgets('Flutter\'s own widgets fall back to French under Lingala', (
    tester,
  ) async {
    late MaterialLocalizations material;

    await tester.pumpWidget(
      MaterialApp(
        locale: const Locale('ln'),
        supportedLocales: LocaleController.supported,
        localizationsDelegates: LocaleController.delegates,
        home: Builder(
          builder: (context) {
            material = MaterialLocalizations.of(context);
            return Text(AppLocalizations.of(context).goOnline);
          },
        ),
      ),
    );

    expect(find.text('Kota na ligne'), findsOneWidget);
    expect(material.okButtonLabel, 'OK');
    expect(material.cancelButtonLabel, 'Annuler');
  });

  testWidgets('Flutter\'s own widgets fall back to French under Tshiluba', (
    tester,
  ) async {
    late MaterialLocalizations material;

    await tester.pumpWidget(
      MaterialApp(
        locale: const Locale('lua'),
        supportedLocales: LocaleController.supported,
        localizationsDelegates: LocaleController.delegates,
        home: Builder(
          builder: (context) {
            material = MaterialLocalizations.of(context);
            return Text(AppLocalizations.of(context).goOnline);
          },
        ),
      ),
    );

    expect(find.text(lookupAppLocalizations(const Locale('lua')).goOnline), findsOneWidget);
    expect(material.cancelButtonLabel, 'Annuler');
  });
}
