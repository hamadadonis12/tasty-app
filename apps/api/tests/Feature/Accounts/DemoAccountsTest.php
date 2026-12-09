<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\Driver;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Demo accounts never become a way into the live system (audits G-139, N-05).
 */
final class DemoAccountsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_seeder_has_no_built_in_password(): void
    {
        config(['demo.password' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DEMO_PASSWORD');

        $this->seed(DemoSeeder::class);
    }

    #[Test]
    public function the_seeder_refuses_a_live_server_even_when_told_it_is_local(): void
    {
        $this->app['env'] = 'local';
        config(['app.url' => 'https://api.tastylife.example', 'demo.password' => 'long-enough-demo-pass']);

        try {
            $this->seed(DemoSeeder::class);
            $this->fail('The seeder should refuse an https:// server.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('https://', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function demo_accounts_can_be_switched_off_in_one_command(): void
    {
        $this->seedRoles();
        $demoAdmin = User::factory()->admin()->create(['email' => 'admin@tastylife.test']);
        $demoAdmin->createToken('x');
        $real = User::factory()->admin()->create(['email' => 'ops@tastylife.cd']);

        $this->artisan('demo:remove-accounts --dry-run')->assertSuccessful();
        $this->assertFalse($demoAdmin->fresh()->isSuspended());

        $this->artisan('demo:remove-accounts')->assertSuccessful();

        $this->assertTrue($demoAdmin->fresh()->isSuspended());
        $this->assertSame(0, $demoAdmin->tokens()->count());
        $this->assertFalse($real->fresh()->isSuspended());
    }

    #[Test]
    public function a_demo_driver_whose_sign_in_email_was_moved_is_still_found(): void
    {
        $this->seedRoles();
        // Moved by an earlier run of the driver email migration: placeholder
        // sign-in, the demo address kept as contact email.
        $driver = User::factory()->create(['email' => 'driver-moved-1@drivers.tastylife.invalid']);
        $driver->assignRole('driver');
        Driver::factory()->create(['user_id' => $driver->id, 'contact_email' => 'jean-mukendi@drivers.tastylife.test']);
        $driver->createToken('x');
        $realDriver = User::factory()->create(['email' => 'driver-moved-2@drivers.tastylife.invalid']);
        $realDriver->assignRole('driver');
        Driver::factory()->create(['user_id' => $realDriver->id, 'contact_email' => 'jean@gmail.com']);

        $this->artisan('demo:remove-accounts')->assertSuccessful();

        $this->assertTrue($driver->fresh()->isSuspended());
        $this->assertSame(0, $driver->tokens()->count());
        $this->assertFalse($realDriver->fresh()->isSuspended());
    }
}
