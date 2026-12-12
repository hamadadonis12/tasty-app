import 'package:customer/api/result.dart';
import 'package:customer/data/api_after_order_repository.dart';
import 'package:customer/data/api_engagement_repository.dart';
import 'package:customer/domain/models/after_order_models.dart';
import 'package:customer/domain/models/catalogue_models.dart';
import 'package:customer/domain/models/engagement_models.dart';
import 'package:customer/domain/models/order_models.dart';
import 'package:customer/features/catalogue/catalogue_assembler.dart';
import 'package:customer/features/orders/order_rating_card.dart';
import 'package:customer/features/rewards/referral_card.dart';
import 'package:customer/features/session/customer_services.dart';
import 'package:customer/models/menu_item.dart';
import 'package:customer/state/app_state.dart';
import 'package:customer/widgets/dish_details.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'support/fake_backend.dart';

/// Cuisines, tags, districts and ratings from the API (G-111), menu details
/// and combos (G-125), rating an order (G-111), referrals and tiers (G-127).
void main() {
  group('the catalogue is the backend\'s, not the demo\'s (G-111)', () {
    final source = ServiceableRestaurant.fromJson(const {
      'id': 'r-1',
      'branch_id': 'b-1',
      'slug': 'burger-lab',
      'name': 'Burger Lab',
      'branch': 'Gombe branch',
      'is_open': true,
      'orderable': true,
      'promoted': false,
      'cuisines': [
        {'code': 'grill', 'name': 'Grillades'},
      ],
      'tags': [
        {'code': 'late-night', 'name': 'Tard le soir'},
      ],
      'district': {'id': 'd-1', 'name': 'Gombe'},
      'rating': {'average': 4.5, 'count': 2},
      'currency': 'CDF',
    });

    test('a restaurant carries its cuisines, district and real rating', () {
      final restaurant = CatalogueAssembler.restaurant(source);

      expect(restaurant.cuisine, 'Grillades');
      expect(restaurant.district, 'Gombe');
      expect(restaurant.rating, 4.5);
      expect(restaurant.reviewCount, 2);
      expect(restaurant.tags, containsAll(<String>['grill', 'late-night', 'tard le soir']));
      // The bundled demo storefront's "Burgers & Wings" and 4.7 are gone.
      expect(restaurant.cuisine, isNot(contains('Wings')));
    });

    test('nobody has rated yet means no stars, not a made-up number', () {
      final unrated = ServiceableRestaurant.fromJson(const {
        'id': 'r-2',
        'branch_id': 'b-2',
        'slug': 'new-place',
        'name': 'New place',
        'branch': 'Limete',
        'rating': {'average': null, 'count': 0},
      });
      final restaurant = CatalogueAssembler.restaurant(unrated);

      expect(restaurant.hasRating, isFalse);
      expect(restaurant.district, 'Limete');
      expect(restaurant.cuisine, '');
    });
  });

  group('menu details (G-125)', () {
    final dto = MenuItemDto.fromJson(const {
      'id': 'i-1',
      'name': 'Omelette',
      'price_centimes': 500000,
      'available': true,
      'allergens': [
        {'code': 'eggs', 'label': 'Œufs'},
        {'code': 'milk', 'label': 'Lait'},
      ],
      'dietary': [
        {'code': 'vegetarian', 'label': 'Végétarien'},
      ],
      'photos': [
        {'id': 'p-1', 'url': 'https://cdn.example/omelette.jpg'},
        {'id': 'p-2', 'url': 'http://insecure.example/x.jpg'},
      ],
      'serving_times': [
        {'weekday': 0, 'starts_at': '07:00', 'ends_at': '11:00'},
        {'weekday': 1, 'starts_at': '07:00', 'ends_at': '11:00'},
      ],
    });

    test('allergens, dietary marks, photos and serving times are read', () {
      expect(dto.allergens, ['Œufs', 'Lait']);
      expect(dto.dietary, ['Végétarien']);
      // Only secure photo addresses are shown.
      expect(dto.photoUrls, ['https://cdn.example/omelette.jpg']);
      expect(dto.servingTimes, hasLength(2));
    });

    test('serving times read as days and one range', () {
      final item = CatalogueAssembler.menuItem(dto, 'Breakfast', 'burger-lab');
      expect(item.servingNote, 'Mon, Tue 07:00–11:00');
      expect(item.allergens, ['Œufs', 'Lait']);
      expect(CatalogueAssembler.servingNote(const []), isNull);
    });

    test('a combo is read with what is in it', () {
      final menu = BranchMenu.fromJson(const {
        'restaurant': {'id': 'r-1', 'name': 'Burger Lab'},
        'branch': {'id': 'b-1', 'name': 'Gombe', 'currency': 'CDF'},
        'categories': [],
        'combos': [
          {
            'id': 'c-1',
            'name': 'Lunch deal',
            'price_centimes': 1000000,
            'items': [
              {'item_id': 'i-1', 'name': 'Burger', 'quantity': 1},
              {'item_id': 'i-2', 'name': 'Fries', 'quantity': 2},
            ],
          },
        ],
      });

      expect(menu.combos.single.items, ['Burger', '2 × Fries']);
      expect(menu.currency, 'CDF');
    });

    testWidgets('the dish page shows when it is served and what it contains', (tester) async {
      await tester.pumpWidget(MaterialApp(
        home: Scaffold(
          body: DishDetails(
            item: CatalogueAssembler.menuItem(
              MenuItemDto.fromJson(const {
                'id': 'i-1',
                'name': 'Omelette',
                'price_centimes': 500000,
                'allergens': [
                  {'code': 'eggs', 'label': 'Eggs'},
                ],
                'dietary': [
                  {'code': 'vegetarian', 'label': 'Vegetarian'},
                ],
                'serving_times': [
                  {'weekday': 0, 'starts_at': '07:00', 'ends_at': '11:00'},
                ],
              }),
              'Breakfast',
              'burger-lab',
            ),
          ),
        ),
      ));

      expect(find.textContaining('07:00–11:00'), findsOneWidget);
      expect(find.text('Eggs'), findsOneWidget);
      expect(find.text('Vegetarian'), findsOneWidget);
    });

    testWidgets('a dish with no details adds nothing', (tester) async {
      await tester.pumpWidget(const MaterialApp(
        home: Scaffold(
          body: DishDetails(
            item: MenuItem(id: 'x', name: 'Plain', description: '', price: 1, image: ''),
          ),
        ),
      ));

      expect(find.byKey(const Key('dish-details')), findsNothing);
    });

    testWidgets('combos show their bundle price', (tester) async {
      await tester.pumpWidget(const MaterialApp(
        home: Scaffold(
          body: CombosSection(combos: [
            ComboDto(id: 'c-1', name: 'Lunch deal', priceCentimes: 1000000, items: ['Burger', '2 × Fries']),
          ]),
        ),
      ));

      expect(find.text('Lunch deal'), findsOneWidget);
      expect(find.text('Burger + 2 × Fries'), findsOneWidget);
      expect(find.text('10 000 FC'), findsOneWidget);
    });
  });

  group('money in its own currency (G-40)', () {
    test('francs as before, dollars with their cents', () {
      expect(formatMoney(4580000, 'CDF'), formatFc(45800));
      expect(formatMoney(1250, 'USD'), r'$12.50');
      expect(formatMoney(123456789, 'USD'), r'$1 234 567.89');
    });
  });

  group('rating, referrals and tiers', () {
    late FakeEngagement engagement;

    setUp(() {
      installFakeBackend(FakeBackend(), signedIn: true);
      engagement = FakeEngagement();
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(config: current.config, session: current.session, engagement: engagement));
    });

    tearDown(teardownFakeBackend);

    testWidgets('a delivered order offers the rating screen; once rated, the score and a thank you', (tester) async {
      final ratings = _Ratings();
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(config: current.config, session: current.session, engagement: engagement, afterOrder: ratings));
      final order = CustomerOrder.fromJson(const {'id': 'o-1', 'reference': 'TL-1', 'status': 'delivered'});

      await tester.pumpWidget(MaterialApp(
        home: Scaffold(body: SingleChildScrollView(child: OrderRatingCard(order: order))),
      ));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('order-rate-open')), findsOneWidget);

      await tester.tap(find.byKey(const Key('order-rate-open')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('rate-food-4')));
      await tester.pump();
      await tester.ensureVisible(find.byKey(const Key('rate-send')));
      await tester.tap(find.byKey(const Key('rate-send')));
      await tester.pumpAndSettle();

      expect(ratings.sent, 4);
      expect(find.byKey(const Key('order-rated')), findsOneWidget);
    });

    testWidgets('an order that cannot be rated shows nothing', (tester) async {
      final current = CustomerServices.instance;
      CustomerServices.install(CustomerServices(
        config: current.config,
        session: current.session,
        afterOrder: _Ratings()..screen = const RatingScreen(rateable: false),
      ));
      final order = CustomerOrder.fromJson(const {'id': 'o-1', 'reference': 'TL-1', 'status': 'delivered'});
      await tester.pumpWidget(MaterialApp(home: Scaffold(body: OrderRatingCard(order: order))));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('order-rating')), findsNothing);
    });

    testWidgets('the rewards card shows the tier and the code, and takes a friend\'s code', (tester) async {
      await tester.pumpWidget(const MaterialApp(home: Scaffold(body: SingleChildScrollView(child: ReferralCard()))));
      await tester.pumpAndSettle();

      expect(find.text('ABCD2345'), findsOneWidget);
      expect(find.byKey(const Key('loyalty-tier')), findsOneWidget);

      await tester.enterText(find.byKey(const Key('referral-input')), 'friend01');
      await tester.tap(find.byKey(const Key('referral-apply')));
      await tester.pumpAndSettle();

      expect(engagement.appliedCode, 'friend01');
    });
  });
}

