import 'dart:async';
import 'dart:io';
import 'dart:typed_data';

import 'package:customer/domain/models/order_models.dart';
import 'package:customer/services/card_logo_store.dart';
import 'package:customer/services/live_activity.dart';
import 'package:customer/services/live_order_card.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

const _logoUrl = 'https://cdn.tastylife.test/logos/burger-lab-128.jpeg';

/// A few bytes standing in for a JPEG: the Dart side never decodes the
/// picture (the native side does), it only fetches and stores it.
final _jpeg = Uint8List.fromList(List<int>.generate(2048, (i) => i % 251));

LiveOrderCardContent _content({String? logoUrl = _logoUrl}) => LiveOrderCardContent(
      orderId: 'order-1',
      reference: 'TL-1000',
      status: 'preparing',
      restaurantName: 'Burger Lab',
      headline: 'Preparing',
      etaWindow: '',
      driverName: '',
      onTime: null,
      stage: 'preparing/',
      logoAsset: 'assets/logos/burger-lab.png',
      logoUrl: logoUrl,
    );

/// The restaurant's own logo on the iPhone's Live Activity (close-out): the
/// app downloads it into the App Group when the card starts - small, kept,
/// given up quickly - and the card falls back to the bundled logo.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late Directory images;
  setUp(() => images = Directory.systemTemp.createTempSync('card-images-'));
  tearDown(() => images.deleteSync(recursive: true));

  group('downloading the logo', () {
    test('is stored under downloaded/ and kept for the next order', () async {
      var asked = 0;
      final store = CardLogoStore(
        client: MockClient((request) async {
          asked++;
          expect(request.url.toString(), _logoUrl);
          return http.Response.bytes(_jpeg, 200, headers: {'content-type': 'image/jpeg'});
        }),
      );

      final name = await store.fetch(_logoUrl, imagesPath: images.path);
      expect(name, CardLogoStore.fileNameFor(_logoUrl));
      expect(name, matches(RegExp(r'^logo-[0-9a-f]{16}$')));
      expect(File('${images.path}/downloaded/$name').readAsBytesSync(), _jpeg);
      expect(File('${images.path}/downloaded/$name.part').existsSync(), isFalse);

      // The next order of the same restaurant uses the copy.
      expect(await store.fetch(_logoUrl, imagesPath: images.path), name);
      expect(asked, 1);
    });

    test('an old copy is downloaded again', () async {
      var asked = 0;
      Future<http.Response> answer(http.Request _) async {
        asked++;
        return http.Response.bytes(_jpeg, 200, headers: {'content-type': 'image/jpeg'});
      }

      await CardLogoStore(client: MockClient(answer)).fetch(_logoUrl, imagesPath: images.path);
      final later = CardLogoStore(
        client: MockClient(answer),
        clock: () => DateTime.now().add(const Duration(days: 8)),
      );
      expect(await later.fetch(_logoUrl, imagesPath: images.path), isNotNull);
      expect(asked, 2);
    });

    test('a different logo address is a different file', () {
      expect(CardLogoStore.fileNameFor(_logoUrl), isNot(CardLogoStore.fileNameFor('$_logoUrl?v=2')));
      expect(CardLogoStore.fileNameFor(_logoUrl), CardLogoStore.fileNameFor(_logoUrl));
    });

    test('only https, and only a picture', () async {
      var asked = 0;
      final store = CardLogoStore(
        client: MockClient((_) async {
          asked++;
          return http.Response('<html>not a logo</html>', 200, headers: {'content-type': 'text/html'});
        }),
      );

      expect(await store.fetch('http://cdn.tastylife.test/logo.jpeg', imagesPath: images.path), isNull);
      expect(asked, 0);
      expect(await store.fetch(_logoUrl, imagesPath: images.path), isNull);
      expect(asked, 1);
      expect(Directory('${images.path}/downloaded').existsSync(), isFalse);
    });

    test('a refused answer gives no logo', () async {
      final store = CardLogoStore(client: MockClient((_) async => http.Response('', 404)));
      expect(await store.fetch(_logoUrl, imagesPath: images.path), isNull);
    });

    test('too big is refused, whether the size is announced or not', () async {
      final announced = CardLogoStore(
        maxBytes: 1024,
        client: MockClient((_) async => http.Response.bytes(_jpeg, 200, headers: {'content-type': 'image/jpeg'})),
      );
      expect(await announced.fetch(_logoUrl, imagesPath: images.path), isNull);

      // Sent in pieces without a size: stopped once over.
      final unannounced = CardLogoStore(
        maxBytes: 1024,
        client: MockClient.streaming((request, body) async => http.StreamedResponse(
              Stream.fromIterable([_jpeg.sublist(0, 800), _jpeg.sublist(800, 1600)]),
              200,
              headers: {'content-type': 'image/jpeg'},
            )),
      );
      expect(await unannounced.fetch(_logoUrl, imagesPath: images.path), isNull);
      expect(File('${images.path}/downloaded/${CardLogoStore.fileNameFor(_logoUrl)}').existsSync(), isFalse);
    });

    test('too slow is given up, so the card is not held back', () async {
      final store = CardLogoStore(
        timeout: const Duration(milliseconds: 50),
        client: MockClient((_) async {
          await Future<void>.delayed(const Duration(milliseconds: 400));
          return http.Response.bytes(_jpeg, 200, headers: {'content-type': 'image/jpeg'});
        }),
      );
      final watch = Stopwatch()..start();
      expect(await store.fetch(_logoUrl, imagesPath: images.path), isNull);
      expect(watch.elapsedMilliseconds, lessThan(400));
    });
  });

  group('starting the card', () {
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    const channel = MethodChannel(LiveActivityMirror.channelName);
    late List<MethodCall> calls;
    late Object? appGroup;

    setUp(() {
      calls = [];
      appGroup = {'id': 'group.com.hagobsarkissian.tastylife', 'reachable': true, 'imagesPath': images.path};
      messenger.setMockMethodCallHandler(channel, (call) async {
        calls.add(call);
        return switch (call.method) {
          'isSupported' => true,
          'appGroup' => appGroup,
          'start' => true,
          _ => null,
        };
      });
    });

    tearDown(() => messenger.setMockMethodCallHandler(channel, null));

    LiveActivityMirror mirror(http.Client client) => LiveActivityMirror(
          isIos: () => true,
          sendToken: (_, _) async {},
          forgetToken: (_) async {},
          logos: CardLogoStore(client: client),
        );

    Map<Object?, Object?> started() => calls.firstWhere((c) => c.method == 'start').arguments as Map;

    test('hands the native side the downloaded logo, and the bundled one too', () async {
      final card = mirror(MockClient((_) async => http.Response.bytes(_jpeg, 200, headers: {'content-type': 'image/jpeg'})));
      expect(await card.show(_content()), isTrue);

      expect(card.imagesPath, images.path);
      expect(started()['logoFile'], CardLogoStore.fileNameFor(_logoUrl));
      expect(started()['logoAsset'], 'assets/logos/burger-lab.png');
      expect(File('${images.path}/downloaded/${started()['logoFile']}').existsSync(), isTrue);
    });

    test('a failed download still starts the card, with the bundled logo', () async {
      final card = mirror(MockClient((_) async => throw const SocketException('no signal')));
      expect(await card.show(_content()), isTrue);

      expect(started().containsKey('logoFile'), isFalse);
      expect(started()['logoAsset'], 'assets/logos/burger-lab.png');
    });

    test('nothing is downloaded without an App Group shared with the app, or without a logo', () async {
      var asked = 0;
      final client = MockClient((_) async {
        asked++;
        return http.Response.bytes(_jpeg, 200, headers: {'content-type': 'image/jpeg'});
      });

      appGroup = {'id': 'group.com.hagobsarkissian.tastylife', 'reachable': false, 'imagesPath': images.path};
      final unshared = mirror(client);
      expect(await unshared.show(_content()), isTrue);
      expect(unshared.imagesPath, isNull);
      expect(started().containsKey('logoFile'), isFalse);

      calls.clear();
      appGroup = {'id': 'group.com.hagobsarkissian.tastylife', 'reachable': true, 'imagesPath': images.path};
      expect(await mirror(client).show(_content(logoUrl: null)), isTrue);
      expect(started().containsKey('logoFile'), isFalse);
      expect(asked, 0);
    });
  });

  group('the logo address', () {
    test('comes with the order, https only', () {
      final order = CustomerOrder.fromJson({
        'id': 'order-1',
        'status': 'preparing',
        'restaurant_logo_url': _logoUrl,
      });
      expect(order.restaurantLogoUrl, _logoUrl);
      expect(CustomerOrder.fromJson({'id': 'o', 'restaurant_logo_url': 'http://cdn/logo.jpeg'}).restaurantLogoUrl, isNull);
      expect(CustomerOrder.fromJson({'id': 'o'}).restaurantLogoUrl, isNull);
    });

    test("is carried to the card's content", () {
      final order = CustomerOrder.fromJson({
        'id': 'order-1',
        'reference': 'TL-1000',
        'status': 'preparing',
        'is_active': true,
        'restaurant': 'Burger Lab',
        'restaurant_logo_url': _logoUrl,
      });
      expect(LiveOrderCard.contentFor(order, null, now: DateTime.utc(2026, 12, 12, 12))?.logoUrl, _logoUrl);
    });
  });
}
