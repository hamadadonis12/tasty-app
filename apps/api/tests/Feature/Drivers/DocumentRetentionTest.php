<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Drivers\DriverDocuments;
use App\Domain\Drivers\KycStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Identity document files are deleted a set time after the review decision
 * (tracker G-71, config/retention.php).
 */
final class DocumentRetentionTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00', 'UTC'));
        Storage::fake('documents');

        $this->driver = Driver::factory()->create(['kyc_status' => KycStatus::Approved]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function document(string $status, int $decidedDaysAgo, ?string $expiresOn = null, ?Driver $driver = null): DriverDocument
    {
        $driver ??= $this->driver;
        $path = "drivers/{$driver->public_id}/".Str::uuid().'.jpg.enc';
        Storage::disk('documents')->put($path, 'encrypted bytes');

        $document = DriverDocument::query()->create([
            'driver_id' => $driver->id,
            'type' => 'licence',
            'file_path' => $path,
            'status' => $status,
            'expires_on' => $expiresOn,
            'reviewed_at' => $status === 'pending' ? null : now()->subDays($decidedDaysAgo),
        ]);
        $document->timestamps = false;
        $document->forceFill(['updated_at' => now()->subDays($decidedDaysAgo)])->save();

        return $document;
    }

    #[Test]
    public function rejected_and_replaced_documents_lose_their_file_after_the_set_time(): void
    {
        $oldRejected = $this->document('rejected', 31);
        $oldReplaced = $this->document('superseded', 40);
        $recentRejected = $this->document('rejected', 5);
        $oldPath = (string) $oldRejected->file_path;

        Artisan::call('drivers:prune-documents');

        Storage::disk('documents')->assertMissing($oldPath);
        $oldRejected->refresh();
        $this->assertNull($oldRejected->file_path);
        $this->assertNotNull($oldRejected->getAttribute('file_removed_at'));
        $this->assertSame('rejected', $oldRejected->status, 'the record of the decision stays');
        $this->assertNull($oldReplaced->fresh()?->file_path);

        $this->assertNotNull($recentRejected->fresh()?->file_path);
        Storage::disk('documents')->assertExists((string) $recentRejected->file_path);

        $audit = AuditLog::where('action', 'driver.document_file_removed')->where('subject_id', $oldRejected->id)->firstOrFail();
        $this->assertSame('retention:decided', $audit->reason);
    }

    #[Test]
    public function the_period_is_configurable(): void
    {
        config(['retention.driver_documents_rejected_days' => 3]);
        $document = $this->document('rejected', 5);

        Artisan::call('drivers:prune-documents');

        $this->assertNull($document->fresh()?->file_path);
    }

    #[Test]
    public function an_approved_document_is_kept_while_it_is_valid_and_deleted_once_long_expired(): void
    {
        $valid = $this->document('approved', 400, '2027-06-01');
        $noExpiry = $this->document('approved', 400);
        $justExpired = $this->document('approved', 400, '2026-11-01');
        $longExpired = $this->document('approved', 400, '2026-08-01');
        $pending = $this->document('pending', 400);

        Artisan::call('drivers:prune-documents');

        $this->assertNotNull($valid->fresh()?->file_path);
        $this->assertNotNull($noExpiry->fresh()?->file_path);
        $this->assertNotNull($justExpired->fresh()?->file_path);
        $this->assertNotNull($pending->fresh()?->file_path, 'a document waiting for review is never touched');
        $this->assertNull($longExpired->fresh()?->file_path);
    }

    #[Test]
    public function a_turned_down_or_deleted_drivers_documents_go_after_the_set_time(): void
    {
        $rejectedDriver = Driver::factory()->create(['kyc_status' => KycStatus::Rejected, 'kyc_decided_at' => now()->subDays(100)]);
        $recentlyRejected = Driver::factory()->create(['kyc_status' => KycStatus::Rejected, 'kyc_decided_at' => now()->subDays(10)]);
        $deleted = Driver::factory()->create();
        User::whereKey($deleted->user_id)->update(['account_deleted_at' => now()->subDays(91)]);

        $a = $this->document('approved', 200, null, $rejectedDriver);
        $b = $this->document('approved', 200, null, $recentlyRejected);
        $c = $this->document('approved', 200, '2030-01-01', $deleted);

        Artisan::call('drivers:prune-documents');

        $this->assertNull($a->fresh()?->file_path);
        $this->assertNotNull($b->fresh()?->file_path);
        $this->assertNull($c->fresh()?->file_path);
        $this->assertSame('retention:driver_ended', AuditLog::where('subject_id', $a->id)->where('action', 'driver.document_file_removed')->value('reason'));
    }

    #[Test]
    public function a_removed_file_cannot_be_opened_and_a_second_run_does_nothing(): void
    {
        $document = $this->document('rejected', 60);
        Artisan::call('drivers:prune-documents');
        Artisan::call('drivers:prune-documents');

        $this->assertSame(1, AuditLog::where('action', 'driver.document_file_removed')->count());

        $admin = User::factory()->create();
        $this->expectException(DomainException::class);
        app(DriverDocuments::class)->open($document->fresh() ?? $document, $admin);
    }
}
