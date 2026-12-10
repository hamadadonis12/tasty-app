<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Casts\EncryptedText;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\User;
use App\Support\Security\BlindIndex;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Phone numbers and delivery addresses are encrypted at rest, with a keyed
 * fingerprint for lookups (tracker G-71).
 */
final class ContactEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function phone_numbers_are_ciphertext_in_the_database_and_found_by_their_fingerprint(): void
    {
        $customer = Customer::factory()->create(['phone' => '+243891234567']);
        $user = User::factory()->create(['phone' => '+243811112222']);

        foreach ([['customers', $customer->id, '+243891234567'], ['users', $user->id, '+243811112222']] as [$table, $id, $phone]) {
            $row = DB::table($table)->where('id', $id)->first(['phone', 'phone_hash']);
            $this->assertStringNotContainsString(substr($phone, 4), (string) $row->phone);
            $this->assertTrue(EncryptedText::looksEncrypted((string) $row->phone));
            $this->assertSame(BlindIndex::phone($phone), trim((string) $row->phone_hash));
            $this->assertSame(64, strlen(trim((string) $row->phone_hash)));
        }

        $this->assertSame('+243891234567', $customer->fresh()?->phone);
        $this->assertTrue(Customer::wherePhone('+243891234567')->whereKey($customer->id)->exists());
        $this->assertFalse(Customer::wherePhone('+243891234568')->exists());
        $this->assertSame(0, Customer::where('phone', '+243891234567')->count(), 'a plain comparison never matches');

        // The fingerprint is keyed: not a bare hash of the number.
        $this->assertNotSame(hash('sha256', '+243891234567'), BlindIndex::phone('+243891234567'));
    }

    #[Test]
    public function one_account_per_number_is_still_enforced_by_the_database(): void
    {
        Customer::factory()->create(['phone' => '+243891234567']);

        $this->expectException(QueryException::class);
        Customer::factory()->create(['phone' => '+243891234567']);
    }

    #[Test]
    public function staff_sign_in_by_phone_and_customer_codes_work_with_encrypted_numbers(): void
    {
        $user = User::factory()->owner()->create(['phone' => '+243811112222', 'password' => 'correct-horse-battery']);

        $this->postJson('/api/v1/auth/login', ['identifier' => '0811 112 222', 'password' => 'correct-horse-battery', 'device_name' => 'test'])
            ->assertOk();

        OtpCode::create(['phone' => '+243850000001', 'purpose' => 'login', 'code_hash' => 'x', 'expires_at' => now()->addMinute()]);
        $this->assertTrue(EncryptedText::looksEncrypted((string) DB::table('otp_codes')->value('phone')));
        $this->assertSame(1, OtpCode::wherePhone('+243850000001')->count());
        $this->assertNotNull($user->fresh()?->last_login_at);
    }

    #[Test]
    public function addresses_are_encrypted_and_the_area_and_map_point_stay_readable(): void
    {
        $address = CustomerAddress::factory()->create([
            'address' => '12 avenue des Aviateurs', 'landmark' => 'Behind the blue church',
            'instructions' => 'Ring twice', 'commune' => 'Gombe', 'lat' => -4.3, 'lng' => 15.3,
        ]);

        $raw = DB::table('customer_addresses')->where('id', $address->id)->first();
        foreach (['address', 'landmark', 'instructions'] as $column) {
            $this->assertTrue(EncryptedText::looksEncrypted((string) $raw->{$column}), $column);
        }
        $this->assertSame('Gombe', $raw->commune);
        $this->assertEqualsWithDelta(-4.3, (float) $raw->lat, 0.0001);
        $this->assertSame('12 avenue des Aviateurs', $address->fresh()?->address);

        $order = Order::factory()->create(['address_snapshot' => [
            'address' => '12 avenue des Aviateurs', 'commune' => 'Gombe', 'instructions' => 'Ring twice', 'lat' => -4.3, 'lng' => 15.3,
        ]]);
        $stored = json_decode((string) DB::table('orders')->where('id', $order->id)->value('address_snapshot'), true);
        $this->assertTrue(EncryptedText::looksEncrypted($stored['address']));
        $this->assertTrue(EncryptedText::looksEncrypted($stored['instructions']));
        $this->assertSame('Gombe', $stored['commune']);
        $this->assertSame(-4.3, $stored['lat']);

        $snapshot = $order->fresh()?->address_snapshot;
        $this->assertSame('12 avenue des Aviateurs', $snapshot['address']);
        $this->assertArrayNotHasKey('_enc', $snapshot);
    }

    #[Test]
    public function rows_written_before_encryption_are_read_found_and_then_encrypted_in_batches(): void
    {
        $id = DB::table('customers')->insertGetId([
            'public_id' => (string) Str::uuid(), 'name' => 'Legacy', 'phone' => '+243899000001',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $address = CustomerAddress::factory()->create(['customer_id' => $id]);
        DB::table('customer_addresses')->where('id', $address->id)->update(['address' => 'Old plain street', 'instructions' => null]);
        $order = Order::factory()->create();
        DB::table('orders')->where('id', $order->id)->update(['address_snapshot' => json_encode(['address' => 'Old plain street', 'commune' => 'Lemba'])]);

        // Before the sweep: read as they are, and found by number.
        $this->assertSame('+243899000001', Customer::findOrFail($id)->phone);
        $this->assertTrue(Customer::wherePhone('+243899000001')->exists());
        $this->assertSame('Old plain street', $order->fresh()?->address_snapshot['address']);

        $this->assertSame(1, Artisan::call('privacy:encrypt-contacts', ['--check' => true]));
        $this->assertSame(0, Artisan::call('privacy:encrypt-contacts', ['--batch' => 1]));

        $raw = DB::table('customers')->where('id', $id)->first();
        $this->assertTrue(EncryptedText::looksEncrypted((string) $raw->phone));
        $this->assertSame(BlindIndex::phone('+243899000001'), trim((string) $raw->phone_hash));
        $this->assertTrue(EncryptedText::looksEncrypted((string) DB::table('customer_addresses')->where('id', $address->id)->value('address')));
        $snapshot = json_decode((string) DB::table('orders')->where('id', $order->id)->value('address_snapshot'), true);
        $this->assertTrue(EncryptedText::looksEncrypted($snapshot['address']));
        $this->assertSame('Lemba', $snapshot['commune']);

        // Done: a second run finds nothing and changes nothing.
        $before = DB::table('customers')->where('id', $id)->value('phone');
        $this->assertSame(0, Artisan::call('privacy:encrypt-contacts', ['--check' => true]));
        Artisan::call('privacy:encrypt-contacts');
        $this->assertSame($before, DB::table('customers')->where('id', $id)->value('phone'));
        $this->assertSame('+243899000001', Customer::findOrFail($id)->phone);
    }

    #[Test]
    public function after_a_key_change_rotate_re_encrypts_and_recomputes_every_fingerprint(): void
    {
        $customer = Customer::factory()->create(['phone' => '+243891234567']);
        $address = CustomerAddress::factory()->create(['customer_id' => $customer->id, 'address' => 'Rue 1']);
        $oldAppKey = (string) config('app.key');
        $oldHash = BlindIndex::phone('+243891234567');

        // New keys, the old ones kept readable for the rotation.
        $newAppKey = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
        config([
            'app.key' => $newAppKey,
            'app.previous_keys' => [$oldAppKey],
            'privacy.blind_index_previous_key' => config('privacy.blind_index_key'),
            'privacy.blind_index_key' => 'base64:'.base64_encode(random_bytes(32)),
        ]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');

        // During the rotation: still found and read.
        $this->assertTrue(Customer::wherePhone('+243891234567')->exists());
        $this->assertSame('+243891234567', Customer::findOrFail($customer->id)->phone);

        Artisan::call('privacy:encrypt-contacts', ['--rotate' => true]);

        $raw = DB::table('customers')->where('id', $customer->id)->first();
        $this->assertNotSame($oldHash, trim((string) $raw->phone_hash));
        $this->assertSame(BlindIndex::phone('+243891234567'), trim((string) $raw->phone_hash));
        $currentOnly = new Encrypter(base64_decode(substr($newAppKey, 7)), 'aes-256-cbc');
        $this->assertSame('+243891234567', $currentOnly->decryptString((string) $raw->phone));
        $this->assertSame('Rue 1', $currentOnly->decryptString((string) DB::table('customer_addresses')->where('id', $address->id)->value('address')));

        // The previous keys can go now.
        config(['app.previous_keys' => [], 'privacy.blind_index_previous_key' => null]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        $this->assertSame('+243891234567', Customer::wherePhone('+243891234567')->firstOrFail()->phone);
    }

    #[Test]
    public function production_refuses_to_run_without_its_own_fingerprint_key(): void
    {
        config(['privacy.blind_index_key' => null]);
        $this->app->detectEnvironment(fn () => 'production');

        try {
            $this->expectException(RuntimeException::class);
            BlindIndex::phone('+243891234567');
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    #[Test]
    public function the_decrypt_option_puts_plain_values_back_for_a_rollback(): void
    {
        $customer = Customer::factory()->create(['phone' => '+243891234567']);

        Artisan::call('privacy:encrypt-contacts', ['--decrypt' => true]);

        $this->assertSame('+243891234567', DB::table('customers')->where('id', $customer->id)->value('phone'));
        $this->assertSame('+243891234567', $customer->fresh()?->phone);
    }
}
