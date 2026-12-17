<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Realtime\EventBus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\OrderCancelled;
use App\Events\WalletPaymentRequested;
use App\Models\Order;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;

/**
 * The wallet's side of an order (docs/ops/wallet.md).
 *
 * At checkout the part paid from the wallet is taken in the placement's own
 * transaction; when the order is cancelled, that part goes straight back to
 * the wallet - at once, whatever the wallet switches say, because it is the
 * customer's money.
 */
final class WalletFollowsOrder
{
    public function __construct(
        private readonly WalletLedger $ledger,
        private readonly WalletSettings $settings,
        private readonly WalletNotices $notices,
    ) {}

    public function paymentRequested(WalletPaymentRequested $event): void
    {
        $this->settings->require('pay');

        if ($event->currency !== $this->settings->currency()) {
            throw DomainException::of(ErrorCode::CurrencyMismatch, [
                'wallet_currency' => $this->settings->currency(),
            ]);
        }

        $this->ledger->post(
            WalletTransaction::ORDER_PAYMENT,
            'order-payment-'.$event->orderId,
            $event->currency,
            [
                [$this->ledger->customerAccount($event->customerId, $event->currency), -$event->amountCentimes],
                [$this->ledger->platformAccount(WalletAccount::ORDERS, $event->currency), $event->amountCentimes],
            ],
            ['order_id' => $event->orderId, 'actor_user_id' => $event->customerUserId],
        );
    }

    public function orderCancelled(OrderCancelled $event): void
    {
        $order = Order::query()->find($event->orderId);
        $paid = (int) ($order?->getAttribute('wallet_paid_centimes') ?? 0);

        if ($order === null || $paid <= 0) {
            return;
        }

        $currency = (string) $order->getAttribute('currency');
        $transaction = $this->ledger->post(
            WalletTransaction::ORDER_REFUND,
            'order-refund-'.$order->id,
            $currency,
            [
                [$this->ledger->customerAccount((int) $order->customer_id, $currency), $paid],
                [$this->ledger->platformAccount(WalletAccount::ORDERS, $currency), -$paid],
            ],
            ['order_id' => (int) $order->id, 'actor_user_id' => $event->actorUserId, 'reason' => $event->reason],
        );

        if ($transaction->wasRecentlyCreated) {
            $this->notices->tell((int) $order->customer_id, [
                EventBus::translatable('Money back in your wallet'),
                EventBus::translatable(':amount from order :reference is back in your wallet.'),
            ], [
                'amount' => WalletNotices::money($paid, $currency),
                'reference' => (string) $order->getAttribute('reference'),
            ], 'order_refund', $this->ledger->balanceFor((int) $order->customer_id, $currency), $currency);
        }
    }
}
