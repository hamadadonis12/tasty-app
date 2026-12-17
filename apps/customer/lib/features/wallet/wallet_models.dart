/// The customer wallet, as the API's customer/wallet endpoints answer
/// (docs/ops/wallet.md). Amounts are in the currency's minor unit.
library;

int _int(Object? value) => value is num ? value.toInt() : 0;

bool _bool(Object? value) => value == true;

DateTime? _date(Object? value) => value is String && value.isNotEmpty ? DateTime.tryParse(value)?.toLocal() : null;

Map<String, dynamic> _map(Object? value) => value is Map ? value.cast<String, dynamic>() : const <String, dynamic>{};

/// A card saved on the card provider's page: only what may be shown of it.
class WalletCard {
  const WalletCard({
    required this.id,
    required this.brand,
    required this.last4,
    required this.expMonth,
    required this.expYear,
    this.expired = false,
  });

  factory WalletCard.fromJson(Map<String, dynamic> json) => WalletCard(
        id: json['id'] as String? ?? '',
        brand: json['brand'] as String? ?? '',
        last4: json['last4'] as String? ?? '',
        expMonth: _int(json['exp_month']),
        expYear: _int(json['exp_year']),
        expired: _bool(json['expired']),
      );

  final String id;
  final String brand;
  final String last4;
  final int expMonth;
  final int expYear;
  final bool expired;

  String get expiry => '${expMonth.toString().padLeft(2, '0')}/${expYear % 100}';
}

/// The balance, the switches and the limits.
class WalletSummary {
  const WalletSummary({
    required this.enabled,
    required this.balanceCentimes,
    required this.currency,
    this.canTopUp = false,
    this.canSend = false,
    this.canPay = false,
    this.mobileMoneyTopUp = false,
    this.cardTopUp = false,
    this.simulated = false,
    this.topUpMinCentimes = 0,
    this.topUpMaxCentimes = 0,
    this.transferMinCentimes = 0,
    this.transferMaxCentimes = 0,
    this.cards = const [],
  });

  /// What the app shows while the wallet is switched off: nothing.
  static const off = WalletSummary(enabled: false, balanceCentimes: 0, currency: 'CDF');

  factory WalletSummary.fromJson(Map<String, dynamic> json) {
    final methods = _map(json['top_up_methods']);
    final limits = _map(json['limits']);
    final cards = json['cards'];
    return WalletSummary(
      enabled: _bool(json['enabled']),
      balanceCentimes: _int(json['balance_centimes']),
      currency: json['currency'] as String? ?? 'CDF',
      canTopUp: _bool(json['can_top_up']),
      canSend: _bool(json['can_send']),
      canPay: _bool(json['can_pay']),
      mobileMoneyTopUp: _bool(methods['mobile_money']),
      cardTopUp: _bool(methods['card']),
      simulated: _bool(json['simulated']),
      topUpMinCentimes: _int(limits['topup_min_centimes']),
      topUpMaxCentimes: _int(limits['topup_max_centimes']),
      transferMinCentimes: _int(limits['transfer_min_centimes']),
      transferMaxCentimes: _int(limits['transfer_max_centimes']),
      cards: cards is List ? cards.whereType<Map>().map((c) => WalletCard.fromJson(c.cast<String, dynamic>())).toList() : const [],
    );
  }

  final bool enabled;
  final int balanceCentimes;
  final String currency;
  final bool canTopUp;
  final bool canSend;
  final bool canPay;
  final bool mobileMoneyTopUp;
  final bool cardTopUp;
  final bool simulated;
  final int topUpMinCentimes;
  final int topUpMaxCentimes;
  final int transferMinCentimes;
  final int transferMaxCentimes;
  final List<WalletCard> cards;
}

/// One line of the history: money in (positive) or out (negative).
class WalletLine {
  const WalletLine({
    required this.id,
    required this.kind,
    required this.amountCentimes,
    required this.balanceAfterCentimes,
    required this.currency,
    this.orderReference,
    this.restaurantName,
    this.otherPerson,
    this.note,
    this.reason,
    this.method,
    this.createdAt,
  });

