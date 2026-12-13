import '../../domain/models/after_order_models.dart';
import '../../l10n/tr.dart';
import '../../state/app_state.dart';

/// "5 000 FC will be refunded to the mobile money account you paid with by
/// 16/12", "You paid in cash: our team will call you and send 5 000 FC by
/// mobile money by 15/12", or the points already added (QA D8).
String disputeRefundSentence(DisputeRefund refund) {
  final amount = formatMoney(refund.amountMinor, refund.currency);
  final by = refund.expectedBy;

  return switch (refund.route) {
    'points' => refund.points == null
        ? tr('{amount} was added to your account as points.', {'amount': amount})
        : tr('{points} points ({amount}) were added to your account.', {'points': refund.points, 'amount': amount}),
    'mobile_money' => refund.paidBackAt != null
        ? tr('{amount} was refunded to the mobile money account you paid with.', {'amount': amount})
        : by == null
            ? tr('{amount} will be refunded to the mobile money account you paid with.', {'amount': amount})
            : tr('{amount} will be refunded to the mobile money account you paid with by {date}.', {'amount': amount, 'date': _dayMonth(by)}),
    'support_pays' => by == null
        ? tr('You paid in cash: our team will call you and send {amount} by mobile money.', {'amount': amount})
        : tr('You paid in cash: our team will call you and send {amount} by mobile money by {date}.', {'amount': amount, 'date': _dayMonth(by)}),
    _ => tr('A refund of {amount} was agreed.', {'amount': amount}),
  };
}

String _dayMonth(DateTime at) => '${at.day.toString().padLeft(2, '0')}/${at.month.toString().padLeft(2, '0')}';
