import '../../domain/models/order_models.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';

/// Plain words about an order that every screen shares: why it was
/// cancelled, what happens to the money, and how it is paid (customer app
/// audit P0 items 6 and 7).
class OrderWords {
  const OrderWords._();

  /// "11/12 13:00" for an order for later, on the restaurant's clock - the
  /// time the customer picked - with "(Kinshasa time)" when the phone keeps
  /// another clock (QA TL-052). Every screen shows it the same way, 24-hour
  /// like the time picker.
  static String scheduledWhen(CustomerOrder order) {
    final date = order.scheduledLocalDate;
    final time = order.scheduledLocalTime;
    String two(int n) => n.toString().padLeft(2, '0');

    String label;
    if (date != null && time != null && date.length == 10) {
      label = '${date.substring(8, 10)}/${date.substring(5, 7)} $time';
    } else {
      // An older API: the phone's clock, as before.
      final at = order.scheduledFor?.toLocal();
      if (at == null) return '';
      label = '${two(at.day)}/${two(at.month)} ${two(at.hour)}:${two(at.minute)}';
    }

    final city = order.scheduledCity;
    if (order.scheduledOnOtherClock && city != null) {
      label = '$label (${tr('{city} time', {'city': city})})';
    }
    return label;
  }

  /// "M-Pesa", for the network an order is paid with.
  static String paymentMethod(String? code) => switch (code) {
        'mpesa' => 'M-Pesa',
        'orange_money' => 'Orange Money',
        'airtel_money' => 'Airtel Money',
        'cash' => tr('Cash'),
        _ => tr('mobile money'),
      };

  static bool isMobileMoney(String? code) => code != null && code != 'cash';

  /// The heading over the order's address, by where the order is (TL-041):
  /// a cancelled or not yet delivered order was never "delivered to".
  static String addressHeading(CustomerOrder order) => switch (order.status) {
        'delivered' => tr('Delivered to'),
        'cancelled' => tr('Address'),
        _ => tr('Delivering to'),
      };

  /// Why the order was cancelled, from the API's fixed list of reasons, in
  /// the customer's language. Null for an order that was not cancelled.
  static String? cancellationReason(CustomerOrder order) {
    if (order.status != 'cancelled' && order.cancellationCode == null && order.cancellationReason == null) {
      return null;
    }

    return switch (order.cancellationCode) {
      'item_unavailable' => tr('The restaurant ran out of something in your order.'),
      'kitchen_closed' => tr('The restaurant had to close.'),
      'too_busy' => tr('The restaurant was too busy to prepare your order.'),
      'customer_asked' => tr('Cancelled at your request.'),
      'other' => tr('The restaurant could not prepare your order.'),
      'customer_cancelled' => tr('You cancelled this order.'),
      'late_order' => tr('You cancelled this order because it was late.'),
      'not_accepted' => tr('The restaurant did not accept your order in time.'),
      'no_driver' => tr('No driver was available to deliver your order.'),
      'operations' => tr('TastyLife cancelled this order.'),
      'delivery_failed' => tr('Your driver could not hand this order over, so it was not delivered.'),
      'payment_not_received' =>
        tr('The payment did not arrive in time, so the order was not sent to the restaurant.'),
      'schedule_missed' => tr('Your order for later could not be sent to the restaurant at the time you chose.'),
      // A reason this version does not know yet: the server's own sentence,
      // already in the customer's language.
      _ => order.cancellationReason ?? tr('This order was cancelled.'),
    };
  }

  /// What happens to the money if a very late order is cancelled (plan S4):
  /// everything paid comes back, and nothing is owed for an unpaid one.
  static String moneyIfLateCancel(CustomerOrder order, LateCancelRule rule) {
    if (rule.refundCentimes > 0) {
      return tr('You get all {amount} back, to your {method} account.', {
        'amount': formatMoney(rule.refundCentimes, order.currency),
        'method': paymentMethod(order.paymentMethod),
      });
    }
    if (isMobileMoney(order.paymentMethod)) return tr('Nothing was charged, so you pay nothing.');
    return tr('You pay nothing: a cash order is paid only when it arrives.');
  }

  /// What happens to the money for a cancelled order.
  static String moneyAfterCancel(CustomerOrder order) {
    if (isMobileMoney(order.paymentMethod) && order.paidAt != null) {
      return tr('Your payment of {amount} will be refunded to your {method} account.', {
        'amount': formatMoney(order.amountDue, order.currency),
        'method': paymentMethod(order.paymentMethod),
      });
    }
    if (isMobileMoney(order.paymentMethod)) return tr('Nothing was charged.');
    return tr('Nothing was charged: a cash order is paid only when it arrives.');
  }
}
