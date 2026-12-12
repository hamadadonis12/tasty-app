import '../api/api_client.dart';
import '../api/result.dart';
import '../domain/models/ad_models.dart';

/// Promoted banners on Home, and the counts of their views and taps (owner
/// request, like HungerStation).
///
/// Its own small repository, like EngagementRepository, so the fakes the
/// journey tests run on did not have to change: without one installed, Home
/// simply shows no banners.
abstract class AdsRepository {
  /// The banners that apply where the customer is.
  Future<Result<PromotedBanners>> banners({required double lat, required double lng});

  /// Banners seen and tapped since the last batch (at most 50 at a time).
  Future<Result<void>> sendEvents(List<AdEvent> events);
}

class ApiAdsRepository implements AdsRepository {
  ApiAdsRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  @override
  Future<Result<PromotedBanners>> banners({required double lat, required double lng}) async {
    final result = await _client.get('/customer/ads', query: {'lat': '$lat', 'lng': '$lng'});
    return result.fold(
      (json) {
        final data = json['data'];
        return Success(data is Map ? PromotedBanners.fromJson(data.cast<String, dynamic>()) : PromotedBanners.empty);
      },
      (failure) => Failure<PromotedBanners>(failure),
    );
  }

  @override
  Future<Result<void>> sendEvents(List<AdEvent> events) async {
    final result = await _client.post('/customer/ads/events', body: {
      'events': [for (final e in events) e.toJson()],
    });
    return result.fold((_) => const Success<void>(null), (failure) => Failure<void>(failure));
  }
}
