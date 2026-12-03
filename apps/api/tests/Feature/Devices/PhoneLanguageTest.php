<?php

declare(strict_types=1);

namespace Tests\Feature\Devices;

use App\Domain\Providers\PushGateway;
use App\Jobs\SendPushNotification;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A phone's push notifications are in the language its app is showing now,
 * not the one it registered with (tracker N-10).
 */
final class PhoneLanguageTest extends TestCase
{
    use RefreshDatabase;

    private const INSTALL = '4b1d2c3e-5f60-4a7b-8c9d-0e1f2a3b4c5d';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function phone(User $user, string $app, string $install, string $locale = 'fr'): DeviceToken
    {
        return DeviceToken::create([
            'user_id' => $user->id, 'app' => $app, 'install_id' => $install, 'platform' => 'android',
            'token' => "tok-{$install}", 'push_service' => 'fcm', 'locale' => $locale, 'last_seen_at' => now(),
        ]);
    }

    private function customerSignedIn(): array
    {
        $user = User::factory()->create();
        Customer::factory()->create(['user_id' => $user->id]);
        $token = $user->createToken('customer-app:'.self::INSTALL)->plainTextToken;

        return [$user, $token];
    }

    private function ask(string $url, string $token, ?string $language): void
    {
        $this->forgetAuthenticatedUser();
        $this->withToken($token)
            // A test request otherwise says "en-us" by default, as no phone does.
            ->withHeaders(['Accept-Language' => $language ?? ''])
            ->getJson($url)
            ->assertOk();
    }

    #[Test]
    public function switching_the_app_to_english_switches_its_notifications(): void
    {
        [$user, $token] = $this->customerSignedIn();
        $phone = $this->phone($user, 'customer', self::INSTALL, 'fr');
        $other = $this->phone($user, 'customer', 'another-install-0001', 'fr');

        $this->ask('/api/v1/customer/orders', $token, 'en-GB,en;q=0.9');

        $this->assertSame('en', $phone->fresh()->getAttribute('locale'));
        $this->assertSame('fr', $other->fresh()->getAttribute('locale'), 'Only the phone that asked.');

        // And the notification is rendered in it.
        $sent = [];
        $gateway = new class($sent) implements PushGateway
        {
            public function __construct(public array &$sent) {}

            public function publish(string $key, array $notification): void
            {
                $this->sent[] = $notification;
            }

            public function name(): string
            {
                return 'capture';
            }
        };
        (new SendPushNotification($user->id, 'customer', 'Order cancelled', 'Order :reference was cancelled.', ['reference' => 'TL-1']))->handle($gateway);

        $titles = array_column($sent[0]['deliveries'], 'title', 'device_id');
        $this->assertSame('Order cancelled', $titles[$phone->id]);
        $this->assertSame('Commande annulée', $titles[$other->id]);
    }

    #[Test]
    public function a_request_that_names_no_language_changes_nothing(): void
    {
        [$user, $token] = $this->customerSignedIn();
        $phone = $this->phone($user, 'customer', self::INSTALL, 'ln');

        $this->ask('/api/v1/customer/orders', $token, null);
        $this->ask('/api/v1/customer/orders', $token, 'de-DE');

        $this->assertSame('ln', $phone->fresh()->getAttribute('locale'));
    }

    #[Test]
    public function the_same_language_again_costs_no_write(): void
    {
        [$user, $token] = $this->customerSignedIn();
        $this->phone($user, 'customer', self::INSTALL, 'fr');
        $this->ask('/api/v1/customer/orders', $token, 'ln');

        $writes = 0;
        DB::listen(function ($q) use (&$writes): void {
            if (str_starts_with($q->sql, 'update "device_tokens"')) {
                $writes++;
            }
        });
        $this->ask('/api/v1/customer/orders', $token, 'ln');

        $this->assertSame(0, $writes);
    }

    #[Test]
    public function a_driver_with_one_phone_has_it_followed_and_with_two_neither_is_guessed(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $user = User::query()->findOrFail($driver->user_id);
        $token = $user->createToken('tastylife-driver')->plainTextToken;
        $only = $this->phone($user, 'driver', 'driver-install-0001', 'fr');

        $this->ask('/api/v1/driver/offers', $token, 'en');
        $this->assertSame('en', $only->fresh()->getAttribute('locale'));

        $second = $this->phone($user, 'driver', 'driver-install-0002', 'fr');
        Cache::flush();
        $this->ask('/api/v1/driver/offers', $token, 'ln');

        $this->assertSame('en', $only->fresh()->getAttribute('locale'));
        $this->assertSame('fr', $second->fresh()->getAttribute('locale'));
    }
}
