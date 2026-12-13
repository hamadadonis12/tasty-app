<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report, finding 12: errors in developer wording.
 */
final class PlainWordingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function setting_an_unfinished_restaurant_active_says_what_is_missing_in_words(): void
    {
        $admin = User::factory()->admin()->create();
        $restaurant = Restaurant::factory()->create(['status' => RestaurantStatus::Pending]);

        foreach (['en' => 'Still missing: a branch, opening hours for every branch', 'fr' => 'Il manque encore : une succursale, des horaires pour chaque succursale'] as $language => $expected) {
            $message = $this->actingAs($admin)->withHeaders(['Accept-Language' => $language, 'Idempotency-Key' => (string) Str::uuid()])
                ->postJson("/api/v1/admin/restaurants/{$restaurant->public_id}/status", ['status' => 'active', 'reason' => 'Checked'])
                ->assertStatus(422)->json('error.details.status.0');

            $this->assertStringContainsString($expected, (string) $message);
            $this->assertStringNotContainsString('profile', (string) $message);
        }
    }

    #[Test]
    public function a_percentage_over_100_is_refused_in_percent_not_in_bps(): void
    {
        $admin = User::factory()->admin()->create();

        $message = $this->actingAs($admin)->withHeaders(['Accept-Language' => 'en', 'Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/v1/admin/discount-codes', ['code' => 'TOOMUCH', 'kind' => 'percent', 'percent_bps' => 15000])
            ->assertStatus(422)->json('error.details.percent_bps.0');

        $this->assertSame('The percentage cannot be more than 100%.', $message);

        $french = $this->actingAs($admin)->withHeaders(['Accept-Language' => 'fr', 'Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/v1/admin/discount-codes', ['code' => 'TOOMUCH', 'kind' => 'percent', 'percent_bps' => 15000])
            ->assertStatus(422)->json('error.details.percent_bps.0');

        $this->assertSame('Le pourcentage ne peut pas dépasser 100 %.', $french);
    }
}
