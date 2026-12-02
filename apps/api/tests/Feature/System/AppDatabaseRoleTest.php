<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The running app's database account cannot touch the audit trail's
 * protection (audits G-70, N-02).
 *
 * Not RefreshDatabase: the limited account connects separately and must see
 * committed rows. The test cleans up its own role.
 */
final class AppDatabaseRoleTest extends TestCase
{
    private const ROLE = 'tastylife_app_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');

        config(['database.app_password' => 'limited_test_password']);
        Artisan::call('db:app-role', ['--role' => self::ROLE]);

        config(['database.connections.limited' => array_merge(config('database.connections.pgsql'), [
            'username' => self::ROLE, 'password' => 'limited_test_password',
        ])]);
    }

    protected function tearDown(): void
    {
        DB::purge('limited');
        parent::tearDown();
    }

    #[Test]
    public function it_can_read_and_write_rows(): void
    {
        $limited = DB::connection('limited');

        // Inside a transaction that is rolled back: audit rows cannot be
        // deleted afterwards, by design.
        $limited->beginTransaction();
        $this->assertIsInt((int) $limited->table('users')->count());
        $limited->table('audit_logs')->insert([
            'public_id' => (string) Str::uuid(), 'action' => 'test.limited_account',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue($limited->table('audit_logs')->where('action', 'test.limited_account')->exists());
        $limited->rollBack();
    }

    #[Test]
    public function it_cannot_switch_off_the_audit_protection(): void
    {
        $this->expectException(QueryException::class);
        DB::connection('limited')->statement('alter table audit_logs disable trigger audit_logs_append_only');
    }

    #[Test]
    public function it_cannot_empty_the_audit_trail_by_lowering_the_retention(): void
    {
        $limited = DB::connection('limited');

        $limited->beginTransaction();
        $id = $limited->table('audit_logs')->insertGetId([
            'public_id' => (string) Str::uuid(), 'action' => 'test.recent',
            'created_at' => now()->subDays(30), 'updated_at' => now(),
        ]);

        try {
            $limited->select("select set_config('tastylife.audit_prune', 'on', true)");
            $limited->select("select set_config('tastylife.audit_retention_days', '0', true)");
            $limited->table('audit_logs')->where('id', $id)->delete();
            $this->fail('A month-old audit row was deleted.');
        } catch (QueryException) {
            $this->assertTrue(true);
        } finally {
            $limited->rollBack();
        }
    }
}
