<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Domain\Providers\SmsSender;
use App\Models\Driver;
use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A driver who forgot their password gets back in by SMS (audit NF-106). */
final class DriverPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
    }

    #[Test]
    public function a_driver_sets_a_new_password_with_a_code_and_old_sign_ins_end(): void
    {
        $user = User::factory()->create(['phone' => '+243850000099']);
        $user->assignRole('driver');
        Driver::factory()->create(['user_id' => $user->id]);
        $old = $user->createToken('old-phone')->plainTextToken;

        $code = $this->postJson('/api/v1/driver/password/forgot', ['phone' => '0850000099'])
            ->assertStatus(202)->json('data.code');
        $this->assertNotNull($code);

        $this->postJson('/api/v1/driver/password/reset', [
            'phone' => '+243850000099', 'code' => $code,
            'password' => 'new-route-2026', 'password_confirmation' => 'new-route-2026',
        ])->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243850000099', 'password' => 'new-route-2026', 'device_name' => 'driver-app',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($old)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    #[Test]
    public function the_answer_does_not_say_whether_the_number_is_a_driver(): void
    {
        $known = User::factory()->create(['phone' => '+243850000098']);
        $known->assignRole('driver');
        Driver::factory()->create(['user_id' => $known->id]);

        $driver = $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000098'])->assertStatus(202);
        $stranger = $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000097'])->assertStatus(202);

        $this->assertSame($driver->json('data.message'), $stranger->json('data.message'));
        // No code is sent to a number that is not a driver's.
        $this->assertNull($stranger->json('data.code'));
    }

    #[Test]
    public function a_wrong_code_answers_the_same_for_a_driver_and_anyone_else(): void
    {
        // Review L7: a driver's number answered "4 attempts left", any other
        // number "ask for a new code".
        $known = User::factory()->create(['phone' => '+243850000095']);
        $known->assignRole('driver');
        Driver::factory()->create(['user_id' => $known->id]);

        $answers = [];
        foreach (['+243850000095', '+243850000094'] as $phone) {
            $this->postJson('/api/v1/driver/password/forgot', ['phone' => $phone])->assertStatus(202);

            $tries = [];
            foreach (range(1, 5) as $_) {
                $response = $this->postJson('/api/v1/driver/password/reset', [
                    'phone' => $phone, 'code' => '000000x',
                    'password' => 'new-route-2026', 'password_confirmation' => 'new-route-2026',
                ]);
                $tries[] = [$response->status(), $response->json('error.code'), $response->json('error.details'), $response->json('error.message')];
            }
            $answers[$phone] = $tries;
        }

        $this->assertSame($answers['+243850000095'], $answers['+243850000094']);
        $this->assertSame(4, $answers['+243850000094'][0][2]['attempts_remaining']);
    }

    #[Test]
    public function the_stand_in_code_is_never_sent(): void
    {
        $sent = [];
        $this->app->instance(SmsSender::class, new class($sent) implements SmsSender
        {
            /** @param  list<string>  $sent */
            public function __construct(private array &$sent) {}

            public function send(string $e164Phone, string $message): array
            {
                $this->sent[] = $e164Phone;

                return ['delivered' => true, 'simulated' => true, 'provider' => 'test'];
            }

            public function isConfigured(): bool
            {
                return false;
            }

            public function name(): string
            {
                return 'test';
            }
        });

        $known = User::factory()->create(['phone' => '+243850000093']);
        $known->assignRole('driver');
        Driver::factory()->create(['user_id' => $known->id]);

        $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000093'])->assertStatus(202);
        $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000092'])->assertStatus(202);

        $this->assertSame(['+243850000093'], $sent);
        $this->assertSame(2, OtpCode::count());
    }

    #[Test]
    public function asking_again_straight_away_does_not_say_whether_the_number_is_a_driver(): void
    {
        // RM-49. The resend cooldown answered "please wait" (429) only for a
        // driver's number; any other number got 202 every time.
        $known = User::factory()->create(['phone' => '+243850000096']);
        $known->assignRole('driver');
        Driver::factory()->create(['user_id' => $known->id]);

        $first = $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000096'])->assertStatus(202);
        $this->assertNotNull($first->json('data.code'));

        $again = $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000096'])->assertStatus(202);
        $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000095'])->assertStatus(202);
        $stranger = $this->postJson('/api/v1/driver/password/forgot', ['phone' => '+243850000095'])->assertStatus(202);

        $this->assertSame($stranger->json('data'), $again->json('data'));
        // And no second code went out inside the cooldown.
        $this->assertSame(1, OtpCode::where('phone', '+243850000096')->count());
    }
}
