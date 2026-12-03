<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Audit\AuditLogger;
use App\Casts\AuditDetails;
use App\Console\Commands\AnonymiseAuditLog;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\DriverDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Sensitive values are encrypted in the database (audit G-71): what a
 * database dump or a read-only account sees is ciphertext; the application
 * reads them as before.
 */
final class PersonalDataEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function phone_numbers_and_names_in_audit_details_are_encrypted_at_rest(): void
    {
        $log = app(AuditLogger::class)->record('customer.updated', after: [
            'phone' => '+243900000123', 'first_name' => 'Grace', 'status' => 'active',
        ]);

        $raw = (string) DB::table('audit_logs')->where('id', $log->getKey())->value('after');
        $this->assertStringNotContainsString('+243900000123', $raw);
        $this->assertStringNotContainsString('Grace', $raw);
        $stored = json_decode($raw, true);
        $this->assertSame('active', $stored['status'], 'non-personal details stay readable');
        $this->assertStringStartsWith(AuditDetails::PREFIX, $stored['phone']);

        $after = AuditLog::findOrFail($log->getKey())->after;
        $this->assertSame('+243900000123', $after['phone']);
        $this->assertSame('Grace', $after['first_name']);
    }

    #[Test]
    public function encrypted_details_are_still_removed_after_the_retention_period(): void
    {
        $this->travelTo(now()->subDays(200));
        $log = app(AuditLogger::class)->record('customer.updated', after: ['phone' => '+243900000124', 'status' => 'active']);
        $this->travelBack();

        Artisan::call(AnonymiseAuditLog::class);

        $after = json_decode((string) DB::table('audit_logs')->where('id', $log->getKey())->value('after'), true);
        $this->assertSame(['status' => 'active'], $after);
    }

    #[Test]
    public function entries_written_before_encryption_still_read(): void
    {
        $id = DB::table('audit_logs')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'action' => 'customer.updated',
            'after' => json_encode(['phone' => '+243900000125']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('+243900000125', AuditLog::findOrFail($id)->after['phone']);
    }

    #[Test]
    public function driver_document_paths_are_encrypted_at_rest(): void
    {
        $driver = Driver::factory()->create();
        $document = DriverDocument::create([
            'driver_id' => $driver->getKey(), 'type' => 'id_card',
            'file_path' => "drivers/{$driver->getAttribute('public_id')}/id_card.jpg.enc", 'status' => 'pending',
        ]);

        $raw = (string) DB::table('driver_documents')->where('id', $document->getKey())->value('file_path');
        $this->assertStringNotContainsString('drivers/', $raw);
        $this->assertStringEndsWith('id_card.jpg.enc', (string) $document->fresh()?->getAttribute('file_path'));
    }
}
