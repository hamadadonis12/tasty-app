<?php

declare(strict_types=1);

namespace Tests\Feature\Restaurants;

use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who may see which restaurant and which branch.
 *
 * Every assertion here calls the API directly with the wrong account. Hiding a
 * control in the portal is not a control, so none of these tests go anywhere
 * near the UI.
 */
final class BranchScopingTest extends TestCase
{
    use RefreshDatabase;

    private User $burgerLabOwner;

    private Restaurant $burgerLab;

    private Branch $gombe;

    private Branch $limete;

    private User $rivalOwner;

    private Branch $rivalBranch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->burgerLab = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->gombe = Branch::factory()->create(['restaurant_id' => $this->burgerLab->id, 'name' => 'Gombe']);
        $this->limete = Branch::factory()->inLimete()->create([
            'restaurant_id' => $this->burgerLab->id, 'name' => 'Limete',
        ]);

        $this->burgerLabOwner = User::factory()->owner()->create();
        RestaurantUser::create([
            'restaurant_id' => $this->burgerLab->id,
            'user_id' => $this->burgerLabOwner->id,
            'role' => 'owner',
        ]);

        $rival = Restaurant::factory()->create(['name' => "Shawar'Mama"]);
        $this->rivalBranch = Branch::factory()->create(['restaurant_id' => $rival->id, 'name' => 'Bandal']);
        $this->rivalOwner = User::factory()->owner()->create();
        RestaurantUser::create([
            'restaurant_id' => $rival->id,
            'user_id' => $this->rivalOwner->id,
            'role' => 'owner',
        ]);
    }

    #[Test]
    public function an_owner_sees_their_own_restaurant_and_every_branch_of_it(): void
    {
        $response = $this->actingAs($this->burgerLabOwner)->getJson('/api/v1/owner/restaurants');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('Burger Lab', $response->json('data.0.name'));

        $names = collect($response->json('data.0.branches'))->pluck('name')->sort()->values();
        $this->assertSame(['Gombe', 'Limete'], $names->all());
    }

    #[Test]
    public function an_owner_never_sees_another_owners_restaurant(): void
    {
        $response = $this->actingAs($this->burgerLabOwner)->getJson('/api/v1/owner/restaurants');

        $this->assertNotContains(
            "Shawar'Mama",
            collect($response->json('data'))->pluck('name')->all()
        );
    }

    #[Test]
    public function an_owner_cannot_read_another_owners_branch_directly(): void
    {
        // The id is guessable in the sense that it is in the response of
        // whoever does own it, so the check has to be on the server.
        $this->actingAs($this->burgerLabOwner)
            ->getJson("/api/v1/owner/branches/{$this->rivalBranch->public_id}")
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function a_branch_that_is_not_yours_is_not_found_rather_than_forbidden(): void
    {
        $mine = $this->actingAs($this->burgerLabOwner)
            ->getJson("/api/v1/owner/branches/{$this->gombe->public_id}")->assertOk();

        $theirs = $this->actingAs($this->burgerLabOwner)
            ->getJson("/api/v1/owner/branches/{$this->rivalBranch->public_id}");

        $missing = $this->actingAs($this->burgerLabOwner)
            ->getJson('/api/v1/owner/branches/00000000-0000-0000-0000-000000000000');

        $this->assertSame('Gombe', $mine->json('data.name'));

        // A branch that exists but is not mine, and a branch that does not
        // exist, are indistinguishable. Otherwise the endpoint confirms which
        // ids are real for a competitor.
        $this->assertSame($theirs->status(), $missing->status());
        $this->assertSame($theirs->json('error.code'), $missing->json('error.code'));
    }

    #[Test]
    public function staff_scoped_to_one_branch_do_not_learn_the_other_exists(): void
    {
        $staff = User::factory()->staff()->create();
        $membership = RestaurantUser::create([
            'restaurant_id' => $this->burgerLab->id,
            'user_id' => $staff->id,
            'role' => 'staff',
        ]);
        $membership->branches()->attach($this->gombe->id);

        $response = $this->actingAs($staff)->getJson('/api/v1/owner/restaurants');

        $names = collect($response->json('data.0.branches'))->pluck('name')->all();
        $this->assertSame(['Gombe'], $names);

        $this->actingAs($staff)
            ->getJson("/api/v1/owner/branches/{$this->limete->public_id}")
            ->assertStatus(404);
    }

    #[Test]
    public function an_owner_with_no_branch_restriction_covers_the_whole_restaurant(): void
    {
        // Owners are not enumerated branch by branch. Opening a new branch must
        // not require remembering to grant the owner access to it.
        $newBranch = Branch::factory()->create([
            'restaurant_id' => $this->burgerLab->id, 'name' => 'Ngaliema',
        ]);

        $this->actingAs($this->burgerLabOwner)
            ->getJson("/api/v1/owner/branches/{$newBranch->public_id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Ngaliema');
    }

    #[Test]
    public function a_driver_cannot_reach_the_owner_endpoints_at_all(): void
    {
        $driver = User::factory()->driver()->create();

        $this->actingAs($driver)->getJson('/api/v1/owner/restaurants')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($driver)
            ->getJson("/api/v1/owner/branches/{$this->gombe->public_id}")
            ->assertStatus(404);
    }

    #[Test]
    public function a_suspended_owner_loses_access_to_their_own_branches(): void
    {
        $this->actingAs($this->burgerLabOwner)->getJson('/api/v1/owner/restaurants')->assertOk();

        $this->burgerLabOwner->suspend('Unpaid commission');
        $this->forgetAuthenticatedUser();

        $this->actingAs($this->burgerLabOwner->fresh())
            ->getJson('/api/v1/owner/restaurants')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'ACCOUNT_SUSPENDED');
    }

    #[Test]
    public function the_branch_payload_carries_the_derived_h3_cell(): void
    {
        $response = $this->actingAs($this->burgerLabOwner)
            ->getJson("/api/v1/owner/branches/{$this->gombe->public_id}")->assertOk();

        // Derived by the backend from the coordinates, never accepted from a
        // client - a branch that could declare its own cell could place itself
        // next to every driver in the city.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{15}$/', $response->json('data.h3_cell'));
        $this->assertNotSame($this->gombe->h3_cell, $this->limete->h3_cell);
    }
}
