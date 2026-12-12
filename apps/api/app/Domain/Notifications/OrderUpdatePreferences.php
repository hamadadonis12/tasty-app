<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

/**
 * Whether a customer wants pushes about their orders and the cases they
 * opened about them (the app's "Order updates" switch; HungerStation plan
 * S3).
 *
 * The switch is on the customer's account (Customers' data), and
 * Notifications may not read it, so it asks through this and Customers
 * answers it (Customers\OrderUpdateSettings); the service container joins
 * the two. Asked once per push, never for the inbox: what reaches the inbox
 * is kept whatever the setting (audit G-112).
 */
interface OrderUpdatePreferences
{
    /** True for a login that is not a customer's, or a customer who left the switch on. */
    public function wantsOrderUpdates(int $userId): bool;
}
