<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Personal data leaves the audit trail after a while; the entries stay
 * (audit NF-051).
 */
final class AuditPersonalDataTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function old_entries_lose_their_ip_and_personal_details_and_keep_the_rest(): void
    {
        $old = $this->entry(now()->subDays(120), ['email' => 'staff@example.com', 'role' => 'staff', 'phone' => '+243850000001']);
        $recent = $this->entry(now()->subDays(10), ['email' => 'new@example.com', 'role' => 'staff']);

        $this->artisan('audit:anonymise')->expectsOutputToContain('1 audit entries')->assertSuccessful();

        $row = DB::table('audit_logs')->where('id', $old)->first();
        $this->assertNull($row->ip_address);
        $this->assertSame(['role' => 'staff'], json_decode((string) $row->after, true));
        $this->assertSame('restaurant.staff.created', $row->action, 'The event itself stays.');

        $kept = DB::table('audit_logs')->where('id', $recent)->first();
        $this->assertSame('203.0.113.9', $kept->ip_address);
        $this->assertSame('new@example.com', json_decode((string) $kept->after, true)['email']);
    }

    #[Test]
    public function the_period_is_configurable_but_never_under_thirty_days(): void
    {
        config(['audit.personal_data_days' => 5]);
        $twenty = $this->entry(now()->subDays(20), ['role' => 'staff']);
        $forty = $this->entry(now()->subDays(40), ['role' => 'staff']);

        $this->artisan('audit:anonymise')->assertSuccessful();

        $this->assertNotNull(DB::table('audit_logs')->where('id', $twenty)->value('ip_address'));
        $this->assertNull(DB::table('audit_logs')->where('id', $forty)->value('ip_address'));
    }

    #[Test]
    public function the_database_allows_only_that_change_and_only_when_announced(): void
    {
        $id = $this->entry(now()->subDays(120), ['email' => 'a@example.com']);

        // Not announced: refused, as before.
        $this->refused(fn () => DB::table('audit_logs')->where('id', $id)->update(['ip_address' => null]));

        // Announced, but rewriting who did what: refused.
        $this->refused(function () use ($id): void {
            $this->announce();
            DB::table('audit_logs')->where('id', $id)->update(['ip_address' => null, 'action' => 'rewritten']);
        });

        // Announced, but on a fresh entry: refused.
        $fresh = $this->entry(now()->subDays(5), []);
        $this->refused(function () use ($fresh): void {
            $this->announce();
            DB::table('audit_logs')->where('id', $fresh)->update(['ip_address' => null]);
        });

        // Announced, but replacing the IP rather than removing it: refused.
        $this->refused(function () use ($id): void {
            $this->announce();
            DB::table('audit_logs')->where('id', $id)->update(['ip_address' => '10.0.0.1']);
        });

        $this->assertSame('203.0.113.9', DB::table('audit_logs')->where('id', $id)->value('ip_address'));
    }

    #[Test]
    public function the_archive_never_receives_personal_data(): void
    {
        Storage::fake('audit_archive');
        $this->entry(now('UTC')->subDay()->setTime(12, 0), ['email' => 'staff@example.com', 'role' => 'staff']);

        $this->artisan('audit:archive')->assertSuccessful();

        $body = Storage::disk('audit_archive')->get('audit/'.now('UTC')->subDay()->format('Y/m/d').'.jsonl');
        $line = json_decode(trim((string) $body), true);

        $this->assertStringNotContainsString('203.0.113.9', (string) $body);
        $this->assertStringNotContainsString('staff@example.com', (string) $body);
        $this->assertSame(['role' => 'staff'], json_decode($line['after'], true));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $line['ip_fingerprint']);
    }

    /** @param  array<string, string>  $after */
    private function entry(\DateTimeInterface $at, array $after): int
    {
        return (int) DB::table('audit_logs')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'action' => 'restaurant.staff.created',
            'subject_type' => 'App\\Models\\RestaurantUser',
            'subject_id' => 1,
            'after' => json_encode($after),
            'ip_address' => '203.0.113.9',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function announce(): void
    {
        DB::select("select set_config('tastylife.audit_anonymise', 'on', true)");
    }

    private function refused(callable $statement): void
    {
        try {
            DB::transaction(fn () => $statement());
            $this->fail('The database allowed it.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('audit_logs is append-only', $e->getMessage());
        }

        $this->assertGreaterThan(0, AuditLog::count());
    }
}
