<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * What every database needs, and nothing else.
 *
 * Roles and permissions, and the reference lists the system starts with
 * (cities, cuisines, tiers, support targets; each only added when missing).
 * This used to create test@example.com with the
 * factory password - a known login on any database somebody ran `db:seed`
 * against, production included. Demo data has its own seeder, DemoSeeder,
 * which refuses outside local and testing.
 */
final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
        $this->call(ReferenceDataSeeder::class);
        // The admin VPN's entry in the admin console's address list.
        $this->call(AdminNetworkSeeder::class);
    }
}
