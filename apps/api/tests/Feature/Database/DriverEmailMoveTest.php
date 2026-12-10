<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Driver;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Existing drivers' typed emails move to contact details (PR #53 review,
 * finding 6).
 */
final class DriverEmailMoveTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_08_200400_move_existing_driver_sign_in_emails.php';

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function driver(string $email, string $role = 'driver'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->assignRole($role);
        Driver::factory()->create(['user_id' => $user->id]);

        return $user;
    }

    #[Test]
    public function a_driver_only_account_gives_up_its_typed_email_and_keeps_it_as_contact(): void
    {
        $this->seedRoles();
        $driver = $this->driver('cfo@some-restaurant.cd');

        $this->migration()->up();

        $this->assertMatchesRegularExpression('/^driver-moved-[0-9a-f-]{36}@drivers\.tastylife\.invalid$/', $driver->fresh()->email);
        $this->assertSame('cfo@some-restaurant.cd', Driver::where('user_id', $driver->id)->value('contact_email'));

        // The address is free for an invitation now.
        $this->assertFalse(User::where('email', 'cfo@some-restaurant.cd')->exists());
    }

    #[Test]
    public function shared_accounts_and_placeholders_are_left_alone(): void
    {
        $this->seedRoles();
        $owner = $this->driver('boss@burgerlab.cd');
        $owner->assignRole('restaurant_owner');
        $member = $this->driver('cook@burgerlab.cd');
        RestaurantUser::factory()->staff()->create(['restaurant_id' => Restaurant::factory()->create()->id, 'user_id' => $member->id]);
        $placeholder = $this->driver('driver-abc@drivers.tastylife.invalid');

        $this->migration()->up();

        $this->assertSame('boss@burgerlab.cd', $owner->fresh()->email);
        $this->assertSame('cook@burgerlab.cd', $member->fresh()->email);
        $this->assertSame('driver-abc@drivers.tastylife.invalid', $placeholder->fresh()->email);
        $this->assertNull(Driver::where('user_id', $owner->id)->value('contact_email'));
    }

    #[Test]
    public function demo_addresses_stay_so_the_demo_switch_off_still_finds_them(): void
    {
        $this->seedRoles();
        $demo = $this->driver('jean-mukendi@drivers.tastylife.test');

        $this->migration()->up();

        $this->assertSame('jean-mukendi@drivers.tastylife.test', $demo->fresh()->email);
        $this->assertNull(Driver::where('user_id', $demo->id)->value('contact_email'));

        $this->artisan('demo:remove-accounts')->assertSuccessful();
        $this->assertTrue($demo->fresh()->isSuspended());
    }

    #[Test]
    public function it_can_be_undone_unless_the_address_was_taken_since(): void
    {
        $this->seedRoles();
        $kept = $this->driver('kept@example.cd');
        $taken = $this->driver('taken@example.cd');
        // A driver who signed up after L6: placeholder plus contact email.
        $newer = $this->driver('driver-new@drivers.tastylife.invalid');
        Driver::where('user_id', $newer->id)->update(['contact_email' => 'newer@example.cd']);

        $this->migration()->up();
        User::factory()->owner()->create(['email' => 'taken@example.cd']);
        $this->migration()->down();

        $this->assertSame('kept@example.cd', $kept->fresh()->email);
        $this->assertStringStartsWith('driver-moved-', $taken->fresh()->email);
        $this->assertSame('driver-new@drivers.tastylife.invalid', $newer->fresh()->email);
    }
}
