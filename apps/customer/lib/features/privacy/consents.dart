import '../../api/api_client.dart';
import '../../api/result.dart';
import '../../l10n/tr.dart';

/// Where a choice was made, as the API records it (close-out A6).
enum ConsentSource {
  settings('settings'),
  firstLaunch('first_launch'),
  afterFirstOrder('after_first_order');

  const ConsentSource(this.code);
  final String code;
}

/// One privacy choice and its current answer, as GET
/// /customer/privacy/consents returns it.
class ConsentChoice {
  const ConsentChoice({
    required this.purpose,
    required this.given,
    required this.answered,
    required this.needsReview,
    this.changedAt,
  });

  factory ConsentChoice.fromJson(Map<String, dynamic> json) => ConsentChoice(
        purpose: json['purpose'] as String? ?? '',
        given: json['given'] == true,
        answered: json['answered'] == true,
        needsReview: json['needs_review'] == true,
        changedAt: DateTime.tryParse(json['changed_at'] as String? ?? '')?.toLocal(),
      );

  /// analytics, marketing_push, marketing_sms, marketing_email, personalised_ads.
  final String purpose;

  /// Agreed now. False with no answer: nothing is assumed.
  final bool given;

  /// False until the customer has answered once.
  final bool answered;

  /// Agreed to an older wording: ask again.
  final bool needsReview;

  final DateTime? changedAt;

  ConsentChoice copyWith({bool? given}) => ConsentChoice(
        purpose: purpose,
        given: given ?? this.given,
        answered: true,
        needsReview: false,
        changedAt: DateTime.now(),
      );
}

/// What each choice is called on screen, and what it means. Plain words: the
/// lawyer may replace them, and then the API's version for that purpose is
/// raised so people are asked again.
(String, String) consentText(String purpose) => switch (purpose) {
      'analytics' => (
          tr('Help improve the app'),
          tr('Share how you use the app (screens opened, errors), without your name, so we can fix problems.'),
        ),
      'marketing_push' => (
          tr('Offers by notification'),
          tr('Discounts and news from TastyLife and its restaurants, as notifications on this phone.'),
        ),
      'marketing_sms' => (
          tr('Offers by SMS'),
          tr('Discounts and news by text message to your number.'),
        ),
      'marketing_email' => (
          tr('Offers by email'),
          tr('Discounts and news to your email address.'),
        ),
      'personalised_ads' => (
          tr('Offers chosen for you'),
          tr('Use what you order to choose which offers and restaurants we show you first.'),
        ),
      _ => (purpose, ''),
    };

/// Reads and saves the customer's privacy choices.
abstract class PrivacyRepository {
  Future<Result<List<ConsentChoice>>> load();

  /// Saves answers (purpose => agreed) and returns every choice as it now stands.
  Future<Result<List<ConsentChoice>>> save(Map<String, bool> answers, ConsentSource source);
}

class ApiPrivacyRepository implements PrivacyRepository {
  ApiPrivacyRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  static const _path = '/customer/privacy/consents';

  @override
  Future<Result<List<ConsentChoice>>> load() async => _parse(await _client.get(_path));

  @override
  Future<Result<List<ConsentChoice>>> save(Map<String, bool> answers, ConsentSource source) async => _parse(
        await _client.put(_path, body: {
          'consents': [
            for (final entry in answers.entries) {'purpose': entry.key, 'given': entry.value},
          ],
          'source': source.code,
        }),
      );

  Result<List<ConsentChoice>> _parse(Result<Map<String, dynamic>> result) => result.fold(
        (json) {
          final data = (json['data'] as Map?)?.cast<String, dynamic>() ?? const <String, dynamic>{};
          final list = (data['consents'] as List?) ?? const [];
          return Success(
            list.whereType<Map>().map((m) => ConsentChoice.fromJson(m.cast<String, dynamic>())).toList(),
          );
        },
        (failure) => Failure(failure),
      );
}
