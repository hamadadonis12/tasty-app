<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Growth\DiscountCodes;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DiscountCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Staging QA R7: nine quick wrong discount codes were never slowed down,
 * which helps someone guess codes. An account now waits after a few.
 */
final class DiscountCodeGuessingTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        DiscountCode::create([
            'code' => 'WELCOME10', 'kind' => 'percent', 'percent_bps' => 1000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function quote(string $code, ?Customer $customer = null): array
    {
        return $this->actingAs($this->customerUser($customer))->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id, 'lat' => self::HOME[0], 'lng' => self::HOME[1],
            'lines' => [['item_id' => $this->dish->public_id, 'quantity' => 1]],
            'discount_code' => $code,
        ])->assertOk()->json('data.discount');
    }

    #[Test]
    public function after_a_few_wrong_codes_the_account_waits_and_is_told_how_long(): void
    {
        for ($i = 1; $i <= DiscountCodes::WRONG_CODE_ATTEMPTS; $i++) {
            $this->assertSame('unknown', $this->quote("GUESS{$i}")['reason']);
        }

        $locked = $this->quote('GUESS99');
        $this->assertFalse($locked['valid']);
        $this->assertSame('too_many_attempts', $locked['reason']);
        $this->assertSame(DiscountCodes::WRONG_CODE_WINDOW_SECONDS, $locked['retry_after']);
        $this->assertSame('Too many wrong codes. Try again in 10 minutes.', $locked['message']);

        // A real code learns nothing either while the account waits.
        $this->assertSame('too_many_attempts', $this->quote('WELCOME10')['reason']);
    }

    #[Test]
    public function the_wait_ends_and_other_accounts_are_not_held_up(): void
    {
        for ($i = 1; $i <= DiscountCodes::WRONG_CODE_ATTEMPTS; $i++) {
            $this->quote("GUESS{$i}");
        }

        $other = Customer::factory()->create();
        CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $other->id]);
        $this->assertTrue($this->quote('WELCOME10', $other)['valid']);

        Carbon::setTestNow(now()->addSeconds(DiscountCodes::WRONG_CODE_WINDOW_SECONDS + 1));
        $this->assertTrue($this->quote('WELCOME10')['valid']);
    }

    #[Test]
    public function a_mistyped_code_or_two_is_not_held_against_anyone(): void
    {
        $this->quote('WELCOM10');
        $this->quote('WELLCOME10');

        $this->assertTrue($this->quote('WELCOME10')['valid']);
    }
}
