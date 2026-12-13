<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Domain\Accounts\Role;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\OrderRating;
use App\Models\ReferralCode;
use App\Models\Restaurant;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging QA Q2: "Download my data" said "Everything TastyLife keeps" but
 * left out the phones signed in, the notifications, and more. Every stored
 * category is now in it.
 */
final class DataExportCompleteTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_export_holds_every_category_kept_about_the_customer(): void
    {
        $this->seedRoles();
        $user = User::factory()->withRole(Role::Customer)->create();
        $customer = Customer::factory()->create(['user_id' => $user->id, 'dietary_preferences' => ['halal'], 'avoid_allergens' => ['milk']]);
        $token = $user->createToken('Pixel 8')->plainTextToken;

        DB::table('user_notifications')->insert([
            'public_id' => (string) Str::uuid(), 'user_id' => $user->id, 'type' => 'order',
            'title_key' => 'Your order is on its way', 'body_key' => 'Your order is on its way', 'created_at' => now(),
        ]);
        DeviceToken::factory()->create(['user_id' => $user->id, 'platform' => 'android', 'token' => 'secret-push-token']);
        SupportCase::factory()->create(['requester_id' => $user->id, 'reference' => 'TL-CASE01', 'topic_code' => 'order_wrong', 'status' => 'open']);
        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        DB::table('customer_favourites')->insert(['customer_id' => $customer->id, 'restaurant_id' => $restaurant->id, 'created_at' => now(), 'updated_at' => now()]);
        OrderRating::factory()->create(['customer_id' => $customer->id, 'restaurant_id' => $restaurant->id, 'restaurant_score' => 5, 'comment' => 'Hot and fast']);
        ReferralCode::factory()->create(['customer_id' => $customer->id, 'code' => 'GRACE7']);

        $response = $this->withToken($token)->getJson('/api/v1/customer/account/export')->assertOk();

        $response
            ->assertJsonPath('data.dietary_preferences.allergens', ['milk'])
            ->assertJsonPath('data.notification_settings.order_updates', true)
            ->assertJsonPath('data.signed_in_devices.0.current', true)
            ->assertJsonPath('data.notifications.0.title', 'Your order is on its way')
            ->assertJsonPath('data.notifications.0.read', false)
            ->assertJsonPath('data.push_devices.0.platform', 'android')
            ->assertJsonPath('data.support_cases.0.reference', 'TL-CASE01')
            ->assertJsonPath('data.favourites', ['Burger Lab'])
            ->assertJsonPath('data.ratings.0.restaurant', 'Burger Lab')
            ->assertJsonPath('data.ratings.0.comment', 'Hot and fast')
            ->assertJsonPath('data.referral.code', 'GRACE7');
        $this->assertArrayHasKey('consents', $response->json('data'));

        // The push token is a key to the phone, not information about the person.
        $this->assertStringNotContainsString('secret-push-token', (string) $response->getContent());
    }

    #[Test]
    public function another_customers_records_are_not_in_it(): void
    {
        $this->seedRoles();
        $user = User::factory()->withRole(Role::Customer)->create();
        Customer::factory()->create(['user_id' => $user->id]);
        $other = User::factory()->withRole(Role::Customer)->create();
        Customer::factory()->create(['user_id' => $other->id]);
        DeviceToken::factory()->create(['user_id' => $other->id]);
        SupportCase::factory()->create(['requester_id' => $other->id]);

        $this->actingAs($user)->getJson('/api/v1/customer/account/export')->assertOk()
            ->assertJsonPath('data.push_devices', [])
            ->assertJsonPath('data.support_cases', [])
            ->assertJsonPath('data.notifications', [])
            ->assertJsonPath('data.ratings', []);
    }
}
