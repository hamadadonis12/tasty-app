<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report S20: several customer accounts share one email.
 *
 * Kept allowed on purpose (customers sign in by phone; the email is contact
 * details only, and refusing a taken one told anyone whose it was - review
 * L8). The console warns instead.
 */
final class SharedCustomerEmailTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_customer_page_says_how_many_other_accounts_use_the_email(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $first = Customer::factory()->create(['email' => 'Amani@Example.cd']);
        Customer::factory()->create(['email' => 'amani@example.cd']);
        Customer::factory()->create(['email' => 'AMANI@example.cd ']);
        $alone = Customer::factory()->create(['email' => 'grace@example.cd']);

        $this->actingAs($admin)->getJson("/api/v1/admin/customers/{$first->public_id}")->assertOk()
            ->assertJsonPath('data.email_shared_with', 2);
        $this->actingAs($admin)->getJson("/api/v1/admin/customers/{$alone->public_id}")->assertOk()
            ->assertJsonPath('data.email_shared_with', 0);
    }
}