class FakeEngagement implements EngagementRepository {
  OrderRatingState state = const OrderRatingState(rateable: true);
  List<int?> sent = [];
  String? comment;
  String? appliedCode;

  @override
  Future<Result<OrderRatingState>> ratingFor(String orderId) async => Success(state);

  @override
  Future<Result<OrderRatingState>> rate(String orderId, {required int restaurantScore, int? driverScore, String? comment}) async {
    sent = [restaurantScore, driverScore];
    this.comment = comment;
    state = OrderRatingState(rateable: false, restaurantScore: restaurantScore, driverScore: driverScore, comment: comment);
    return Success(state);
  }

  @override
  Future<Result<List<HelpArticle>>> helpArticles() async => const Success(<HelpArticle>[]);

  @override
  Future<Result<String>> askForHelp(String orderId, {required String topic, String? message, required String idempotencyKey}) async =>
      const Success('SC-TEST');

  @override
  Future<Result<ReferralStatus>> referral() async => const Success(ReferralStatus(
        code: 'ABCD2345',
        rewardPoints: 200,
        invited: 0,
        rewarded: 0,
        referredByCode: false,
        tierName: 'Bronze',
        nextTierName: 'Silver',
        pointsToNextTier: 500,
      ));

  @override
  Future<Result<void>> applyReferralCode(String code) async {
    appliedCode = code;
    return const Success<void>(null);
  }