  factory WalletLine.fromJson(Map<String, dynamic> json) {
    final order = _map(json['order']);
    final transfer = _map(json['transfer']);
    final other = _map(transfer['other_person']);
    return WalletLine(
      id: json['id'] as String? ?? '',
      kind: json['kind'] as String? ?? 'adjustment',
      amountCentimes: _int(json['amount_centimes']),
      balanceAfterCentimes: _int(json['balance_after_centimes']),
      currency: json['currency'] as String? ?? 'CDF',
      orderReference: order['reference'] as String?,
      restaurantName: order['restaurant_name'] as String?,
      otherPerson: other['name'] as String?,
      note: transfer['note'] as String?,
      reason: json['reason'] as String?,
      method: json['method'] as String?,
      createdAt: _date(json['created_at']),
    );
  }

  /// topup, payment, refund, sent, received, reversal or adjustment.
  final String kind;
  final String id;
  final int amountCentimes;
  final int balanceAfterCentimes;
  final String currency;
  final String? orderReference;
  final String? restaurantName;
  final String? otherPerson;
  final String? note;
  final String? reason;
  final String? method;
  final DateTime? createdAt;
}

/// Who a phone number belongs to, as the sender may see it.
class WalletRecipient {
  const WalletRecipient({this.name, required this.phone});

  factory WalletRecipient.fromJson(Map<String, dynamic> json) =>
      WalletRecipient(name: json['name'] as String?, phone: json['phone'] as String? ?? '');

  /// "Amani K.", or null when the account has no usable name.
  final String? name;

  /// Masked: "+243 ••• ••• 002".
  final String phone;
}

/// A transfer between two wallets.
class WalletTransfer {
  const WalletTransfer({
    required this.id,
    required this.status,
    required this.amountCentimes,
    required this.currency,
    this.note,
    this.expiresAt,
  });

  factory WalletTransfer.fromJson(Map<String, dynamic> json) => WalletTransfer(
        id: json['id'] as String? ?? '',
        status: json['status'] as String? ?? '',
        amountCentimes: _int(json['amount_centimes']),
        currency: json['currency'] as String? ?? 'CDF',
        note: json['note'] as String?,
        expiresAt: _date(json['expires_at']),
      );

  final String id;

  /// awaiting_confirmation, completed, cancelled, expired or reversed.
  final String status;
  final int amountCentimes;
  final String currency;
  final String? note;
  final DateTime? expiresAt;

  bool get isCompleted => status == 'completed';
}

/// Step one of sending money: the transfer waiting for its code, who gets
/// it, and where the code was sent.
class PreparedTransfer {
  const PreparedTransfer({required this.transfer, required this.recipient, required this.codeSentTo, this.simulatedCode});

  factory PreparedTransfer.fromJson(Map<String, dynamic> json) {
    final confirmation = _map(json['confirmation']);
    return PreparedTransfer(
      transfer: WalletTransfer.fromJson(_map(json['transfer'])),
      recipient: WalletRecipient.fromJson(_map(json['recipient'])),
      codeSentTo: confirmation['phone'] as String? ?? '',
      simulatedCode: confirmation['code'] as String?,
    );
  }

  final WalletTransfer transfer;
  final WalletRecipient recipient;
  final String codeSentTo;

  /// Only in local and demo builds, where no text message is sent.
  final String? simulatedCode;
}

/// Where a mobile-money top-up is.
class TopUpStatus {
  const TopUpStatus({required this.status, required this.paymentId, required this.amountCentimes, this.credited = false, this.balanceCentimes, this.failureReason});

  factory TopUpStatus.fromJson(Map<String, dynamic> json) => TopUpStatus(
        status: json['status'] as String? ?? '',
        paymentId: json['payment_id'] as String? ?? '',
        amountCentimes: _int(json['amount_centimes']),
        credited: _bool(json['credited']) || (json['status'] == 'succeeded' && json['transaction_id'] != null),
        balanceCentimes: json['balance_centimes'] is num ? _int(json['balance_centimes']) : null,
        failureReason: json['failure_reason'] as String?,
      );

  /// processing, succeeded, failed or cancelled.
  final String status;
  final String paymentId;
  final int amountCentimes;
  final bool credited;
  final int? balanceCentimes;
  final String? failureReason;

  bool get isOver => credited || status == 'failed' || status == 'cancelled';
}
