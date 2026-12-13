<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Domain\Accounts\AdminRole;
use App\Mail\AccountInvitation;
use App\Models\Restaurant;
use App\Models\SentEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Staging report, finding 1: staging sent no email and nobody could tell.
 * Every email now leaves a row in the "Emails sent" log, and the console is
 * told when the server has no mail service.
 */
final class EmailLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function inviteOwner(User $admin): void
    {
        $this->actingAs($admin)->postJson('/api/v1/admin/owners', [
            'name' => 'Didier Kabasele',
            'email' => 'didier@burgerlab.test',
            'restaurant_id' => Restaurant::factory()->create()->public_id,
        ])->assertCreated();
    }

    #[Test]
    public function an_email_written_to_the_log_only_is_shown_as_not_delivered_with_a_warning(): void
    {
        config(['mail.default' => 'log']);
        $admin = User::factory()->admin()->create();

        $this->inviteOwner($admin);

        $response = $this->actingAs($admin)->getJson('/api/v1/admin/emails')->assertOk()
            ->assertJsonPath('meta.mail.delivers', false)
            ->assertJsonPath('meta.mail.mailer', 'log')
            ->assertJsonPath('data.0.status', 'not_delivered')
            ->assertJsonPath('data.0.kind', 'AccountInvitation')
            ->assertJsonPath('data.0.subject', 'Your TastyLife account is ready')
            // Masked as the console's lists mask an address.
            ->assertJsonPath('data.0.to', 'd•••@burgerlab.test');

        $this->assertNotNull($response->json('meta.mail.warning'));
        $this->assertStringNotContainsString('didier@', (string) json_encode($response->json()));
    }

    #[Test]
    public function an_email_handed_to_a_mail_service_is_shown_as_sent_and_found_by_full_address(): void
    {
        config(['mail.default' => 'array']);
        // "array" keeps mail in memory like "log"; a real service is any other.
        config(['mail.mailers.smtp-test' => ['transport' => 'array']]);
        config(['mail.default' => 'smtp-test']);
        $admin = User::factory()->admin()->create();

        $this->inviteOwner($admin);

        $this->actingAs($admin)->getJson('/api/v1/admin/emails?email=Didier@BurgerLab.test')->assertOk()
            ->assertJsonPath('meta.mail.delivers', true)
            ->assertJsonPath('meta.mail.warning', null)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'sent');

        $this->actingAs($admin)->getJson('/api/v1/admin/emails?email=someone@else.test')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseMissing('sent_emails', ['recipient_masked' => 'didier@burgerlab.test']);
    }

    #[Test]
    public function a_queued_email_that_finally_fails_is_logged_as_failed_with_its_error(): void
    {
        $owner = User::factory()->create(['email' => 'grace@burgerlab.test']);
        $mail = (new AccountInvitation($owner, 'https://example.test/set-password', null))->to('grace@burgerlab.test');

        $mail->failed(new RuntimeException('Connection to the mail server refused for grace@burgerlab.test'));

        $row = SentEmail::query()->sole();
        $this->assertSame('failed', $row->status);
        $this->assertSame('g•••@burgerlab.test', $row->recipient_masked);
        // The address is masked inside the error too.
        $this->assertSame('Connection to the mail server refused for g•••@burgerlab.test', $row->error);
    }

    #[Test]
    public function on_a_live_server_without_a_mail_service_the_invitation_is_logged_as_not_sent(): void
    {
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);
        $admin = User::factory()->admin()->create();

        $this->inviteOwner($admin);

        $this->assertDatabaseHas('sent_emails', ['status' => 'not_sent', 'kind' => 'AccountInvitation']);
    }

    #[Test]
    public function only_people_who_invite_or_audit_see_the_log(): void
    {
        $this->actingAs(User::factory()->adminWith(AdminRole::Marketing)->create())
            ->getJson('/api/v1/admin/emails')->assertForbidden();
        $this->actingAs(User::factory()->adminWith(AdminRole::RestaurantOnboarding)->create())
            ->getJson('/api/v1/admin/emails')->assertOk();
        $this->actingAs(User::factory()->adminWith(AdminRole::Auditor)->create())
            ->getJson('/api/v1/admin/emails')->assertOk();
    }
}
