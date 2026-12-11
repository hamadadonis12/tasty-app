<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Customer;

use App\Domain\Accounts\Role;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Dietary preferences and allergies saved with the account (TL-005).
 */
final class DietaryPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function customerUser(): User
    {
        $this->seedRoles();
        $user = User::factory()->withRole(Role::Customer)->create();
        Customer::factory()->create(['user_id' => $user->id]);

        return $user;
    }

    #[Test]
    public function nothing_is_chosen_at_first_and_the_choices_come_in_words(): void
    {
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/dietary-preferences')->assertOk()
            ->assertJsonPath('data.dietary', [])
            ->assertJsonPath('data.allergens', [])
            ->assertJsonPath('data.options.dietary.0.code', 'vegetarian')
            ->assertJsonPath('data.options.dietary.0.label', 'Vegetarian');

        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/dietary-preferences', ['Accept-Language' => 'fr'])->assertOk()
            ->assertJsonPath('data.options.dietary.0.label', 'Végétarien');
    }

    #[Test]
    public function preferences_are_saved_with_the_account_and_exported(): void
    {
        $user = $this->customerUser();

        $this->actingAs($user)->putJson('/api/v1/customer/dietary-preferences', [
            'dietary' => ['halal', 'no_alcohol', 'halal'],
            'allergens' => ['peanuts'],
        ])->assertOk()->assertJsonPath('data.dietary', ['halal', 'no_alcohol'])->assertJsonPath('data.allergens', ['peanuts']);

        $this->actingAs($user)->getJson('/api/v1/customer/dietary-preferences')->assertOk()
            ->assertJsonPath('data.dietary', ['halal', 'no_alcohol']);

        $this->actingAs($user)->getJson('/api/v1/customer/account/export')->assertOk()
            ->assertJsonPath('data.dietary_preferences.dietary', ['halal', 'no_alcohol'])
            ->assertJsonPath('data.dietary_preferences.allergens', ['peanuts']);

        // Clearing them is saving nothing.
        $this->actingAs($user)->putJson('/api/v1/customer/dietary-preferences', ['dietary' => [], 'allergens' => []])
            ->assertOk()->assertJsonPath('data.dietary', []);
    }

    #[Test]
    public function only_known_codes_are_kept_and_guests_have_none(): void
    {
        $user = $this->customerUser();

        $this->actingAs($user)->putJson('/api/v1/customer/dietary-preferences', ['dietary' => ['carnivore'], 'allergens' => []])
            ->assertStatus(422);
        $this->actingAs($user)->putJson('/api/v1/customer/dietary-preferences', ['dietary' => [], 'allergens' => ['chocolate']])
            ->assertStatus(422);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/customer/dietary-preferences')->assertUnauthorized();
    }
}
