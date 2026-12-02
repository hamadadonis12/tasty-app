<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\OtpCode;
use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Default address, signup codes and one profile per login are links the
 * database keeps (audit NF-057).
 */
final class CustomerLinksTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_03_320000_link_default_address_signup_codes_and_logins.php';

    #[Test]
    public function deleting_the_default_address_empties_the_link(): void
    {
        $customer = Customer::factory()->create();
        $address = CustomerAddress::factory()->create(['customer_id' => $customer->id]);
        $customer->forceFill(['default_address_id' => $address->id])->save();

        DB::table('customer_addresses')->where('id', $address->id)->delete();

        $this->assertNull($customer->fresh()?->getAttribute('default_address_id'));
    }

    #[Test]
    public function a_default_address_that_does_not_exist_is_refused(): void
    {
        $customer = Customer::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('customers')->where('id', $customer->id)->update(['default_address_id' => 999999]);
    }

    #[Test]
    public function removing_a_registration_empties_its_codes_link(): void
    {
        $registration = $this->registration();
        $code = OtpCode::forceCreate(['phone' => '+243850000009', 'purpose' => 'signup', 'code_hash' => 'x',
            'expires_at' => now()->addMinutes(5), 'pending_registration_id' => $registration->id]);

        DB::table('pending_registrations')->where('id', $registration->id)->delete();

        $this->assertNull($code->fresh()?->getAttribute('pending_registration_id'));
    }

    #[Test]
    public function one_login_cannot_have_two_customer_profiles(): void
    {
        $user = User::factory()->create();
        Customer::factory()->create(['user_id' => $user->id]);

        $this->expectException(QueryException::class);
        Customer::factory()->create(['user_id' => $user->id]);
    }

    #[Test]
    public function the_migration_repairs_existing_rows_before_adding_the_rules(): void
    {
        $migration = $this->migration();
        $migration->down();

        $user = User::factory()->create();
        $older = Customer::factory()->create(['user_id' => $user->id]);
        $newer = Customer::factory()->create(['user_id' => $user->id]);

        $someoneElses = CustomerAddress::factory()->create(['customer_id' => $older->id]);
        $own = CustomerAddress::factory()->create(['customer_id' => $older->id]);
        $older->forceFill(['default_address_id' => $own->id])->save();
        $newer->forceFill(['default_address_id' => $someoneElses->id])->save();
        $gone = Customer::factory()->create();
        $gone->forceFill(['default_address_id' => 999999])->save();

        $orphan = OtpCode::forceCreate(['phone' => '+243850000010', 'purpose' => 'signup', 'code_hash' => 'x',
            'expires_at' => now()->addMinutes(5), 'pending_registration_id' => 999999]);

        $migration->up();

        $this->assertSame($own->id, $older->fresh()?->getAttribute('default_address_id'), 'A correct default is kept.');
        $this->assertNull($newer->fresh()?->getAttribute('default_address_id'), 'Another customer\'s address is not a default.');
        $this->assertNull($gone->fresh()?->getAttribute('default_address_id'));
        $this->assertNull($orphan->fresh()?->getAttribute('pending_registration_id'));
        $this->assertSame($user->id, $older->fresh()?->getAttribute('user_id'), 'The oldest profile keeps the login.');
        $this->assertNull($newer->fresh()?->getAttribute('user_id'));
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function registration(): PendingRegistration
    {
        return PendingRegistration::forceCreate([
            'public_id' => (string) Str::uuid(), 'first_name' => 'A', 'last_name' => 'B',
            'email' => 'a@example.com', 'phone' => '+243850000009', 'expires_at' => now()->addHour(),
        ]);
    }
}
