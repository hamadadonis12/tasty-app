<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Realtime\EventBus;
use App\Models\Customer;

/**
 * Tells a customer their wallet changed: a message in their inbox and a push
 * (through the platform's feed, as every module does), and a live event so
 * an open Wallet page updates by itself.
 */
final class WalletNotices
{
    public function __construct(private readonly EventBus $events) {}

    /**
     * @param  array{0: string, 1: string}  $message  translation keys
     * @param  array<string, string>  $replace
     */
    public function tell(int $customerId, array $message, array $replace, string $kind, int $balanceCentimes, string $currency): void
    {
        $userId = Customer::query()->whereKey($customerId)->value('user_id');

        $this->events->publish('wallet.changed', [
            'kind' => $kind,
            'balance_centimes' => $balanceCentimes,
            'currency' => $currency,
        ], [['customer', $customerId]]);

        if ($userId === null) {
            return;
        }

        $this->events->notify((int) $userId, 'customer', $message, $replace, [
            'type' => 'wallet.changed',
            'kind' => $kind,
            'screen' => 'wallet',
        ]);
    }

    public static function money(int $minor, string $currency): string
    {
        return number_format(intdiv($minor, 100), 0, ',', ' ').' '.($currency === 'USD' ? 'USD' : 'FC');
    }
}