  /// Requests to support (TL-011).
  final List<SupportRequest> requests = [];
  String? lastTopic;
  String? lastOrderId;

  @override
  Future<Result<List<SupportRequest>>> supportRequests() async => Success(List.of(requests));

  @override
  Future<Result<SupportRequest>> supportRequest(String id) async => Success(requests.firstWhere((r) => r.id == id));

  @override
  Future<Result<SupportRequest>> contactSupport({required String topic, required String message, String? orderId, required String idempotencyKey}) async {
    lastTopic = topic;
    lastOrderId = orderId;
    final request = SupportRequest(
      id: 'case-${requests.length + 1}',
      reference: 'SC-TEST000${requests.length + 1}',
      topic: topic,
      status: 'open',
      message: message,
      orderId: orderId,
      messages: [SupportMessage(fromSupport: false, body: message)],
    );
    requests.insert(0, request);
    return Success(request);
  }

  @override
  Future<Result<SupportRequest>> addToSupportRequest(String id, {required String message, required String idempotencyKey}) async {
    final i = requests.indexWhere((r) => r.id == id);
    final old = requests[i];
    final updated = SupportRequest(
      id: old.id,
      reference: old.reference,
      topic: old.topic,
      status: old.status,
      message: old.message,
      messages: [...old.messages, SupportMessage(fromSupport: false, body: message)],
    );
    requests[i] = updated;
    return Success(updated);
  }

  /// Dietary preferences (TL-005).
  DietaryPreferences diet = const DietaryPreferences(
    dietaryOptions: [('vegetarian', 'Vegetarian'), ('halal', 'Halal'), ('no_pork', 'No pork')],
    allergenOptions: [('peanuts', 'Peanuts'), ('milk', 'Milk')],
  );

  @override
  Future<Result<DietaryPreferences>> dietaryPreferences() async => Success(diet);

  @override
  Future<Result<DietaryPreferences>> saveDietaryPreferences({required Set<String> dietary, required Set<String> allergens}) async {
    diet = DietaryPreferences(
      dietary: dietary,
      allergens: allergens,
      dietaryOptions: diet.dietaryOptions,
      allergenOptions: diet.allergenOptions,
    );
    return Success(diet);
  }
}

/// The rating screen's API (package "After ordering").
class _Ratings implements AfterOrderRepository {
  RatingScreen screen = const RatingScreen(rateable: true);
  int? sent;

  @override
  Future<Result<RatingScreen>> ratingScreen(String orderId) async => Success(screen);

  @override
  Future<Result<void>> rate(
    String orderId, {
    required int restaurantScore,
    int? driverScore,
    List<String> restaurantTags = const [],
    List<String> driverTags = const [],
    String? comment,
  }) async {
    sent = restaurantScore;
    screen = RatingScreen(rateable: false, restaurantScore: restaurantScore);
    return const Success<void>(null);
  }

  @override
  Future<Result<void>> ratingPromptSeen(String orderId) async => const Success<void>(null);

  @override
  Future<Result<ProblemResult>> reportProblem(
    String orderId, {
    required ProblemReason reason,
    List<ProblemItem> items = const [],
    String? description,
    List<String> photoPaths = const [],
    required String idempotencyKey,
  }) async => const Success(ProblemResult(disputeId: 'd', outcome: 'case', message: ''));
}
