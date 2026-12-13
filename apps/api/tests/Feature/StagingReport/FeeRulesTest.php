<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Models\AuditLog;
use App\Models\DeliveryFeeRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report S22: a negative base fee was saved as 0 without a word
 * (the console turned it into 0 before sending; the API itself refuses it),
 * and fee rules could not be deleted.
 */
final class FeeRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
    }

    private function rule(bool $active): string
    {
        return (string) $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/fee-rules', ['name' => 'QA rule', 'base_fee_centimes' => 100000, 'per_ring_centimes' => 0, 'active' => $active])
            ->assertCreated()->json('data.id');
    }

    #[Test]
    public function a_negative_fee_is_refused_with_a_message(): void
    {
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/pricing/fee-rules', ['name' => 'Neg', 'base_fee_centimes' => -50000, 'per_ring_centimes' => 0])
            ->assertStatus(422)->assertJsonPath('error.details.base_fee_centimes.0', fn (?string $m): bool => $m !== null && $m !== '');
    }

    #[Test]
    public function a_switched_off_rule_can_be_deleted_and_it_is_audited(): void
    {
        $id = $this->rule(active: false);

        $this->actingAs($this->admin)->deleteJson("/api/v1/admin/pricing/fee-rules/{$id}")->assertNoContent();

        $this->assertFalse(DeliveryFeeRule::query()->where('public_id', $id)->exists());
        $log = AuditLog::query()->where('action', 'pricing.fee_rule.deleted')->sole();
        $this->assertSame('QA rule', $log->before['name'] ?? null);
    }

    #[Test]
    public function a_rule_in_use_must_be_switched_off_first(): void
    {
        $id = $this->rule(active: true);

        $this->actingAs($this->admin)->deleteJson("/api/v1/admin/pricing/fee-rules/{$id}")
            ->assertStatus(422)->assertJsonPath('error.details.rule.0', 'Switch this fee rule off before deleting it.');
        $this->assertTrue(DeliveryFeeRule::query()->where('public_id', $id)->exists());
    }
}
