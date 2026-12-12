<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * "My codes" (plan A2): the discount codes a customer can use now, checked
 * by the same rule as checkout, and the codes an administrator advertises
 * to every customer or gives to one.
 */
final class MyCodesTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function code(string $code, array $overrides = []): DiscountCode
    {
        return DiscountCode::create($overrides + [
            'code' => $code, 'kind' => 'percent', 'percent_bps' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true, 'advertised' => true,
        ]);
    }

    private function myCodes(?string $branch = null, ?Customer $customer = null, string $language = 'en'): TestResponse
    {
        return $this->actingAs($this->customerUser($customer))
            ->withHeader('Accept-Language', $language)
            ->getJson('/api/v1/customer/discount-codes'.($branch === null ? '' : '?branch_id='.$branch));
    }

    /** @return list<string> */
    private function listed(TestResponse $response): array
    {
        return array_column($response->assertOk()->json('data'), 'code');
    }

    private function newCustomer(string $phone): Customer
    {
        $customer = Customer::factory()->create(['phone' => $phone]);
        CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $customer->id]);

        return $customer;
    }

    #[Test]
    public function the_list_holds_the_advertised_codes_still_usable_and_the_codes_given_to_me(): void
    {
        $someoneElse = $this->newCustomer('+243850000020');

        $this->code('LISTED', ['ends_at' => now()->addDays(3), 'min_subtotal_minor' => 1000000]);
        $this->code('NOEND');
        $this->code('FORME', ['advertised' => false, 'customer_id' => $this->customer->id, 'kind' => 'fixed', 'percent_bps' => 0, 'amount_minor' => 500000]);
        // Not shown: not advertised, someone else's, switched off, not started,
        // ended, used up, used by me already, first order when I have ordered.
        $this->code('QUIET', ['advertised' => false]);
        $this->code('THEIRS', ['advertised' => false, 'customer_id' => $someoneElse->id]);
        $this->code('OFF', ['active' => false]);
        $this->code('LATER', ['starts_at' => now()->addHour()]);
        $this->code('ENDED', ['ends_at' => now()->subMinute()]);
        $this->code('GONE', ['max_uses_total' => 2, 'uses_count' => 2]);
        $used = $this->code('USED');
        $order = Order::factory()->create(['customer_id' => $this->customer->id, 'branch_id' => $this->branch->id, 'status' => OrderStatus::Delivered]);
        DiscountRedemption::create(['discount_code_id' => $used->id, 'customer_id' => $this->customer->id, 'order_id' => $order->id,
            'amount_minor' => 1000, 'currency' => 'CDF', 'status' => 'applied']);
        $this->code('FIRST', ['first_order_only' => true]);

        $response = $this->myCodes();

        // Ending soonest first, then the ones with no end.
        $this->assertSame(['LISTED', 'NOEND', 'FORME'], $this->listed($response));
        $response
            ->assertJsonPath('data.0.label', '10% off')
            ->assertJsonPath('data.0.kind', 'percent')
            ->assertJsonPath('data.0.conditions.min_subtotal_minor', 1000000)
            ->assertJsonPath('data.0.conditions.ends_at', now()->addDays(3)->toIso8601String())
            ->assertJsonPath('data.0.conditions.restaurant', null)
            ->assertJsonPath('data.0.for_you', false)
            ->assertJsonPath('data.0.applies_to_bag', null)
            ->assertJsonPath('data.2.label', '5 000 FC off')
            ->assertJsonPath('data.2.for_you', true);

        // Someone else sees neither my code nor the ones I cannot use.
        $this->forgetAuthenticatedUser();
        $this->assertSame(['LISTED', 'NOEND', 'THEIRS', 'USED', 'FIRST'], $this->listed($this->myCodes(customer: $someoneElse)));
    }

    #[Test]
    public function with_the_bags_branch_each_code_says_whether_it_works_there(): void
    {
        $elsewhere = Restaurant::factory()->create(['name' => 'Chez Maman']);
        $this->code('HERE', ['restaurant_id' => $this->restaurant->id]);
        $this->code('THERE', ['restaurant_id' => $elsewhere->id]);
        $this->code('CITY', ['city_id' => City::factory()->create(['name' => 'Lubumbashi'])->id]);
        $this->code('ANY');

        $response = $this->myCodes($this->branch->public_id)->assertOk();
        $rows = collect($response->json('data'))->keyBy('code');

        $this->assertTrue($rows['HERE']['applies_to_bag']);
        $this->assertSame(['id' => $this->restaurant->public_id, 'name' => 'Burger Lab'], $rows['HERE']['conditions']['restaurant']);
        $this->assertTrue($rows['ANY']['applies_to_bag']);
        $this->assertNull($rows['ANY']['bag_reason']);

        $this->assertFalse($rows['THERE']['applies_to_bag']);
        $this->assertSame('wrong_restaurant', $rows['THERE']['bag_reason']);
        $this->assertSame('That discount code is for a different restaurant.', $rows['THERE']['bag_message']);
        $this->assertSame('Chez Maman', $rows['THERE']['conditions']['restaurant']['name']);

        $this->assertFalse($rows['CITY']['applies_to_bag']);
        $this->assertSame('wrong_city', $rows['CITY']['bag_reason']);
        $this->assertSame('Lubumbashi', $rows['CITY']['conditions']['city']);
    }

    #[Test]
    public function every_code_in_the_list_is_one_checkout_takes_and_every_other_one_it_refuses(): void
    {
        // The list and checkout ask the same rule (DiscountCodes::check), so
        // for a basket over every minimum at this restaurant they agree.
        $someoneElse = $this->newCustomer('+243850000021');
        $codes = [
            $this->code('LISTED'),
            $this->code('FORME', ['advertised' => false, 'customer_id' => $this->customer->id]),
            $this->code('HERE', ['restaurant_id' => $this->restaurant->id]),
            $this->code('THEIRS', ['advertised' => false, 'customer_id' => $someoneElse->id]),
            $this->code('OFF', ['active' => false]),
            $this->code('LATER', ['starts_at' => now()->addHour()]),
            $this->code('ENDED', ['ends_at' => now()->subMinute()]),
            $this->code('GONE', ['max_uses_total' => 1, 'uses_count' => 1]),
        ];
        Order::factory()->create(['customer_id' => $this->customer->id, 'branch_id' => $this->branch->id, 'status' => OrderStatus::Delivered]);
        $codes[] = $this->code('FIRST', ['first_order_only' => true]);

        $listed = $this->listed($this->myCodes($this->branch->public_id));
        $body = [
            'branch_id' => $this->branch->public_id, 'lat' => self::HOME[0], 'lng' => self::HOME[1],
            'lines' => [['item_id' => $this->dish->public_id, 'quantity' => 2]],
        ];

        foreach ($codes as $code) {
            $valid = $this->actingAs($this->customerUser())
                ->postJson('/api/v1/customer/cart/validate', $body + ['discount_code' => $code->code])
                ->assertOk()->json('data.discount.valid');

            $this->assertSame(in_array($code->code, $listed, true), $valid, "{$code->code}: the list and checkout disagree.");
        }

        $this->assertSame(['LISTED', 'FORME', 'HERE'], $listed);
    }

    #[Test]
    public function a_code_given_to_one_customer_is_refused_to_everyone_else_at_checkout(): void
    {
        $this->code('FORME', ['advertised' => false, 'customer_id' => $this->customer->id]);
        $someoneElse = $this->newCustomer('+243850000022');
        $body = [
            'branch_id' => $this->branch->public_id, 'lat' => self::HOME[0], 'lng' => self::HOME[1],
            'lines' => [['item_id' => $this->dish->public_id, 'quantity' => 1]],
            'discount_code' => 'forme',
        ];

        $this->actingAs($this->customerUser($someoneElse))->withHeader('Accept-Language', 'en')
            ->postJson('/api/v1/customer/cart/validate', $body)
            ->assertOk()
            ->assertJsonPath('data.discount.valid', false)
            ->assertJsonPath('data.discount.reason', 'other_customer')
            ->assertJsonPath('data.discount.message', 'That discount code belongs to another account.');

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', $body)
            ->assertOk()->assertJsonPath('data.discount.valid', true);
    }

    #[Test]
    public function labels_are_in_the_readers_language_and_dollars_keep_their_cents(): void
    {
        $this->code('PCT', ['percent_bps' => 1250, 'max_discount_minor' => 300000, 'ends_at' => now()->addDay()]);
        $this->code('USD', ['kind' => 'fixed', 'percent_bps' => 0, 'amount_minor' => 250, 'currency' => 'USD']);

        $this->myCodes()->assertOk()
            ->assertJsonPath('data.0.label', '12.5% off, up to 3 000 FC')
            ->assertJsonPath('data.1.label', '2.50 USD off')
            ->assertJsonPath('data.1.currency', 'USD');

        $this->myCodes(language: 'fr')->assertOk()
            ->assertJsonPath('data.0.label', '12.5 % de réduction, jusqu’à 3 000 FC')
            ->assertJsonPath('data.1.label', '2.50 USD de réduction');
    }

    #[Test]
    public function a_guest_has_no_codes_and_the_branch_must_be_an_id(): void
    {
        $this->getJson('/api/v1/customer/discount-codes')->assertUnauthorized();
        $this->myCodes('not-a-branch')->assertStatus(422);
        // An unknown branch is no bag: nothing applies, nothing fails.
        $this->code('ANY');
        $this->myCodes('00000000-0000-0000-0000-000000000000')->assertOk()->assertJsonPath('data.0.applies_to_bag', null);
    }

    #[Test]
    public function administrators_advertise_a_code_and_give_one_to_a_customer(): void
    {
        $created = $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'sorry500', 'kind' => 'fixed', 'amount_minor' => 50000, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1,
            'customer_id' => $this->customer->public_id,
        ], ['Idempotency-Key' => 'g-1'])
            ->assertCreated()
            ->assertJsonPath('data.advertised', false)
            ->assertJsonPath('data.customer.id', $this->customer->public_id);

        $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'RENTREE', 'kind' => 'percent', 'percent_bps' => 1500, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1,
        ], ['Idempotency-Key' => 'g-2'])->assertCreated()->assertJsonPath('data.advertised', false)->assertJsonPath('data.customer', null);

        $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'NOBODY', 'kind' => 'percent', 'percent_bps' => 1500, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1,
            'customer_id' => '00000000-0000-0000-0000-000000000000',
        ], ['Idempotency-Key' => 'g-3'])->assertStatus(422)->assertJsonValidationErrors('customer_id', 'error.details');

        // Not advertised: only the code given to this customer shows.
        $this->forgetAuthenticatedUser();
        $this->assertSame(['SORRY500'], $this->listed($this->myCodes()));

        $rentree = DiscountCode::where('code', 'RENTREE')->firstOrFail();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/discount-codes/{$rentree->public_id}", ['advertised' => true])
            ->assertOk()->assertJsonPath('data.advertised', true);

        $this->forgetAuthenticatedUser();
        $this->assertSame(['SORRY500', 'RENTREE'], $this->listed($this->myCodes()));
        $this->assertSame($created->json('data.id'), DiscountCode::where('code', 'SORRY500')->value('public_id'));
    }

    #[Test]
    public function a_code_is_shown_to_customers_only_while_it_is_advertised(): void
    {
        // Written without the flag, as every code before it was: not advertised.
        $quiet = DiscountCode::create([
            'code' => 'QUIET', 'kind' => 'percent', 'percent_bps' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
        ]);
        $this->assertFalse($quiet->fresh()?->getAttribute('advertised'));
        $this->assertSame([], $this->listed($this->myCodes()));

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/discount-codes/{$quiet->public_id}", ['advertised' => true])
            ->assertOk()->assertJsonPath('data.advertised', true);
        $this->forgetAuthenticatedUser();
        $this->assertSame(['QUIET'], $this->listed($this->myCodes()));

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/discount-codes/{$quiet->public_id}", ['advertised' => false])
            ->assertOk()->assertJsonPath('data.advertised', false);
        $this->forgetAuthenticatedUser();
        $this->assertSame([], $this->listed($this->myCodes()));

        // Each change is on the audit trail, before and after.
        $changes = AuditLog::where('action', 'discount_code.updated')->where('subject_id', $quiet->id)->orderBy('id')->get();
        $this->assertSame([[false, true], [true, false]], $changes->map(fn (AuditLog $log): array => [
            $log->getAttribute('before')['advertised'], $log->getAttribute('after')['advertised'],
        ])->all());
        $this->assertSame($this->admin->id, $changes->first()?->getAttribute('actor_id'));

        // A new code is recorded with its flag too.
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'NOEL', 'kind' => 'percent', 'percent_bps' => 1500, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1, 'advertised' => true,
        ], ['Idempotency-Key' => 'g-4'])->assertCreated()->assertJsonPath('data.advertised', true);
        $this->assertTrue(AuditLog::where('action', 'discount_code.created')->sole()->getAttribute('after')['advertised']);
    }

    #[Test]
    public function a_code_given_to_one_customer_is_never_advertised(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/discount-codes', [
            'code' => 'SORRY500', 'kind' => 'fixed', 'amount_minor' => 50000, 'currency' => 'CDF',
            'starts_at' => now()->toIso8601String(), 'max_uses_per_customer' => 1,
            'customer_id' => $this->customer->public_id, 'advertised' => true,
        ], ['Idempotency-Key' => 'g-5'])->assertStatus(422)->assertJsonValidationErrors('advertised', 'error.details');
        $this->assertFalse(DiscountCode::where('code', 'SORRY500')->exists());

        $mine = $this->code('FORME', ['advertised' => false, 'customer_id' => $this->customer->id]);
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/discount-codes/{$mine->public_id}", ['advertised' => true])
            ->assertStatus(422)->assertJsonValidationErrors('advertised', 'error.details');
        $this->assertFalse($mine->fresh()?->getAttribute('advertised'));

        // The database holds it too, whatever writes the row.
        $this->expectException(QueryException::class);
        $mine->forceFill(['advertised' => true])->save();
    }
}
