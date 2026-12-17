import '../../api/api_client.dart';
import '../../api/result.dart';
import '../../domain/models/order_models.dart';
import 'wallet_models.dart';

/// The wallet's calls to the API (docs/ops/wallet.md). Tests install a fake.
abstract class WalletRepository {
  Future<Result<WalletSummary>> summary();

  /// [kind]: topup, payment, refund, sent, received or adjustment; null for all.
  Future<Result<Paged<WalletLine>>> history({String? kind, int page = 1});

  /// Mobile money: [method] is mpesa, orange_money or airtel_money.
  Future<Result<TopUpStatus>> topUpMobileMoney({required int amountCentimes, required String method, required String phone, required String idempotencyKey});

  Future<Result<TopUpStatus>> topUpCard({required int amountCentimes, required String cardId, required String idempotencyKey});

  Future<Result<TopUpStatus>> topUpStatus(String paymentId);

  Future<Result<WalletRecipient>> recipient(String phone);

  Future<Result<PreparedTransfer>> prepareTransfer({required String phone, required int amountCentimes, String? note, required String idempotencyKey});

  Future<Result<WalletTransfer>> confirmTransfer({required String transferId, required String code, required String idempotencyKey});

  Future<Result<WalletTransfer>> cancelTransfer(String transferId);

  Future<Result<String>> startCardSetup();

  Future<Result<bool>> removeCard(String cardId);
}

class ApiWalletRepository implements WalletRepository {
  ApiWalletRepository({required ApiClient client}) : _client = client;

  final ApiClient _client;

  static Map<String, dynamic> _data(Map<String, dynamic> json) {
    final data = json['data'];
    return data is Map ? data.cast<String, dynamic>() : const <String, dynamic>{};
  }

  Result<T> _map<T>(Result<Map<String, dynamic>> result, T Function(Map<String, dynamic> data) f) =>
      result.fold((json) => Success(f(_data(json))), (failure) => Failure<T>(failure));

  @override
  Future<Result<WalletSummary>> summary() async => _map(await _client.get('/customer/wallet'), WalletSummary.fromJson);

  @override
  Future<Result<Paged<WalletLine>>> history({String? kind, int page = 1}) async {
    final result = await _client.get('/customer/wallet/history', query: {
      'page': '$page',
      'per_page': '20',
      'kind': ?kind,
    });
    return result.fold(
      (json) {
        final rows = (json['data'] as List?) ?? const [];
        final meta = (json['meta'] as Map?)?.cast<String, dynamic>() ?? const {};
        return Success(Paged<WalletLine>(
          items: rows.whereType<Map>().map((e) => WalletLine.fromJson(e.cast<String, dynamic>())).toList(),
          page: meta['page'] as int? ?? page,
          perPage: meta['per_page'] as int? ?? 20,
          total: meta['total'] as int?,
        ));
      },
      (failure) => Failure<Paged<WalletLine>>(failure),
    );
  }

  @override
  Future<Result<TopUpStatus>> topUpMobileMoney({required int amountCentimes, required String method, required String phone, required String idempotencyKey}) async =>
      _map(
        await _client.post('/customer/wallet/top-ups', idempotencyKey: idempotencyKey, body: {
          'source': 'mobile_money',
          'amount_centimes': amountCentimes,
          'method': method,
          'phone': phone,
        }),
        TopUpStatus.fromJson,
      );

  @override
  Future<Result<TopUpStatus>> topUpCard({required int amountCentimes, required String cardId, required String idempotencyKey}) async => _map(
        await _client.post('/customer/wallet/top-ups', idempotencyKey: idempotencyKey, body: {
          'source': 'card',
          'amount_centimes': amountCentimes,
          'card_id': cardId,
        }),
        (data) => TopUpStatus.fromJson({...data, 'credited': true}),
      );

  @override
  Future<Result<TopUpStatus>> topUpStatus(String paymentId) async => _map(await _client.get('/customer/wallet/top-ups/$paymentId'), TopUpStatus.fromJson);

  @override
  Future<Result<WalletRecipient>> recipient(String phone) async =>
      _map(await _client.post('/customer/wallet/recipient', body: {'phone': phone}), WalletRecipient.fromJson);

  @override
  Future<Result<PreparedTransfer>> prepareTransfer({required String phone, required int amountCentimes, String? note, required String idempotencyKey}) async => _map(
        await _client.post('/customer/wallet/transfers', idempotencyKey: idempotencyKey, body: {
          'phone': phone,
          'amount_centimes': amountCentimes,
          if (note != null && note.trim().isNotEmpty) 'note': note.trim(),
        }),
        PreparedTransfer.fromJson,
      );

  @override
  Future<Result<WalletTransfer>> confirmTransfer({required String transferId, required String code, required String idempotencyKey}) async => _map(
        await _client.post('/customer/wallet/transfers/$transferId/confirm', idempotencyKey: idempotencyKey, body: {'code': code}),
        (data) => WalletTransfer.fromJson((data['transfer'] as Map?)?.cast<String, dynamic>() ?? const {}),
      );

  @override
  Future<Result<WalletTransfer>> cancelTransfer(String transferId) async => _map(
        await _client.post('/customer/wallet/transfers/$transferId/cancel'),
        (data) => WalletTransfer.fromJson((data['transfer'] as Map?)?.cast<String, dynamic>() ?? const {}),
      );

  @override
  Future<Result<String>> startCardSetup() async => _map(await _client.post('/customer/wallet/cards/setup'), (data) => data['setup_url'] as String? ?? '');

  @override
  Future<Result<bool>> removeCard(String cardId) async => _map(await _client.delete('/customer/wallet/cards/$cardId'), (data) => data['removed'] == true);
}
