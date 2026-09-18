import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:customer/main.dart';

void main() {
  testWidgets('CustomerApp boots into onboarding splash', (tester) async {
    // The onboarding flow is phone-sized; default test viewport is too small.
    await tester.binding.setSurfaceSize(const Size(400, 900));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(const CustomerApp());
    // Splash renders the official TastyLife logo asset (the wordmark is part
    // of the artwork, so it is found by its semantic label) and the city
    // tagline, before the screen auto-advances.
    expect(find.bySemanticsLabel('TastyLife'), findsOneWidget);
    expect(find.text('Kinshasa · Brazzaville'), findsOneWidget);
  });
}
