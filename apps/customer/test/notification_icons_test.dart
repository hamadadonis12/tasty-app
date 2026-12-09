import 'dart:io';

import 'package:customer/domain/models/notification_models.dart';
import 'package:customer/screens/customer/notifications_screen.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// A release build of the app refused to build at all.
///
/// The inbox built each row's icon at run time from a code point
/// (`IconData(event.iconCodePoint, ...)`). Debug builds and tests do not
/// mind; `flutter build ios` and `flutter build apk` tree-shake the icon font
/// and stop on any icon that is not a constant.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  tearDown(teardownFakeBackend);

  testWidgets('a message from the server shows the receipt icon',
      (tester) async {
    final backend = FakeBackend()
      ..inbox = [
        InboxNotification(
          id: 'n-1',
          type: 'order.status',
          title: 'Your order is on its way',
          body: 'Burger Lab handed it to your driver.',
          read: false,
          createdAt: DateTime(2026, 12, 5, 12),
        ),
      ];
    await signedInSession(backend);

    await tester.binding.setSurfaceSize(const Size(390, 1600));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(
      MaterialApp(theme: TastyTheme.lightTheme, home: const NotificationsScreen()),
    );
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 600));

    expect(find.text('Your order is on its way'), findsOneWidget);
    expect(find.byIcon(Icons.receipt_long), findsOneWidget);
  });

  test('no icon in the app is built at run time', () {
    // `const IconData(` is fine, and so is the word in a comment; a call
    // with values only known at run time is what stops a release build.
    final runtimeIcon = RegExp(r'(?<!const )\bIconData\(');
    final offences = <String>[];

    for (final entity in Directory('lib').listSync(recursive: true)) {
      if (entity is! File || !entity.path.endsWith('.dart')) continue;
      final lines = entity.readAsLinesSync();
      for (var i = 0; i < lines.length; i++) {
        final code = lines[i].split('//').first;
        if (runtimeIcon.hasMatch(code)) offences.add('${entity.path}:${i + 1}');
      }
    }

    expect(offences, isEmpty, reason: offences.join('\n'));
  });
}
