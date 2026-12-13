<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\DriverEligibility;
use App\Application\Drivers\DocumentExpiry;
use App\Models\Branch;
use App\Models\DispatchAttemptRejection;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Driver documents expire (audit G-121).
 */
final class DocumentExpiryTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // 09:00 in Kinshasa on 3 December.
        Carbon::setTestNow(Carbon::parse('2026-12-03 08:00:00', 'UTC'));
        Storage::fake('documents');

        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function document(string $type, ?string $expiresOn, string $status = 'approved'): DriverDocument
    {
        return DriverDocument::query()->create([
            'driver_id' => $this->driver->id,
            'type' => $type,
            'file_path' => 'drivers/x/'.Str::uuid().'.jpg.enc',
            'status' => $status,
            'expires_on' => $expiresOn,
            'reviewed_at' => $status === 'approved' ? now() : null,
            // Looked at by a reviewer (staging report S7).
            'opened_at' => now(),
        ]);
    }

    #[Test]
    public function reminders_go_once_per_step_to_the_inbox(): void
    {
        $this->document('licence', '2026-12-30');

        app(DocumentExpiry::class)->run();
        app(DocumentExpiry::class)->run();

        $notes = DB::table('user_notifications')->where('user_id', $this->driver->user_id)->get();
        $this->assertCount(1, $notes);
        $this->assertSame('driver.document_expiring', $notes[0]->type);
        $this->assertStringContainsString('driving licence', $notes[0]->body_key);

        // Seven days out: the next step, once.
        Carbon::setTestNow(Carbon::parse('2026-12-23 08:00:00', 'UTC'));
        app(DocumentExpiry::class)->run();
        app(DocumentExpiry::class)->run();

        $this->assertSame(2, DB::table('user_notifications')->where('user_id', $this->driver->user_id)->count());
    }

    #[Test]
    public function an_expired_required_document_takes_the_driver_out_of_dispatch(): void
    {
        $this->document('licence', '2026-12-02');
        $this->document('id_card', null);

        $this->assertSame(['licence'], app(DocumentExpiry::class)->expiredRequired($this->driver));

        // Refused at dispatch with its own reason...
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        app(DispatchService::class)->dispatch($order);
        $this->assertSame(DriverEligibility::DOCUMENT_EXPIRED, DispatchAttemptRejection::query()->where('driver_id', $this->driver->id)->value('reason'));

        // ...taken offline by the daily pass, and told...
        $result = app(DocumentExpiry::class)->run();
        $this->assertSame(1, $result['suspended']);
        $this->assertSame('offline', $this->driver->fresh()?->availability);
        $this->assertTrue(DB::table('user_notifications')->where('type', 'driver.document_expired')->exists());

        // ...and cannot go back online.
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/availability', ['online' => true])
            ->assertForbidden()->assertJsonPath('error.details.hint', 'document_expired');

        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/profile')
            ->assertOk()->assertJsonPath('data.document_expiry.expired', ['licence']);
    }

    #[Test]
    public function a_document_valid_until_today_is_still_valid_all_of_today(): void
    {
        $this->document('licence', '2026-12-03');

        $this->assertSame([], app(DocumentExpiry::class)->expiredRequired($this->driver));
    }

    #[Test]
    public function an_approved_driver_sends_a_renewal_and_an_administrator_approves_it_with_its_date(): void
    {
        $old = $this->document('licence', '2026-12-02');
        $admin = User::factory()->admin()->create();

        $upload = $this->actingAs($this->driver->user)->post('/api/v1/driver/documents', [
            'type' => 'licence',
            'file' => UploadedFile::fake()->image('licence.jpg'),
            'expires_on' => '2031-12-01',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.expires_on', '2031-12-01');

        // Anything else about an approved driver still goes through support.
        $this->actingAs($this->driver->user)->post('/api/v1/driver/documents', [
            'type' => 'photo',
            'file' => UploadedFile::fake()->image('me.jpg'),
        ], ['Accept' => 'application/json'])->assertForbidden();

        $this->actingAs($admin)->getJson('/api/v1/admin/drivers/documents/expiring?within_days=30')
            ->assertOk()->assertJsonPath('data.0.type', 'licence')
            ->assertJsonPath('data.0.expired', true)
            ->assertJsonPath('data.0.renewal_pending', true);

        $renewal = $upload->json('data.id');
        // A reviewer looks at it first (staging report S7).
        DriverDocument::query()->where('public_id', $renewal)->update(['opened_at' => now()]);

        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/drivers/{$this->driver->public_id}/documents/{$renewal}/review", ['decision' => 'approved'])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.expires_on', '2031-12-01');

        $this->assertSame('superseded', $old->fresh()?->status);
        $this->assertSame([], app(DocumentExpiry::class)->expiredRequired($this->driver));

        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/availability', ['online' => true])->assertOk();
    }

    #[Test]
    public function an_expiring_document_cannot_be_approved_without_a_date(): void
    {
        $pending = $this->document('insurance', null, 'pending');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/drivers/{$this->driver->public_id}/documents/{$pending->public_id}/review", ['decision' => 'approved'])
            ->assertStatus(422);

        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/drivers/{$this->driver->public_id}/documents/{$pending->public_id}/review", [
                'decision' => 'approved',
                'expires_on' => '2027-06-30',
            ])->assertOk();
    }

    #[Test]
    public function a_document_nobody_opened_cannot_be_accepted(): void
    {
        // Staging report S7.
        $pending = $this->document('insurance', null, 'pending');
        $pending->forceFill(['opened_at' => null])->save();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/drivers/{$this->driver->public_id}/documents/{$pending->public_id}/review", [
                'decision' => 'approved', 'expires_on' => '2027-06-30',
            ])->assertStatus(422)->assertJsonPath('error.details.decision.0', 'Open the document and look at it before accepting it.');

        $this->assertSame('pending', $pending->fresh()?->status);
    }
}
