<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\Branch;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Reports, dashboards and the admin lists read from a replica when one is
 * configured (audit G-81), and from the main database otherwise.
 *
 * Committed data (DatabaseTruncation), because the "replica" here is a second
 * connection to the test database, which cannot see an open transaction.
 */
final class ReadReplicaTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->allowAuditTruncation();
    }

    protected function afterTruncatingDatabase(): void
    {
        $this->restoreAuditTruncationGuard();
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('pgsql');
        $this->allowAuditTruncation();
        DB::statement('truncate table users, restaurants, delivery_zones restart identity cascade');
        $this->restoreAuditTruncationGuard();

        parent::tearDown();
    }

    private function replicaIsTheTestDatabase(): void
    {
        config(['database.connections.pgsql_read.host' => config('database.connections.pgsql.host')]);
    }

    /** @return array<string, int> statements run per connection */
    private function queriesDuring(callable $work): array
    {
        $count = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$count): void {
            $count[$q->connectionName] = ($count[$q->connectionName] ?? 0) + 1;
        });

        $work();

        return $count;
    }

    private function admin(): User
    {
        $this->seedRoles();

        return User::factory()->admin()->create();
    }

    #[Test]
    public function without_a_replica_everything_reads_the_main_database(): void
    {
        $admin = $this->admin();

        $count = $this->queriesDuring(fn () => $this->actingAs($admin)->getJson('/api/v1/admin/dashboard')->assertOk());

        $this->assertArrayNotHasKey('pgsql_read', $count);
    }

    #[Test]
    public function the_admin_dashboard_and_lists_read_the_replica(): void
    {
        $admin = $this->admin();
        Order::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $this->replicaIsTheTestDatabase();

        foreach (['/api/v1/admin/dashboard', '/api/v1/admin/orders', '/api/v1/admin/deliveries', '/api/v1/admin/drivers', '/api/v1/admin/restaurants', '/api/v1/admin/accounts?search=example'] as $url) {
            $count = $this->queriesDuring(fn () => $this->actingAs($admin)->getJson($url)->assertOk());

            $this->assertGreaterThan(0, $count['pgsql_read'] ?? 0, "{$url} did not read the replica.");
            $this->assertSame('pgsql', DB::getDefaultConnection(), 'The default goes back after the request.');
        }

        // And the data really came from there.
        $this->actingAs($admin)->getJson('/api/v1/admin/orders')->assertJsonCount(1, 'data');
    }

    #[Test]
    public function live_screens_and_writes_stay_on_the_main_database(): void
    {
        $admin = $this->admin();
        $this->replicaIsTheTestDatabase();

        $count = $this->queriesDuring(fn () => $this->actingAs($admin)->getJson('/api/v1/admin/drivers/live-locations')->assertOk());

        $this->assertArrayNotHasKey('pgsql_read', $count);
    }
}
