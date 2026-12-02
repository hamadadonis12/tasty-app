<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Favourite restaurants kept with the account (audit G-103).
 */
final class FavouritesTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
        $this->token = $this->signUp('+243850000011', 'one@example.test');
    }

    private function signUp(string $phone, string $email): string
    {
        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup(['first_name' => 'A', 'last_name' => 'B', 'email' => $email, 'phone' => $phone]);

        return $auth->verifySignup($phone, $begin['code'], 'test', $begin['registration_id'])['token'];
    }

    #[Test]
    public function a_favourite_is_saved_listed_and_removed(): void
    {
        $restaurant = Restaurant::factory()->create();

        $this->withToken($this->token)->putJson("/api/v1/customer/favourites/{$restaurant->public_id}")->assertNoContent();
        // Twice is fine.
        $this->withToken($this->token)->putJson("/api/v1/customer/favourites/{$restaurant->public_id}")->assertNoContent();

        $this->withToken($this->token)->getJson('/api/v1/customer/favourites')
            ->assertOk()->assertJsonPath('data', [$restaurant->public_id]);

        $this->withToken($this->token)->deleteJson("/api/v1/customer/favourites/{$restaurant->public_id}")->assertNoContent();
        $this->withToken($this->token)->getJson('/api/v1/customer/favourites')->assertJsonPath('data', []);
    }

    #[Test]
    public function one_customer_never_sees_anothers_favourites(): void
    {
        $restaurant = Restaurant::factory()->create();
        $this->withToken($this->token)->putJson("/api/v1/customer/favourites/{$restaurant->public_id}")->assertNoContent();

        $other = $this->signUp('+243850000012', 'two@example.test');
        // A fresh request as the other customer, not the cached first one.
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/customer/favourites')->assertJsonPath('data', []);
    }
}
