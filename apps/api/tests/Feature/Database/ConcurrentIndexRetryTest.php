<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A re-run of the support-tool index migration repairs what a failed
 * concurrent build left behind (PR #60 review).
 *
 * CONCURRENTLY cannot run inside a transaction, so this test does not wrap
 * itself in one; it puts back everything it changes.
 */
final class ConcurrentIndexRetryTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_08_110000_index_customer_search_and_broadcast_inbox.php';

    /** @return array<int, string|null> */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function indexState(string $name): ?object
    {
        return DB::selectOne(<<<'SQL'
            select i.indexrelid::bigint as oid, i.indisvalid as valid, t.relname as table_name
            from pg_index i
            join pg_class c on c.oid = i.indexrelid
            join pg_class t on t.oid = i.indrelid
            where c.relname = ?
            SQL, [$name]);
    }

    #[Test]
    public function an_invalid_leftover_is_rebuilt_and_valid_indexes_are_left_alone(): void
    {
        $kept = $this->indexState('user_notifications_broadcast_id_user_id_unique');
        $this->assertNotNull($kept);

        // A concurrent build that fails leaves an INVALID index of its name.
        DB::statement('drop index concurrently if exists customers_phone_index');
        DB::statement('create table concurrent_index_probe (v int)');
        DB::statement('insert into concurrent_index_probe values (1), (1)');

        try {
            try {
                DB::statement('create unique index concurrently customers_phone_index on concurrent_index_probe (v)');
                $this->fail('The unique build over duplicates should fail.');
            } catch (QueryException) {
                // Expected: the build fails and leaves the index INVALID.
            }
            $this->assertFalse((bool) $this->indexState('customers_phone_index')->valid);

            $this->migration()->up();

            $rebuilt = $this->indexState('customers_phone_index');
            $this->assertTrue((bool) $rebuilt->valid);
            $this->assertSame('customers', $rebuilt->table_name);
            $this->assertSame($kept->oid, $this->indexState('user_notifications_broadcast_id_user_id_unique')->oid);
        } finally {
            DB::statement('drop table if exists concurrent_index_probe');
            DB::statement('create index concurrently if not exists customers_phone_index on customers (phone)');
        }
    }
}
