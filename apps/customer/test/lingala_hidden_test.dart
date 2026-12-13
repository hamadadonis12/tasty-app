import 'package:customer/screens/customer/language_settings_screen.dart';
import 'package:customer/state/app_state.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Staging QA R6: Lingala was almost untranslated ("Lokota" and "Ndako"
/// changed, the rest fell back to French). It is hidden until the file is
/// complete; one switch brings it back.
void main() {
  tearDown(() => AppLanguageX.lingalaReady = false);

  Future<void> pump(WidgetTester tester) async {
    await tester.pumpWidget(MaterialApp(theme: TastyTheme.lightTheme, home: const LanguageSettingsScreen()));
    await tester.pump();
  }

  testWidgets('is not offered while its translation is unfinished', (tester) async {
    await pump(tester);

    expect(find.text('Français'), findsOneWidget);
    expect(find.text('English'), findsWidgets);
    expect(find.text('Lingála'), findsNothing);
    expect(AppLanguageX.offered, [AppLanguage.francais, AppLanguage.english]);
  });

  test('a phone or a saved choice in Lingala gets French meanwhile', () {
    expect(AppLanguageX.offeredFromCode('ln'), AppLanguage.francais);
    expect(AppLanguageX.offeredFromCode('en'), AppLanguage.english);
    expect(AppLanguageX.offeredFromCode('de'), isNull);
  });

  testWidgets('comes back with one switch, the code untouched', (tester) async {
    AppLanguageX.lingalaReady = true;
    await pump(tester);

    expect(find.text('Lingála'), findsOneWidget);
    expect(AppLanguageX.offeredFromCode('ln'), AppLanguage.lingala);
  });
}
