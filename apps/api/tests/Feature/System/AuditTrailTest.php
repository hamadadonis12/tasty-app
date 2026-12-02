<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Audit\AuditLogger;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The audit trail holds even against direct database access.
 */
final class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('audit_archive');
    }

    private function entry(string $when = 'now'): AuditLog
    {
        $log = app(AuditLogger::class)->record('test.action', actor: User::factory()->create());

        if ($when !== 'now') {
            // Written as if long ago - an INSERT, which the trigger allows.
            DB::table('audit_logs')->insert([
                'public_id' => (string) Str::uuid(),
                'action' => 'old.action',
                'created_at' => $when,
                'updated_at' => $when,
            ]);
        }

        return $log;
    }

    private function refused(callable $statement): void
    {
        try {
            DB::transaction(fn () => $statement());
            $this->fail('The database allowed it.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('audit_logs is append-only', $e->getMessage());
        }
    }

    #[Test]
    public function a_row_cannot_be_edited_from_sql(): void
    {
        $log = $this->entry();

        $this->refused(fn () => DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'rewritten']));

        $this->assertSame('test.action', $log->fresh()->action);
    }

    #[Test]
    public function a_row_cannot_be_deleted_or_the_table_emptied(): void
    {
        $this->entry();

        $this->refused(fn () => DB::table('audit_logs')->delete());
        $this->refused(fn () => DB::statement('truncate audit_logs'));

        $this->assertSame(1, AuditLog::count());
    }

    #[Test]
    public function the_prune_switch_alone_does_not_unlock_recent_rows(): void
    {
        $log = $this->entry();

        $this->refused(function () use ($log): void {
            DB::select("select set_config('tastylife.audit_prune', 'on', true)");
            DB::select("select set_config('tastylife.audit_retention_days', '730', true)");
            DB::table('audit_logs')->where('id', $log->id)->delete();
        });
    }

    #[Test]
    public function a_user_who_appears_in_the_trail_cannot_be_deleted(): void
    {
        $log = $this->entry();

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('users')->where('id', $log->actor_id)->delete());
    }

    #[Test]
    public function a_day_is_archived_once_with_its_checksum(): void
    {
        $this->travelTo(now('UTC')->setTime(12, 0));
        $this->entry();
        $this->travel(1)->day();

        $this->artisan('audit:archive')->assertSuccessful();

        $path = 'audit/'.now('UTC')->subDay()->format('Y/m/d').'.jsonl';
        $body = Storage::disk('audit_archive')->get($path);
        $this->assertStringContainsString('"action":"test.action"', $body);
        $this->assertStringStartsWith(hash('sha256', $body), Storage::disk('audit_archive')->get("{$path}.sha256"));

        // Signed, and a quiet edit is caught even with a matching .sha256
        // (audit G-70).
        $this->artisan('audit:verify')->assertSuccessful();
        Storage::disk('audit_archive')->put($path, $body.'{"action":"forged"}'."\n");
        Storage::disk('audit_archive')->put("{$path}.sha256", hash('sha256', $body.'{"action":"forged"}'."\n"));
        $this->artisan('audit:verify')->expectsOutputToContain('Changed or unsigned')->assertFailed();

        // Never overwritten.
        Storage::disk('audit_archive')->put($path, 'sealed');
        $this->artisan('audit:archive')->expectsOutputToContain('Already archived')->assertSuccessful();
        $this->assertSame('sealed', Storage::disk('audit_archive')->get($path));
    }

    #[Test]
    public function pruning_removes_only_old_rows_whose_day_is_archived(): void
    {
        $this->entry();
        $this->entry('2020-01-10 10:00:00+00');
        $this->entry('2020-01-11 10:00:00+00');

        $this->artisan('audit:archive', ['--date' => '2020-01-10'])->assertSuccessful();

        $this->artisan('audit:prune')->expectsOutputToContain('Kept 2020-01-11: not archived yet')->assertSuccessful();

        $this->assertSame(0, AuditLog::whereDate('created_at', '2020-01-10')->count());
        $this->assertSame(1, AuditLog::whereDate('created_at', '2020-01-11')->count());
        $this->assertSame(3, AuditLog::where('action', 'test.action')->count());
    }
}
