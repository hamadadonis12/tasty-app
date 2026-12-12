<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Domain\Notifications\OrderUpdatePreferences;
use Illuminate\Support\Facades\DB;

/**
 * Answers Notifications' OrderUpdatePreferences port (plan S3) from the
 * customer's own "Order updates" switch (customers.notify_order_updates),
 * the one order pushes already obey.
 */
final class OrderUpdateSettings implements OrderUpdatePreferences
{
    public function wantsOrderUpdates(int $userId): bool
    {
        $setting = DB::table('customers')->where('user_id', $userId)->value('notify_order_updates');

        return $setting === null || (bool) $setting;
    }
}
