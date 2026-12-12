import '../../core/result.dart';
import '../../data/api_client.dart';

/// One privacy choice and its current answer, as GET
/// /driver/privacy/consents returns it (close-out A6).
class DriverConsent {
  const DriverConsent({required this.purpose, required this.given, required this.answered, required this.needsReview});

  factory DriverConsent.fromJson(Map<String, dynamic> json) => DriverConsent(
        purpose: json['purpose'] as String? ?? '',
        given: json['given'] == true,
        answered: json['answered'] == true,
        needsReview: json['needs_review'] == true,
      );

  /// analytics, location_background, marketing_push, marketing_sms.
  final String purpose;

  /// Agreed now. False with no answer on record: nothing is assumed.
  final bool given;
  final bool answered;

  /// Agreed to an older wording: ask again.
  final bool needsReview;

  DriverConsent withAnswer(bool value) =>
      DriverConsent(purpose: purpose, given: value, answered: true, needsReview: false);
}

/// Reads and saves the driver's privacy choices.
abstract class DriverPrivacyRepository {
  Future<Result<List<DriverConsent>>> load();

  Future<Result<List<DriverConsent>>> save(Map<String, bool> answers);
}

class ApiDriverPrivacyRepository implements DriverPrivacyRepository {
  ApiDriverPrivacyRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  static const _path = '/driver/privacy/consents';

  @override
  Future<Result<List<DriverConsent>>> load() async => _parse(await _client.get(_path));

  @override
  Future<Result<List<DriverConsent>>> save(Map<String, bool> answers) async => _parse(
        await _client.put(_path, body: {
          'consents': [
            for (final entry in answers.entries) {'purpose': entry.key, 'given': entry.value},
          ],
          'source': 'settings',
        }),
      );

  Result<List<DriverConsent>> _parse(Result<Map<String, dynamic>> result) => result.fold(
        (json) {
          final data = (json['data'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
          final list = (data['consents'] as List?) ?? const [];
          return Success(list.whereType<Map>().map((m) => DriverConsent.fromJson(m.cast<String, dynamic>())).toList());
        },
        (failure) => Failure(failure),
      );
}

/// Where the screen finds its repository: set once in main.dart, like
/// DriverCalls; tests install a fake.
class DriverPrivacy {
  DriverPrivacy._();

  static DriverPrivacyRepository? repository;

  static void start({required ApiClient client}) => repository = ApiDriverPrivacyRepository(client: client);
}
