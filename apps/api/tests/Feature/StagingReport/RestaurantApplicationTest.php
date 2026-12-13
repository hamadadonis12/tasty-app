<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Models\RestaurantApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report, findings 8 and 9: the public "Apply to join" form.
 */
final class RestaurantApplicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Mail::fake();
    }

    /** @param  array<string, mixed>  $overrides */
    private function apply(array $overrides = []): string
    {
        return (string) $this->postJson('/api/v1/restaurant-applications', $overrides + [
            'restaurant_name' => "Mama's Kitchen",
            'contact_name' => 'Didier Mbala',
            'email' => 'didier@mama.test',
            'phone' => '+243 850 000 111',
            'city' => 'Kinshasa',
            'address' => '12 Avenue du Commerce, Gombe',
            'branch_count' => 1,
        ])->assertStatus(202)->json('data.message');
    }

    #[Test]
    public function a_second_application_from_the_same_email_reaches_the_reviewer(): void
    {
        $first = $this->apply();
        $second = $this->apply(['email' => 'Didier@Mama.test', 'restaurant_name' => "Mama's Kitchen Limete", 'branch_count' => 2, 'message' => 'We opened a second place.']);

        // The same answer either way, so the form tells nobody who applied,
        // and it says a repeat is added to the first.
        $this->assertSame($first, $second);
        $this->assertStringContainsString('already applied', $second);
        $this->assertSame(1, RestaurantApplication::query()->count());

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/restaurant-applications?status=submitted')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.restaurant_name', "Mama's Kitchen")
            ->assertJsonCount(1, 'data.0.resubmissions')
            ->assertJsonPath('data.0.resubmissions.0.restaurant_name', "Mama's Kitchen Limete")
            ->assertJsonPath('data.0.resubmissions.0.branch_count', 2)
            ->assertJsonPath('data.0.resubmissions.0.message', 'We opened a second place.');
    }

    #[Test]
    public function the_owner_s_setup_starts_the_first_branch_with_the_application_s_address(): void
    {
        $this->apply(['branch_count' => 3]);
        $application = RestaurantApplication::query()->sole();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-applications/{$application->public_id}/approve")->assertOk();

        $restaurant = $application->fresh()?->restaurant;
        $owner = User::query()->where('email', 'didier@mama.test')->sole();
        $this->forgetAuthenticatedUser();

        $this->actingAs($owner)->getJson("/api/v1/owner/restaurants/{$restaurant?->public_id}/setup")->assertOk()
            ->assertJsonPath('data.from_application.address', '12 Avenue du Commerce, Gombe')
            ->assertJsonPath('data.from_application.city', 'Kinshasa')
            ->assertJsonPath('data.from_application.branch_count', 3);

        // Once a branch exists, the suggestion goes away.
        $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/restaurants/{$restaurant?->public_id}/branches", [
                'name' => 'Gombe', 'address' => '12 Avenue du Commerce, Gombe', 'city' => 'Kinshasa', 'lat' => -4.30, 'lng' => 15.30,
            ])->assertCreated();

        $this->actingAs($owner)->getJson("/api/v1/owner/restaurants/{$restaurant?->public_id}/setup")->assertOk()
            ->assertJsonPath('data.from_application', null);
    }
}
