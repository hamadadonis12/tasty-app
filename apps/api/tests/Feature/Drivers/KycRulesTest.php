<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Drivers\KycService;
use App\Domain\Drivers\KycStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Driver ID checks follow rules (audit G-157).
 */
final class KycRulesTest extends TestCase
{
    use RefreshDatabase;

    private function document(Driver $driver, string $status): void
    {
        DriverDocument::create([
            'driver_id' => $driver->id, 'type' => 'id_card', 'status' => $status,
            'file_path' => 'kyc/'.uniqid().'.jpg',
            // Looked at by a reviewer (staging report S7).
            'opened_at' => now(),
        ]);
    }

    #[Test]
    public function a_rejected_driver_is_never_approved_straight_away(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $driver = Driver::factory()->create(['kyc_status' => KycStatus::Rejected]);
        $this->document($driver, 'pending');

        try {
            app(KycService::class)->decide($driver, KycStatus::Approved, $admin);
            $this->fail('Rejected went straight to approved.');
        } catch (DomainException $e) {
            $this->assertSame('INVALID_STAGE_TRANSITION', $e->errorCode->value);
        }

        // Back to checking first, then approved.
        app(KycService::class)->decide($driver, KycStatus::Pending, $admin);
        $approved = app(KycService::class)->decide($driver->fresh(), KycStatus::Approved, $admin);
        $this->assertSame(KycStatus::Approved, $approved->kyc_status);
    }

    #[Test]
    public function only_rejected_documents_are_not_enough_to_approve(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $driver = Driver::factory()->create(['kyc_status' => KycStatus::Pending]);
        $this->document($driver, 'rejected');

        $this->expectException(DomainException::class);
        app(KycService::class)->decide($driver, KycStatus::Approved, $admin);
    }

    #[Test]
    public function approving_needs_the_right_to_see_the_documents(): void
    {
        $this->seedRoles();
        $decider = User::factory()->create();
        $decider->givePermissionTo('admin.driver.kyc.decide');
        $driver = Driver::factory()->create(['kyc_status' => KycStatus::Pending]);
        $this->document($driver, 'pending');

        $this->actingAs($decider)
            ->postJson("/api/v1/admin/drivers/{$driver->public_id}/kyc", ['decision' => 'approved'])
            ->assertForbidden();
    }
}
