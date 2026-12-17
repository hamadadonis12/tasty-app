import 'package:customer/domain/repositories/customer_repositories.dart';
import 'package:customer/features/account/delete_account_flow.dart';
import 'package:customer/screens/customer/account_profile_screen.dart';
import 'package:customer/screens/customer/delivery_address_setup_screen.dart';
import 'package:customer/screens/customer/home_shell.dart';
import 'package:customer/screens/customer/saved_addresses_screen.dart';
import 'package:customer/screens/customer/language_settings_screen.dart';
import 'package:customer/services/location_provider.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:liquid_glass_widgets/liquid_glass_widgets.dart' show GlassTabBar;

import 'support/fake_backend.dart';

import '_fake_network_images.dart';

/// The QA round's last account and app-shell fixes: the tab bar in dark mode
/// (TL-028), Android Back on the Profile tab (TL-053), the account header
/// (TL-057; the separate Settings page is gone, its rows are on Profile) and
/// Saved addresses as a list (TL-038). Profile is the fifth tab since the
/// TastyLife Plus package: Home, Offer zone, Orders, Points, Profile.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  /// WCAG contrast ratio between two opaque colours.
  double contrast(Color a, Color b) {
    final la = a.computeLuminance();
    final lb = b.computeLuminance();
    return (la > lb ? la + 0.05 : lb + 0.05) / (la > lb ? lb + 0.05 : la + 0.05);
  }

  Future<void> pumpShell(WidgetTester tester, {int tab = 0, ThemeMode mode = ThemeMode.light}) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(
        theme: TastyTheme.lightTheme,
        darkTheme: TastyTheme.darkTheme,
        themeMode: mode,
        home: HomeShell(initialIndex: tab),
      ),
    );
    await tester.pump(const Duration(milliseconds: 400));
  }

  GlassTabBar tabBar(WidgetTester tester) => tester.widget<GlassTabBar>(find.byType(GlassTabBar));

  Finder tabLabel(String label) => find.descendant(of: find.byType(GlassTabBar), matching: find.text(label));

  group('tab bar labels in dark mode (TL-028)', () {
    setUp(() async {
      installFakeNetworkImages();
      await signedInSession(FakeBackend());
    });
    tearDown(teardownFakeBackend);

    testWidgets('take the theme\'s ink on a dark pane, readable over light or dark photos', (tester) async {
      await pumpShell(tester, tab: 4, mode: ThemeMode.dark);
      const scheme = TastyTheme.darkScheme;

      final glass = tabBar(tester).settings!.glassColor;
      // The bar floats over food photos: the pane must hold its labels over a
      // white plate as well as a dark one. The white tint it had left white
      // labels on near-white.
      final panes = [Color.alphaBlend(glass, Colors.white), Color.alphaBlend(glass, Colors.black)];

      // Each label is drawn muted on the bar; the open tab (and its
      // neighbours, for the pill's stretch) again in full ink on the layer
      // the pill uncovers.
      // The Points tab's label is the balance (points_tab_test.dart).
      for (final label in ['Home', 'Offer zone', 'Orders', 'Profile']) {
        final inks = tester.widgetList<Text>(tabLabel(label)).map((t) => t.style?.color).toSet();
        expect(inks, contains(scheme.onSurfaceVariant), reason: '$label in the theme\'s ink, not white');
        expect({scheme.onSurface, scheme.onSurfaceVariant}.containsAll(inks), isTrue, reason: '$label: $inks');
        if (label == 'Profile') expect(inks, contains(scheme.onSurface), reason: 'the open tab in full ink');
        for (final ink in inks) {
          for (final pane in panes) {
            expect(contrast(ink!, pane), greaterThanOrEqualTo(4.5), reason: '$label readable on $pane');
          }
        }
      }
      for (final icon in tester.widgetList<IconTheme>(find.descendant(of: find.byType(GlassTabBar), matching: find.byType(IconTheme)))) {
        final color = icon.data.color;
        if (color == null || color.a == 0) continue;
        expect(color, isNot(Colors.white), reason: 'icons in the theme\'s ink too');
      }
    });

    testWidgets('light mode keeps its white glass and dark labels', (tester) async {
      await pumpShell(tester);
      const scheme = TastyTheme.lightScheme;

      final glass = tabBar(tester).settings!.glassColor;
      expect(glass.computeLuminance(), greaterThan(0.9));
      final pane = Color.alphaBlend(glass, scheme.surface);
      final inks = tester.widgetList<Text>(tabLabel('Home')).map((t) => t.style?.color).toSet();
      expect(inks, {scheme.onSurface, scheme.onSurfaceVariant});
      for (final ink in inks) {
        expect(contrast(ink!, pane), greaterThanOrEqualTo(4.5));
      }
    });
  });

  group('Android Back on the tabs (TL-053)', () {
    setUp(() async {
      installFakeNetworkImages();
      await signedInSession(FakeBackend());
    });
    tearDown(teardownFakeBackend);

    testWidgets('on Profile it goes Home instead of closing the app', (tester) async {
      await pumpShell(tester, tab: 4);
      expect(tabBar(tester).selectedIndex, 4);

      final handled = await tester.binding.handlePopRoute();
      await tester.pump();

      expect(handled, isTrue, reason: 'Back stays in the app');
      expect(tabBar(tester).selectedIndex, 0);
      expect(find.byType(HomeShell), findsOneWidget);

      // On Home, Back is the system's again: the app closes, as any Android
      // app does from its first screen.
      expect(await tester.binding.handlePopRoute(), isFalse);
    });

    testWidgets('walks back through the tabs opened, then Home, the same from every tab', (tester) async {
      await pumpShell(tester);

      await tester.tap(tabLabel('Offer zone').first);
      await tester.pump(const Duration(milliseconds: 400));
      await tester.tap(tabLabel('Orders').first);
      await tester.pump(const Duration(milliseconds: 400));
      await tester.tap(tabLabel('Profile').first);
      await tester.pump(const Duration(milliseconds: 400));
      expect(tabBar(tester).selectedIndex, 4);

      for (final expected in [2, 1, 0]) {
        expect(await tester.binding.handlePopRoute(), isTrue);
        await tester.pump(const Duration(milliseconds: 400));
        expect(tabBar(tester).selectedIndex, expected);
      }
      expect(await tester.binding.handlePopRoute(), isFalse);
    });

    testWidgets('closes a screen opened from Profile first, and stays on Profile', (tester) async {
      await pumpShell(tester, tab: 4);

      // No gear any more: the settings are rows on Profile.
      expect(find.byIcon(Icons.settings_outlined), findsNothing);
      final language = find.byKey(const Key('account-language'));
      await tester.scrollUntilVisible(language, 200, scrollable: find.descendant(of: find.byKey(const Key('account-list')), matching: find.byType(Scrollable)).first);
      // The rows are already built, so the scroll jumps without a frame: draw it before tapping.
      await tester.pump();
      await tester.tap(language);
      await tester.pumpAndSettle();
      expect(find.byType(LanguageSettingsScreen), findsOneWidget);

      expect(await tester.binding.handlePopRoute(), isTrue);
      await tester.pumpAndSettle();

      expect(find.byType(LanguageSettingsScreen), findsNothing);
      expect(tabBar(tester).selectedIndex, 4);
    });
  });

  group('Account header when Profile is opened from elsewhere (TL-057)', () {
    setUp(() async => signedInSession(FakeBackend()));
    tearDown(teardownFakeBackend);

    for (final mode in [ThemeMode.light, ThemeMode.dark]) {
      for (final notch in [0.0, 47.0]) {
        testWidgets('does not overlap at 320 px and 2x text, ${mode.name}, notch $notch', (tester) async {
          await tester.binding.setSurfaceSize(const Size(320, 640));
          addTearDown(() => tester.binding.setSurfaceSize(null));
          await tester.pumpWidget(
            MaterialApp(
              theme: TastyTheme.lightTheme,
              darkTheme: TastyTheme.darkTheme,
              themeMode: mode,
              builder: (context, child) => MediaQuery(
                data: MediaQuery.of(context).copyWith(
                  textScaler: const TextScaler.linear(2.0),
                  padding: EdgeInsets.only(top: notch),
                  viewPadding: EdgeInsets.only(top: notch),
                ),
                child: child!,
              ),
              home: Builder(
                builder: (context) => Scaffold(
                  body: Center(
                    child: TextButton(
                      onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const AccountProfileScreen())),
                      child: const Text('Open'),
                    ),
                  ),
                ),
              ),
            ),
          );
          await tester.tap(find.text('Open'));
          await tester.pumpAndSettle();

          final settings = find.byType(AccountProfileScreen);
          final bar = tester.getRect(find.descendant(of: settings, matching: find.byType(AppBar)));
          // The bar's title: "Account" is also the first group's heading.
          final title = tester.getRect(find.descendant(of: find.descendant(of: settings, matching: find.byType(AppBar)), matching: find.text('Account')));
          final back = tester.getRect(find.descendant(of: settings, matching: find.byType(BackButton)));
          final list = find.byKey(const Key('account-list'));

          // Title and Back sit inside the bar, below the notch, side by side.
          expect(back.top, greaterThanOrEqualTo(notch));
          expect(title.top, greaterThanOrEqualTo(notch));
          expect(title.bottom, lessThanOrEqualTo(bar.bottom));
          expect(title.right, lessThanOrEqualTo(320));
          expect(title.left, greaterThanOrEqualTo(back.right));

          // The list starts under the bar, and scrolled it still does: rows
          // never run under the title or Back.
          expect(tester.getRect(list).top, greaterThanOrEqualTo(bar.bottom));
          await tester.drag(list, const Offset(0, -200));
          await tester.pumpAndSettle();
          expect(tester.getRect(list).top, greaterThanOrEqualTo(bar.bottom));
          expect(tester.widget<Scaffold>(find.descendant(of: settings, matching: find.byType(Scaffold))).extendBodyBehindAppBar, isFalse);

          // The bar has a fill, from the theme.
          final scheme = mode == ThemeMode.dark ? TastyTheme.darkScheme : TastyTheme.lightScheme;
          final fill = tester.widget<Material>(find.descendant(of: find.descendant(of: settings, matching: find.byType(AppBar)), matching: find.byType(Material)).first).color;
          expect(fill, scheme.surface);
          expect(tester.takeException(), isNull);
        });
      }
    }
  });

  group('Saved addresses open as a list (TL-038)', () {
    late FakeBackend backend;

    setUp(() => backend = FakeBackend());
    tearDown(teardownFakeBackend);

    Future<void> twoAddresses() async {
      final session = await signedInSession(backend);
      await session.addAddress(
        const AddressDraft(address: '3 Avenue Kasa-Vubu', lat: -4.317, lng: 15.301, label: 'Work'),
        makeDefault: false,
      );
    }

    Future<void> pumpList(WidgetTester tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const SavedAddressesScreen()));
      await tester.pump();
    }

    Future<void> tap(WidgetTester tester, Finder f) async {
      await tester.ensureVisible(f);
      await tester.tap(f);
      await tester.pumpAndSettle();
    }

    testWidgets('Profile > Saved addresses shows the list, not the map form', (tester) async {
      await twoAddresses();
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const AccountProfileScreen()));
      await tester.pump(const Duration(milliseconds: 300));

      await tap(tester, find.byKey(const Key('account-saved-addresses')));

      expect(find.byType(SavedAddressesScreen), findsOneWidget);
      expect(find.byType(DeliveryAddressSetupScreen), findsNothing);
      expect(find.byKey(const Key('saved-address-address-1')), findsOneWidget);
      expect(find.byKey(const Key('saved-address-address-2')), findsOneWidget);
      expect(find.text('12 Avenue du Commerce, Gombe'), findsOneWidget);
      expect(find.text('3 Avenue Kasa-Vubu'), findsOneWidget);
    });

    testWidgets('an address is made the default from the list', (tester) async {
      await twoAddresses();
      await pumpList(tester);

      await tap(tester, find.byKey(const Key('saved-address-default-address-2')));

      expect(backend.addresses.firstWhere((a) => a.id == 'address-2').isDefault, isTrue);
      expect(backend.addresses.firstWhere((a) => a.id == 'address-1').isDefault, isFalse);
      expect(find.text('Work is now your default address.'), findsOneWidget);
      expect(find.text('Work · default'), findsOneWidget);
    });

    testWidgets('an address is deleted from the list after asking, and the last one is kept', (tester) async {
      await twoAddresses();
      await pumpList(tester);

      await tap(tester, find.byKey(const Key('saved-address-delete-address-2')));
      expect(find.text('Delete this address?'), findsOneWidget);
      await tap(tester, find.byKey(const Key('saved-address-delete-confirm')));

      expect(backend.addresses.map((a) => a.id), ['address-1']);
      expect(find.byKey(const Key('saved-address-address-2')), findsNothing);
      expect(find.text('Address deleted.'), findsOneWidget);

      // An order has to go somewhere.
      final deleteLast = tester.widget<IconButton>(find.byKey(const Key('saved-address-delete-address-1')));
      expect(deleteLast.onPressed, isNull);
    });

    testWidgets('Edit opens that address in the form and the list shows the change', (tester) async {
      await twoAddresses();
      await pumpList(tester);

      // Not the one being delivered to (the newest), so the form must load
      // the address it was opened for.
      await tap(tester, find.byKey(const Key('saved-address-edit-address-1')));

      expect(find.byType(DeliveryAddressSetupScreen), findsOneWidget);
      expect(find.text('Edit Home'), findsOneWidget);
      expect(tester.widget<TextField>(find.byKey(const Key('address-line'))).controller!.text, '12 Avenue du Commerce, Gombe');
      expect(find.byKey(const Key('address-add-new')), findsNothing, reason: 'the list is the screen underneath');

      await tester.enterText(find.byKey(const Key('address-line')), '99 Rue du Port');
      await tap(tester, find.byKey(const Key('address-confirm')));

      expect(find.byType(DeliveryAddressSetupScreen), findsNothing);
      expect(find.byType(SavedAddressesScreen), findsOneWidget);
      expect(backend.addresses.firstWhere((a) => a.id == 'address-1').address, '99 Rue du Port');
      expect(find.text('99 Rue du Port'), findsOneWidget);
    });

    testWidgets('Add opens a blank form that saves to the account', (tester) async {
      await signedInSession(backend, location: FixedLocationProvider.at(-4.33, 15.31));
      await pumpList(tester);

      await tap(tester, find.byKey(const Key('saved-addresses-add')));

      expect(find.text('Add an address'), findsWidgets);
      expect(tester.widget<TextField>(find.byKey(const Key('address-line'))).controller!.text, isEmpty);
      expect(find.byKey(const Key('address-save-to-account')), findsNothing, reason: 'adding here always saves it');

      await tester.enterText(find.byKey(const Key('address-line')), '3 Avenue Kasa-Vubu');
      await tap(tester, find.byKey(const Key('address-label-Work')));

      // Without a map, the position of the address being delivered to is
      // not this new one's (staging QA R2, P6): it asks for the location.
      await tap(tester, find.byKey(const Key('address-confirm')));
      expect(backend.addresses, hasLength(1));
      expect(find.textContaining('Use my location'), findsWidgets);

      await tap(tester, find.byKey(const Key('address-use-location')));
      await tap(tester, find.byKey(const Key('address-confirm')));

      expect(find.byType(SavedAddressesScreen), findsOneWidget);
      expect(backend.addresses, hasLength(2));
      expect(backend.addresses.last.label, 'Work');
      expect(backend.addresses.last.lat, -4.33);
      expect(find.text('3 Avenue Kasa-Vubu'), findsOneWidget);
    });

    testWidgets('fits at 320 px with 2x text in dark mode', (tester) async {
      await twoAddresses();
      await tester.binding.setSurfaceSize(const Size(320, 640));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(
          theme: TastyTheme.lightTheme,
          darkTheme: TastyTheme.darkTheme,
          themeMode: ThemeMode.dark,
          builder: (context, child) => MediaQuery(
            data: MediaQuery.of(context).copyWith(textScaler: const TextScaler.linear(2.0)),
            child: child!,
          ),
          home: const SavedAddressesScreen(),
        ),
      );
      await tester.pump();

      expect(tester.takeException(), isNull);
      // The street keeps the card's width; the buttons sit under it.
      final card = tester.getRect(find.byKey(const Key('saved-address-address-1')));
      final street = tester.getRect(find.text('12 Avenue du Commerce, Gombe'));
      final edit = tester.getRect(find.byKey(const Key('saved-address-edit-address-1')));
      expect(street.right, lessThanOrEqualTo(card.right));
      expect(edit.top, greaterThanOrEqualTo(street.bottom));
      final fill = (tester.widget<Container>(find.byKey(const Key('saved-address-address-1'))).decoration! as BoxDecoration).color;
      expect(fill, TastyTheme.darkScheme.surfaceContainerLowest);
    });

    testWidgets('a guest is invited to sign in rather than shown a form', (tester) async {
      final session = installFakeBackend(backend);
      await session.bootstrap();
      await pumpList(tester);

      expect(find.byKey(const Key('saved-addresses-guest')), findsOneWidget);
      expect(find.byKey(const Key('saved-addresses-add')), findsNothing);
    });
  });

  group('other account screens in dark mode', () {
    tearDown(teardownFakeBackend);

    testWidgets('the membership badge takes the theme, not a fixed light peach', (tester) async {
      final backend = FakeBackend()..loyaltyPoints = 120;
      final session = await signedInSession(backend);
      await session.refreshLoyalty();
      await tester.binding.setSurfaceSize(const Size(390, 1400));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(theme: TastyTheme.lightTheme, darkTheme: TastyTheme.darkTheme, themeMode: ThemeMode.dark, home: const AccountProfileScreen()),
      );
      await tester.pump(const Duration(milliseconds: 300));

      final badge = find.byKey(const Key('account-tier'));
      expect(badge, findsOneWidget);
      expect(find.text('Bronze member'), findsOneWidget);
      const scheme = TastyTheme.darkScheme;
      final fill = (tester.widget<Container>(badge).decoration! as BoxDecoration).color!;
      final pane = Color.alphaBlend(fill, scheme.surfaceContainerLowest);
      final ink = tester.widget<Text>(find.descendant(of: badge, matching: find.byType(Text))).style!.color!;
      expect(pane.computeLuminance(), lessThan(0.1), reason: 'a dark pill on the dark card');
      expect(contrast(ink, pane), greaterThanOrEqualTo(4.5));
    });

    for (final mode in [ThemeMode.light, ThemeMode.dark]) {
      testWidgets('Delete my account is written in the theme\'s ink on its red, ${mode.name}', (tester) async {
        await signedInSession(FakeBackend());
        await tester.pumpWidget(
          MaterialApp(
            theme: TastyTheme.lightTheme,
            darkTheme: TastyTheme.darkTheme,
            themeMode: mode,
            home: Builder(
              builder: (context) => Scaffold(
                body: Center(
                  child: TextButton(onPressed: () => confirmDeleteAccount(context), child: const Text('Open')),
                ),
              ),
            ),
          ),
        );
        await tester.tap(find.text('Open'));
        await tester.pumpAndSettle();

        final scheme = mode == ThemeMode.dark ? TastyTheme.darkScheme : TastyTheme.lightScheme;
        final style = tester.widget<FilledButton>(find.byKey(const Key('confirm-delete-account'))).style!;
        final ink = style.foregroundColor!.resolve(const {})!;
        final red = style.backgroundColor!.resolve(const {})!;
        expect(red, scheme.error);
        expect(ink, scheme.onError, reason: 'it was the orange button\'s black');
        expect(contrast(ink, red), greaterThanOrEqualTo(4.5));

        await tester.tap(find.text('Cancel'));
        await tester.pumpAndSettle();
      });
    }
  });
}
