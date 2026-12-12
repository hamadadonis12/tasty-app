<?php

declare(strict_types=1);

namespace Tests\Feature\Devices;

use App\Domain\Accounts\Permission;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every sign-up and sign-in records the phone it came from: its system
 * (iOS, Android or Huawei), model, versions, and push token when it has one.
 */
final class DeviceRecordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
    }

    /** @return array<string, string> */
    private function phone(array $overrides = []): array
    {
        return array_merge([
            'install_id' => 'install-0001-abcd',
            'platform' => 'android',
            'push_token' => 'fcm-token-1',
            'model' => 'Samsung SM-A155F',
            'os_version' => 'Android 14',
            'app_version' => '1.2.0+12',
        ], $overrides);
    }

    private function customerSignup(array $device): TestResponse
    {
        $begin = $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'Grâce', 'last_name' => 'Mutombo',
            'email' => 'grace@example.test', 'phone' => '0850000011',
        ])->assertStatus(201);

        return $this->postJson('/api/v1/customer/auth/signup/verify', [
            'phone' => '+243850000011',
            'code' => $begin->json('data.code'),
            'device_name' => 'customer-app:install-0001-abcd',
            'registration_id' => $begin->json('data.registration_id'),
            'device' => $device,
        ]);
    }

    #[Test]
    public function a_customer_sign_up_records_the_phone_with_its_system_and_token(): void
    {
        $this->customerSignup($this->phone())->assertStatus(201);

        $device = DeviceToken::sole();
        $this->assertSame('customer', $device->getAttribute('app'));
        $this->assertSame('install-0001-abcd', $device->getAttribute('install_id'));
        $this->assertSame('android', $device->getAttribute('platform'));
        $this->assertSame('fcm', $device->getAttribute('push_service'));
        $this->assertSame('fcm-token-1', $device->getAttribute('token'));
        $this->assertSame('Samsung SM-A155F', $device->getAttribute('model'));
        $this->assertSame('Android 14', $device->getAttribute('os_version'));
        $this->assertSame('1.2.0+12', $device->getAttribute('app_version'));
        $this->assertTrue($device->getAttribute('registered_at_signup'));
        $this->assertSame(User::wherePhone('+243850000011')->value('id'), $device->getAttribute('user_id'));
    }

    #[Test]
    public function a_huawei_phone_without_a_token_yet_is_still_recorded(): void
    {
        $this->customerSignup($this->phone(['platform' => 'huawei', 'push_token' => null]))->assertStatus(201);

        $device = DeviceToken::sole();
        $this->assertSame('huawei', $device->getAttribute('platform'));
        $this->assertNull($device->getAttribute('token'));
        $this->assertNull($device->getAttribute('push_service'));
    }

    #[Test]
    public function a_bad_device_block_is_refused_and_an_absent_one_is_fine(): void
    {
        $this->customerSignup($this->phone(['platform' => 'symbian']))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['device.platform']]]);
        $this->assertSame(0, DeviceToken::count());
    }

    #[Test]
    public function a_customer_sign_in_records_the_phone_but_not_as_a_sign_up(): void
    {
        $this->customerSignup($this->phone())->assertStatus(201);

        $code = $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '0850000011'])->json('data.code');
        $this->postJson('/api/v1/customer/auth/login/verify', [
            'phone' => '+243850000011', 'code' => $code, 'device_name' => 'customer-app:install-0002-efgh',
            'device' => $this->phone(['install_id' => 'install-0002-efgh', 'platform' => 'ios', 'push_token' => 'apns-via-fcm']),
        ])->assertOk();

        $second = DeviceToken::where('install_id', 'install-0002-efgh')->sole();
        $this->assertSame('ios', $second->getAttribute('platform'));
        $this->assertFalse($second->getAttribute('registered_at_signup'));
        $this->assertSame(2, DeviceToken::count());
    }

    #[Test]
    public function a_driver_sign_up_and_sign_in_record_the_driver_app_phone(): void
    {
        $begun = $this->postJson('/api/v1/driver/signup', [
            'name' => 'Patrick Mbuyi', 'phone' => '0850000042',
            'password' => 'a-long-password-42', 'password_confirmation' => 'a-long-password-42',
            'vehicle' => ['type' => 'moto'],
        ])->assertStatus(202);

        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => $begun->json('data.code'), 'device_name' => 'driver-app',
            'application_id' => $begun->json('data.application_id'),
            'device' => $this->phone(['install_id' => 'driver-install-1', 'platform' => 'huawei', 'push_token' => 'hms-token-1']),
        ])->assertCreated();

        $device = DeviceToken::sole();
        $this->assertSame('driver', $device->getAttribute('app'));
        $this->assertSame('hms', $device->getAttribute('push_service'));
        $this->assertTrue($device->getAttribute('registered_at_signup'));

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243850000042', 'password' => 'a-long-password-42', 'device_name' => 'driver-app',
            'device' => $this->phone(['install_id' => 'driver-install-1', 'platform' => 'huawei', 'push_token' => 'hms-token-2']),
        ])->assertOk();

        $device->refresh();
        $this->assertSame('hms-token-2', $device->getAttribute('token'));
        $this->assertTrue($device->getAttribute('registered_at_signup'), 'Still the phone it signed up on.');
        $this->assertSame(1, DeviceToken::count());
    }

    #[Test]
    public function staff_signing_in_with_a_device_block_get_no_device_record(): void
    {
        $staff = User::factory()->create(['email' => 'owner@example.test']);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'owner@example.test', 'password' => 'password', 'device_name' => 'portal',
            'device' => $this->phone(),
        ])->assertOk();

        $this->assertSame(0, DeviceToken::where('user_id', $staff->id)->count());
    }

    #[Test]
    public function the_devices_endpoint_registers_and_updates_an_install(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withHeader('Accept-Language', 'fr')
            ->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone(['push_token' => null]))
            ->assertCreated();
        $this->assertNull(DeviceToken::sole()->getAttribute('token'));
        $this->assertSame('fr', DeviceToken::sole()->getAttribute('locale'));

        // The token arrives later, when the person allows notifications.
        $this->actingAs($user)->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone(['push_token' => 'late-token', 'app_version' => '1.2.1+13']))
            ->assertCreated();

        $device = DeviceToken::sole();
        $this->assertSame('late-token', $device->getAttribute('token'));
        $this->assertSame('1.2.1+13', $device->getAttribute('app_version'));
        $this->assertSame('Samsung SM-A155F', $device->getAttribute('model'));
    }

    #[Test]
    public function an_install_signed_into_another_account_starts_afresh(): void
    {
        [$first, $second] = User::factory()->count(2)->create();

        $this->actingAs($first)->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone())->assertCreated();
        $this->actingAs($second)->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone(['push_token' => null, 'model' => null]))->assertCreated();

        $device = DeviceToken::sole();
        $this->assertSame($second->id, $device->getAttribute('user_id'));
        $this->assertNull($device->getAttribute('token'), "The first owner's token does not carry over.");
        $this->assertNull($device->getAttribute('model'));
    }

    #[Test]
    public function a_token_moving_to_another_install_leaves_the_old_one(): void
    {
        [$first, $second] = User::factory()->count(2)->create();

        $this->actingAs($first)->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone(['install_id' => 'old-install-1']))->assertCreated();
        $this->actingAs($second)->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone(['install_id' => 'new-install-2']))->assertCreated();

        $this->assertNull(DeviceToken::where('install_id', 'old-install-1')->value('token'));
        $this->assertSame('fcm-token-1', DeviceToken::where('install_id', 'new-install-2')->value('token'));
    }

    #[Test]
    public function an_account_keeps_at_most_ten_phones_per_app(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 12) as $n) {
            $this->travel(1)->minutes();
            $this->actingAs($user)->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone([
                'install_id' => sprintf('install-%04d', $n), 'push_token' => "t-{$n}",
            ]))->assertCreated();
        }

        $this->assertSame(10, DeviceToken::where('user_id', $user->id)->count());
        $this->assertDatabaseMissing('device_tokens', ['install_id' => 'install-0001']);
        $this->assertDatabaseHas('device_tokens', ['install_id' => 'install-0012']);
    }

    #[Test]
    public function signing_out_stops_notifications_but_keeps_the_phone_on_record(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->postJson('/api/v1/devices', ['app' => 'customer'] + $this->phone())->assertCreated();

        $other = User::factory()->create();
        $this->actingAs($other)->deleteJson('/api/v1/devices', ['install_id' => 'install-0001-abcd'])->assertNoContent();
        $this->assertSame('fcm-token-1', DeviceToken::sole()->getAttribute('token'), 'Nobody can silence another account.');

        $this->actingAs($user)->deleteJson('/api/v1/devices', ['install_id' => 'install-0001-abcd'])->assertNoContent();
        $this->assertNull(DeviceToken::sole()->getAttribute('token'));
        $this->assertSame(1, DeviceToken::count());
    }

    #[Test]
    public function only_a_driver_can_record_a_driver_app_phone(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/devices', ['app' => 'driver'] + $this->phone())
            ->assertForbidden();

        $driver = Driver::factory()->create();
        $this->actingAs($driver->user)->postJson('/api/v1/devices', ['app' => 'driver'] + $this->phone())->assertCreated();
    }

    #[Test]
    public function the_admin_sees_a_drivers_phones_but_never_their_tokens(): void
    {
        // The clock stands still, so the time written and the time read back agree.
        $this->freezeTime();
        $driver = Driver::factory()->create();
        DeviceToken::create([
            'user_id' => $driver->user_id, 'app' => 'driver', 'install_id' => 'driver-phone-1', 'platform' => 'huawei',
            'token' => 'secret-hms-token', 'push_service' => 'hms', 'model' => 'HUAWEI nova 11', 'os_version' => 'Android 12',
            'app_version' => '1.0.0', 'registered_at_signup' => true, 'locale' => 'fr', 'last_seen_at' => now(),
        ]);
        $admin = User::factory()->create();
        $admin->givePermissionTo(Permission::AdminDriverView->value);

        $response = $this->actingAs($admin)->getJson("/api/v1/admin/drivers/{$driver->public_id}")->assertOk();

        $this->assertSame([[
            'platform' => 'huawei',
            'model' => 'HUAWEI nova 11',
            'os_version' => 'Android 12',
            'app_version' => '1.0.0',
            'push' => true,
            'push_service' => 'hms',
            'signed_up_on' => true,
            'last_seen_at' => now()->toIso8601String(),
        ]], $response->json('data.devices'));
        $this->assertStringNotContainsString('secret-hms-token', $response->getContent());
    }
}
