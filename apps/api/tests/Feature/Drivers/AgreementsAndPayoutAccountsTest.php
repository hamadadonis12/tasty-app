<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Domain\Accounts\Permission;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\DriverAgreement;
use App\Models\DriverAgreementAcceptance;
use App\Models\DriverPayoutAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Driver agreements and payout accounts (tracker G-121).
 */
final class AgreementsAndPayoutAccountsTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->driver = Driver::factory()->readyInGombe()->create(['availability' => 'offline']);
        $this->admin = User::factory()->admin()->create();
    }

    private function publish(string $version): DriverAgreement
    {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/drivers/agreements', [
            'version' => $version,
            'title' => 'Conditions des livreurs',
            'body' => 'Le livreur accepte de livrer les commandes avec soin, dans les délais.',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/agreements/{$id}/publish")
            ->assertOk()->assertJsonPath('data.status', 'in_force');

        return DriverAgreement::where('public_id', $id)->sole();
    }

    private function goOnline(): TestResponse
    {
        return $this->actingAs($this->driver->user)->postJson('/api/v1/driver/availability', ['online' => true]);
    }

    // --- Agreements --------------------------------------------------------

    #[Test]
    public function with_no_terms_published_nothing_changes(): void
    {
        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/agreement')
            ->assertOk()->assertJsonPath('data.agreement', null)->assertJsonPath('data.must_accept', false);

        $this->goOnline()->assertOk();
    }

    #[Test]
    public function terms_in_force_must_be_accepted_before_going_online_and_the_acceptance_is_kept(): void
    {
        $this->publish('2026-12');

        $this->goOnline()->assertForbidden()
            ->assertJsonPath('error.details.agreement_required', true)
            ->assertJsonPath('error.details.version', '2026-12');
        $this->assertSame('offline', $this->driver->fresh()->availability);

        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/profile')
            ->assertJsonPath('data.agreement.must_accept', true)
            ->assertJsonPath('data.agreement.version_in_force', '2026-12');
        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/agreement')
            ->assertOk()
            ->assertJsonPath('data.agreement.version', '2026-12')
            ->assertJsonPath('data.agreement.title', 'Conditions des livreurs')
            ->assertJsonPath('data.must_accept', true);

        $this->actingAs($this->driver->user)
            ->withHeaders(['User-Agent' => 'TastyLife Driver/2.4 (Android 14)', 'X-Device-Id' => 'install-77'])
            ->postJson('/api/v1/driver/agreement/accept', ['version' => '2026-12'])
            ->assertOk()->assertJsonPath('data.accepted', true);

        $acceptance = DriverAgreementAcceptance::where('driver_id', $this->driver->id)->sole();
        $this->assertNotNull($acceptance->accepted_at);
        $this->assertSame('127.0.0.1', $acceptance->ip_address);
        $this->assertSame('TastyLife Driver/2.4 (Android 14)', $acceptance->user_agent);
        $this->assertSame('install-77', $acceptance->device_id);
        $this->assertTrue(AuditLog::where('action', 'driver.agreement.accepted')->exists());

        // Accepting twice is harmless.
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/agreement/accept', ['version' => '2026-12'])->assertOk();
        $this->assertSame(1, DriverAgreementAcceptance::count());

        $this->goOnline()->assertOk();
    }

    #[Test]
    public function a_new_version_asks_again_and_a_stale_one_cannot_be_accepted(): void
    {
        $first = $this->publish('v1');
        DriverAgreementAcceptance::factory()->create(['driver_id' => $this->driver->id, 'driver_agreement_id' => $first->id]);
        $this->goOnline()->assertOk();
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/availability', ['online' => false])->assertOk();

        $this->publish('v2');

        $this->goOnline()->assertForbidden()->assertJsonPath('error.details.version', 'v2');
        // A driver still reading v1 does not accept v2 unseen.
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/agreement/accept', ['version' => 'v1'])
            ->assertUnprocessable()->assertJsonPath('error.details.current_version', 'v2');

        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/agreement/accept', ['version' => 'v2'])->assertOk();
        $this->goOnline()->assertOk();
        // Both acceptances are kept.
        $this->assertSame(2, DriverAgreementAcceptance::where('driver_id', $this->driver->id)->count());

        $this->actingAs($this->admin)->getJson("/api/v1/admin/drivers/{$this->driver->public_id}")
            ->assertJsonPath('data.agreement.accepted_version', 'v2')
            ->assertJsonPath('data.agreement.must_accept', false);
        $this->actingAs($this->admin)->getJson('/api/v1/admin/drivers/agreements')
            ->assertOk()->assertJsonPath('meta.version_in_force', 'v2')
            ->assertJsonPath('data.0.version', 'v2')->assertJsonPath('data.0.accepted_count', 1)
            ->assertJsonPath('data.1.status', 'superseded');
    }

    #[Test]
    public function only_an_administrator_with_the_permission_publishes_and_a_version_is_never_reused(): void
    {
        $dispatcher = User::factory()->create();
        $dispatcher->givePermissionTo(Permission::AdminDriverView->value);

        $this->actingAs($dispatcher)->postJson('/api/v1/admin/drivers/agreements', [
            'version' => 'x1', 'title' => 'T', 'body' => str_repeat('Texte des conditions. ', 3),
        ])->assertForbidden();
        $this->actingAs($dispatcher)->getJson('/api/v1/admin/drivers/agreements')->assertOk();

        $agreement = $this->publish('x1');
        $this->actingAs($this->admin)->postJson('/api/v1/admin/drivers/agreements', [
            'version' => 'x1', 'title' => 'T', 'body' => str_repeat('Texte des conditions. ', 3),
        ])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/agreements/{$agreement->public_id}/publish")
            ->assertUnprocessable();
        $this->assertTrue(AuditLog::where('action', 'driver.agreement.published')->exists());
    }

    // --- Payout accounts ---------------------------------------------------

    #[Test]
    public function a_mobile_money_account_is_encrypted_masked_audited_and_the_driver_is_told(): void
    {
        $response = $this->actingAs($this->driver->user)->postJson('/api/v1/driver/payout-account', [
            'method' => 'mobile_money', 'network' => 'mpesa', 'phone' => '0810004521', 'holder_name' => 'Jean Mukendi',
        ])->assertCreated()
            ->assertJsonPath('data.in_use', null)
            ->assertJsonPath('data.waiting.label', 'M-Pesa ••• 4521')
            ->assertJsonPath('data.waiting.state', 'pending')
            ->assertJsonPath('data.hold_hours', 24);
        $this->assertStringNotContainsString('810004521', $response->getContent());

        // Encrypted at rest: the number is nowhere in the row as stored.
        $raw = (array) DB::table('driver_payout_accounts')->where('driver_id', $this->driver->id)->first();
        $this->assertStringNotContainsString('810004521', implode('|', array_map('strval', $raw)));
        $this->assertSame('+243810004521', DriverPayoutAccount::sole()->details['phone']);

        $this->assertTrue(AuditLog::where('action', 'driver.payout_account.submitted')->exists());
        $this->assertTrue(DB::table('user_notifications')->where('user_id', $this->driver->user_id)
            ->where('data->type', 'driver.payout_account_changed')->exists());
    }

    #[Test]
    public function a_change_is_used_only_once_verified_and_24_hours_old_and_the_old_account_stays_until_then(): void
    {
        DriverPayoutAccount::factory()->verified()->create(['driver_id' => $this->driver->id]);

        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/payout-account', [
            'method' => 'bank', 'bank_name' => 'Rawbank', 'account_number' => '0501-2345-6789-01', 'holder_name' => 'Jean Mukendi',
        ])->assertCreated()
            ->assertJsonPath('data.in_use.label', 'M-Pesa ••• 4521')
            ->assertJsonPath('data.waiting.label', 'Rawbank ••• 8901');

        $new = DriverPayoutAccount::where('method', 'bank')->sole();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/payout-accounts/{$new->public_id}/verify")
            ->assertOk()->assertJsonPath('data.state', 'verified_waiting');

        // Verified, but not 24 hours old: the old account is still used.
        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/payout-account')
            ->assertJsonPath('data.in_use.label', 'M-Pesa ••• 4521')
            ->assertJsonPath('data.waiting.state', 'verified_waiting');

        $this->travel(25)->hours();
        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/payout-account')
            ->assertJsonPath('data.in_use.label', 'Rawbank ••• 8901')
            ->assertJsonPath('data.waiting', null);
        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/profile')
            ->assertJsonPath('data.payout_account', 'Rawbank ••• 8901');
        $this->assertTrue(AuditLog::where('action', 'driver.payout_account.verified')->exists());
    }

    #[Test]
    public function the_full_number_needs_the_payout_permission_and_every_look_is_audited(): void
    {
        $account = DriverPayoutAccount::factory()->create(['driver_id' => $this->driver->id]);

        $dispatcher = User::factory()->create();
        $dispatcher->givePermissionTo(Permission::AdminDriverView->value);
        $list = $this->actingAs($dispatcher)->getJson('/api/v1/admin/drivers/payout-accounts')
            ->assertOk()->assertJsonPath('data.0.label', 'M-Pesa ••• 4521');
        $this->assertStringNotContainsString('810004521', $list->getContent());
        $this->actingAs($dispatcher)->getJson("/api/v1/admin/drivers/payout-accounts/{$account->public_id}")->assertForbidden();
        $this->actingAs($dispatcher)->postJson("/api/v1/admin/drivers/payout-accounts/{$account->public_id}/verify")->assertForbidden();

        $this->actingAs($this->admin)->getJson("/api/v1/admin/drivers/payout-accounts/{$account->public_id}")
            ->assertOk()->assertJsonPath('data.details.phone', '+243810004521');
        $this->assertSame(1, AuditLog::where('action', 'driver.payout_account.viewed')->count());
    }

    #[Test]
    public function a_refused_account_is_explained_and_a_second_change_replaces_one_still_waiting(): void
    {
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/payout-account', [
            'method' => 'mobile_money', 'network' => 'orange_money', 'phone' => '0890001111', 'holder_name' => 'Jean',
        ])->assertCreated();
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/payout-account', [
            'method' => 'mobile_money', 'network' => 'airtel_money', 'phone' => '0990002222', 'holder_name' => 'Jean',
        ])->assertCreated()->assertJsonPath('data.waiting.label', 'Airtel Money ••• 2222');
        $this->assertSame('withdrawn', DriverPayoutAccount::where('network', 'orange_money')->sole()->status);

        $waiting = DriverPayoutAccount::where('status', 'pending')->sole();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/payout-accounts/{$waiting->public_id}/reject", ['reason' => 'Name does not match'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/payout-accounts/{$waiting->public_id}/verify")
            ->assertConflict()->assertJsonPath('error.details.hint', 'already_reviewed');

        $this->actingAs($this->driver->user)->getJson('/api/v1/driver/payout-account')
            ->assertJsonPath('data.waiting', null)
            ->assertJsonPath('data.rejected.reason', 'Name does not match');
        $this->actingAs($this->admin)->getJson("/api/v1/admin/drivers/{$this->driver->public_id}/payout-accounts")
            ->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function bad_details_are_refused(): void
    {
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/payout-account', [
            'method' => 'mobile_money', 'network' => 'unknown', 'phone' => '0810004521', 'holder_name' => 'Jean',
        ])->assertUnprocessable();
        $this->actingAs($this->driver->user)->postJson('/api/v1/driver/payout-account', [
            'method' => 'bank', 'bank_name' => 'Rawbank', 'account_number' => '12', 'holder_name' => 'Jean',
        ])->assertUnprocessable();
        $this->assertSame(0, DriverPayoutAccount::count());
    }
}
