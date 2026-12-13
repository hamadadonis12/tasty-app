import 'dart:async';

import 'package:customer/l10n/tr.dart';
import 'package:customer/features/catalogue/city_clock.dart';

/// Every test in this folder reads the app in English.
///
/// The app starts in French; the assertions in these tests were written
/// against the English source strings. test/localization_test.dart clears the
/// override to check the French and Lingala themselves.
Future<void> testExecutable(FutureOr<void> Function() testMain) async {
  AppLocale.override = 'en';
  // Times on the test machine's clock, as these tests were written; the
  // city-clock tests (shell_and_home_fixes_test.dart) turn it off.
  CityClock.followPhone = true;
  await testMain();
}
