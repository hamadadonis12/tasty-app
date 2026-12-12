<?php

declare(strict_types=1);

namespace App\Application\Risk;

use Illuminate\Support\Facades\DB;

/**
 * The log the velocity rules count (enterprise gaps B4): one row per order
 * placed, order cancelled by the customer, failed payment, sign-up, code
 * request and made-up driver position, with the phone (install id), network
 * address and phone number it came from. Addresses and numbers are stored as
 * keyed fingerprints only. Old rows are removed by risk:prune.
 */
final class RiskEvents
{
    public const KINDS = ['order_placed', 'order_cancelled', 'payment_failed', 'signup', 'otp_request', 'mock_location'];

    public function record(string $kind, RiskContext $context, ?string $phoneHash = null, ?int $userId = null, ?int $orderId = null): void
    {
        DB::table('risk_events')->insert([
            'kind' => $kind,
            'install_id' => $context->installId,
            'ip_hash' => $context->ipHash(),
            'phone_hash' => $phoneHash,
            'user_id' => $userId,
            'order_id' => $orderId,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Record something that happened to an order away from the customer's
     * phone - a cancellation by the kitchen, a payment the provider
     * declined - against the phone, address and number the order was
     * placed from.
     */
    public function recordForOrder(string $kind, int $orderId): void
    {
        $placed = DB::table('risk_events')->where('kind', 'order_placed')->where('order_id', $orderId)->first();

        if ($placed === null) {
            return;
        }

        DB::table('risk_events')->insert([
            'kind' => $kind,
            'install_id' => $placed->install_id,
            'ip_hash' => $placed->ip_hash,
            'phone_hash' => $placed->phone_hash,
            'user_id' => $placed->user_id,
            'order_id' => $orderId,
            'occurred_at' => now(),
        ]);
    }

    /**
     * How many times this happened from one of these values in the window.
     *
     * @param  'device'|'ip'|'phone'|'user'  $scope
     * @param  list<string|int>  $values  every form the value may be stored under
     */
    public function count(string $kind, string $scope, array $values, int $windowMinutes): int
    {
        if ($values === []) {
            return 0;
        }

        $column = match ($scope) {
            'device' => 'install_id',
            'ip' => 'ip_hash',
            'phone' => 'phone_hash',
            'user' => 'user_id',
        };

        return DB::table('risk_events')
            ->where('kind', $kind)
            ->whereIn($column, $values)
            ->where('occurred_at', '>=', now()->subMinutes($windowMinutes))
            ->count();
    }

    /** Remove rows older than the time they are kept. */
    public function prune(int $days): int
    {
        $before = now()->subDays($days);

        return DB::table('risk_events')->where('occurred_at', '<', $before)->delete()
            + DB::table('device_integrity_checks')->where('checked_at', '<', $before)->delete();
    }
}
