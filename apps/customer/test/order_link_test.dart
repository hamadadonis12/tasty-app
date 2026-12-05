import 'package:customer/features/tracking/live_tracking_screen.dart';
import 'package:customer/screens/customer/home_shell.dart';
import 'package:customer/services/order_link.dart';
import 'package:design_tokens/design_tokens.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import '_fake_network_images.dart';
import 'support/fake_backend.dart';

/// A tapped order notification opens that order (RM-42), including when the
/// tap is what launched the app and Home is not there yet.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('the link', () {
    test('a tap before Home is kept, then opened once', () {
      final link = OrderLink();
      final opened = <String?>[];

      link.open('order-7');
      expect(link.hasPending, isTrue);

      link.attach(opened.add);
      expect(opened, ['order-7']);
      expect(link.hasPending, isFalse);

      // Attaching again (Home rebuilt) does not open it a second time.
      link.attach(opened.add);
      expect(opened, ['order-7']);
    });

    test('once Home is there, a tap opens at once', () {
      final link = OrderLink();
      final opened = <String?>[];

      link.attach(opened.add);
      link.open('order-8');
      link.open(null);

      expect(opened, ['order-8', null]);
    });

    test('after Home has gone, taps wait again', () {
      final link = OrderLink();
      final opened = <String?>[];
      void opener(String? id) => opened.add(id);

      link.attach(opener);
      link.detach(opener);
      link.open('order-9');

      expect(opened, isEmpty);
      expect(link.hasPending, isTrue);
    });
  });

  group('Home', () {
    late FakeBackend backend;
    late OrderLink previous;

    setUp(() async {
      installFakeNetworkImages();
      previous = OrderLink.instance;
      OrderLink.instance = OrderLink();
      backend = FakeBackend();
      await signedInSession(backend);
    });

    tearDown(() {
      OrderLink.instance = previous;
      teardownFakeBackend();
    });

    testWidgets('opens the tracker for the order a notification named', (tester) async {
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));

      // The notification was tapped while the splash was still playing.
      OrderLink.instance.open('order-42');

      await tester.pumpWidget(
        MaterialApp(theme: TastyTheme.lightTheme, home: const HomeShell()),
      );
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 400));

      final tracker = tester.widget<LiveTrackingScreen>(find.byType(LiveTrackingScreen));
      expect(tracker.orderId, 'order-42');
      expect(OrderLink.instance.hasPending, isFalse);
    });
  });
}
