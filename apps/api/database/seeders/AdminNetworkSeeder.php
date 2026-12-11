<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\Accounts\AdminNetwork;
use Illuminate\Database\Seeder;

/**
 * The admin VPN's range as an entry of the admin console's address list
 * (docs/ops/admin-vpn.md), added on deploy when no entry holds it yet. It
 * shows in the console, and its last entry cannot be removed there.
 */
final class AdminNetworkSeeder extends Seeder
{
    public function run(AdminNetwork $network): void
    {
        $network->ensureVpnEntry();
    }
}
