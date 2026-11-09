import 'dart:async';

import 'package:customer/l10n/tr.dart';

/// Every test in this folder reads the app in English.
///
/// The app starts in French; the assertions in these tests were written
/// against the English source strings. test/localization_test.dart clears the
/// override to check the French and Lingala themselves.
Future<void> testExecutable(FutureOr<void> Function() testMain) async {
  AppLocale.override = 'en';
  await testMain();
}
