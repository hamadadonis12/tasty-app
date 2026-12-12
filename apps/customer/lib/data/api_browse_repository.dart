import '../api/api_client.dart';
import '../api/result.dart';
import '../domain/models/browse_models.dart';
import '../domain/models/catalogue_models.dart';

/// The Offers list and "Your usual" (customer app "Deals" and personal
/// Home).
///
/// Its own small repository, like EngagementRepository, so the fakes the
/// journey tests run on did not have to change.
abstract class BrowseRepository {
  /// Restaurants that reach this point and have a deal on, best first
  /// (`GET /customer/offers`).
  Future<Result<List<ServiceableRestaurant>>> offers({required double lat, required double lng});

  /// The dishes this customer orders again and again
  /// (`GET /customer/orders/usual`). Signed in only.
  Future<Result<List<UsualDish>>> usualDishes();
}

class ApiBrowseRepository implements BrowseRepository {
  ApiBrowseRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  @override
  Future<Result<List<ServiceableRestaurant>>> offers({required double lat, required double lng}) async {
    // Rounded to about 100 metres, like the restaurant list (audit NF-092).
    final result = await _client.get('/customer/offers', query: {
      'lat': lat.toStringAsFixed(3),
      'lng': lng.toStringAsFixed(3),
    });

    return result.fold(
      (json) {
        final data = json['data'];
        final rows = data is Map ? (data['restaurants'] as List?) ?? const [] : const [];
        return Success(rows
            .whereType<Map>()
            .map((e) => ServiceableRestaurant.fromJson(e.cast<String, dynamic>()))
            .toList(growable: false));
      },
      (failure) => Failure<List<ServiceableRestaurant>>(failure),
    );
  }

  @override
  Future<Result<List<UsualDish>>> usualDishes() async {
    final result = await _client.get('/customer/orders/usual');

    return result.fold(
      (json) => Success(((json['data'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => UsualDish.fromJson(e.cast<String, dynamic>()))
          .whereType<UsualDish>()
          .toList(growable: false)),
      (failure) => Failure<List<UsualDish>>(failure),
    );
  }
}
