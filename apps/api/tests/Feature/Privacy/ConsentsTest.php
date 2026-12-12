<?php

declare(strict_types=1);

namespace Tests\Feature\Privacy;

use App\Application\Customers\CustomerAuthService;
use App\Application\Privacy\Consents;
use App\Models\Consent;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Consent records (close-out A6).
 */
final class ConsentsTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);

        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup([
            'first_name' => 'Nadia', 'last_name' => 'Mbuyi', 'email' => 'nadia@example.test', 'phone' => '+243850000031',
        ]);
        $result = $auth->verifySignup('+243850000031', $begin['code'], 'customer-app', $begin['registration_id']);
        $this->token = $result['token'];
        $this->customer = User::query()->findOrFail($result['customer']->user_id);
    }

    private function answer(array $consents, string $source = 'settings', string $as = 'customer')
    {
        return $this->withToken($this->token)->putJson("/api/v1/{$as}/privacy/consents", [
            'consents' => $consents, 'source' => $source,
        ]);
    }

    #[Test]
    public function with_no_answer_nothing_is_allowed_and_the_app_knows_to_ask(): void
    {
        $this->withToken($this->token)->getJson('/api/v1/customer/privacy/consents')->assertOk()
            ->assertJsonPath('data.consents.0.purpose', 'analytics')
            ->assertJsonPath('data.consents.0.given', false)
            ->assertJsonPath('data.consents.0.answered', false)
            ->assertJsonPath('data.consents.0.current_version', Consents::VERSIONS['analytics'])
            ->assertJsonCount(count(Consents::BY_SUBJECT['customer']), 'data.consents')
            ->assertJsonPath('data.history', []);

        foreach (Consents::PURPOSES as $purpose) {
            $this->assertFalse(Consents::allows($this->customer, $purpose));
        }
    }

    #[Test]
    public function giving_and_withdrawing_keeps_the_whole_history(): void
    {
        $this->answer([['purpose' => 'analytics', 'given' => true]], 'first_launch')->assertOk()
            ->assertJsonPath('data.consents.0.given', true)
            ->assertJsonPath('data.consents.0.answered', true)
            ->assertJsonPath('data.consents.0.source', 'first_launch');
        $this->assertTrue(Consents::allows($this->customer, 'analytics'));
        $this->assertTrue(Consents::allows($this->customer->id, 'analytics'));

        // The same answer again adds nothing.
        $this->answer([['purpose' => 'analytics', 'given' => true]])->assertOk();
        $this->assertSame(1, Consent::count());

        $this->answer([
            ['purpose' => 'analytics', 'given' => false],
            ['purpose' => 'marketing_push', 'given' => true],
        ])->assertOk()->assertJsonCount(3, 'data.history');

        $this->assertFalse(Consents::allows($this->customer, 'analytics'));
        $this->assertTrue(Consents::allows($this->customer, 'marketing_push'));

        $rows = Consent::where('purpose', 'analytics')->orderBy('id')->get();
        $this->assertSame([true, false], $rows->pluck('given')->all());
        $this->assertSame([false, true], $rows->pluck('is_current')->all());
        $this->assertNotNull($rows[0]->given_at);
        $this->assertNotNull($rows[1]->withdrawn_at);
        $this->assertSame('customer', $rows[1]->subject);
    }

    #[Test]
    public function a_purpose_that_does_not_apply_or_an_unknown_source_is_refused(): void
    {
        // Customers are not asked about background location.
        $this->answer([['purpose' => 'location_background', 'given' => true]])->assertStatus(422);
        $this->answer([['purpose' => 'analytics', 'given' => true]], 'somewhere')->assertStatus(422);
        // A customer cannot use the driver's route.
        $this->answer([['purpose' => 'analytics', 'given' => true]], as: 'driver')->assertForbidden();
        $this->assertSame(0, Consent::count());
    }

    #[Test]
    public function drivers_and_owners_have_their_own_choices(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $this->actingAs($driver->user)->putJson('/api/v1/driver/privacy/consents', [
            'consents' => [['purpose' => 'location_background', 'given' => true]], 'source' => 'settings',
        ])->assertOk()->assertJsonPath('data.consents.1.purpose', 'location_background')->assertJsonPath('data.consents.1.given', true);
        $this->assertTrue(Consents::allows($driver->user, 'location_background'));

        $owner = User::factory()->owner()->create();
        $this->forgetAuthenticatedUser();
        $this->actingAs($owner)->putJson('/api/v1/owner/privacy/consents', [
            'consents' => [['purpose' => 'marketing_email', 'given' => true]], 'source' => 'portal',
        ])->assertOk();
        $this->assertSame('owner', Consent::where('user_id', $owner->id)->value('subject'));
    }

    #[Test]
    public function the_query_scope_filters_a_campaign_audience(): void
    {
        $other = Customer::factory()->create(['user_id' => User::factory()->create()->id]);
        app(Consents::class)->record(User::findOrFail($other->user_id), 'customer', ['marketing_push' => true], 'after_first_order');
        app(Consents::class)->record($this->customer, 'customer', ['marketing_push' => true], 'settings');
        app(Consents::class)->record($this->customer, 'customer', ['marketing_push' => false], 'settings');

        $reachable = Consents::whereAllowed(DB::table('customers'), 'marketing_push', 'customers.user_id')->pluck('user_id')->all();
        $this->assertSame([(int) $other->user_id], array_map('intval', $reachable));

        $eloquent = Consents::whereAllowed(Customer::query(), 'marketing_push')->pluck('id')->all();
        $this->assertSame([$other->id], $eloquent);

        $this->assertSame([(int) $other->user_id], Consents::filter([(int) $other->user_id, $this->customer->id], 'marketing_push'));
        $this->assertSame([(int) $other->user_id], Consent::query()->allowing('marketing_push')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    #[Test]
    public function consents_are_in_the_data_export_and_erased_with_the_account(): void
    {
        $this->answer([['purpose' => 'marketing_sms', 'given' => true]], 'after_first_order')->assertOk();

        $this->withToken($this->token)->getJson('/api/v1/customer/account/export')->assertOk()
            ->assertJsonPath('data.consents.0.purpose', 'marketing_sms')
            ->assertJsonPath('data.consents.0.given', true)
            ->assertJsonPath('data.consents.0.source', 'after_first_order');

        $code = $this->withToken($this->token)->postJson('/api/v1/customer/account/deletion-code')->assertStatus(202)->json('data.code');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token)->deleteJson('/api/v1/customer/account', ['confirm' => true, 'code' => $code])->assertSuccessful();

        $this->assertSame(0, Consent::where('user_id', $this->customer->id)->count());
    }

    #[Test]
    public function the_daily_sweep_erases_records_of_any_deleted_account(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        app(Consents::class)->record($driver->user, 'driver', ['analytics' => true], 'settings');
        app(Consents::class)->record($this->customer, 'customer', ['analytics' => true], 'settings');
        $driver->user->forceFill(['account_deleted_at' => now()])->save();

        $this->artisan('privacy:sweep-consents')->assertSuccessful();

        $this->assertSame(0, Consent::where('user_id', $driver->user_id)->count());
        $this->assertSame(1, Consent::where('user_id', $this->customer->id)->count());
    }

    #[Test]
    public function a_new_wording_asks_again_without_dropping_the_earlier_answer(): void
    {
        DB::table('consents')->insert([
            'user_id' => $this->customer->id, 'subject' => 'customer', 'purpose' => 'personalised_ads', 'version' => '2025-01',
            'given' => true, 'given_at' => now(), 'source' => 'settings', 'is_current' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withToken($this->token)->getJson('/api/v1/customer/privacy/consents')->assertOk()
            ->assertJsonPath('data.consents.4.purpose', 'personalised_ads')
            ->assertJsonPath('data.consents.4.needs_review', true);
        $this->assertTrue(Consents::allows($this->customer, 'personalised_ads'));

        $this->answer([['purpose' => 'personalised_ads', 'given' => true]])->assertOk()
            ->assertJsonPath('data.consents.4.needs_review', false)
            ->assertJsonPath('data.consents.4.version', Consents::VERSIONS['personalised_ads']);
    }
}
