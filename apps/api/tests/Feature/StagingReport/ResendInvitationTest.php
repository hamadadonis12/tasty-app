<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Domain\Accounts\AdminRole;
use App\Mail\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report, finding 2: there was no way to send an owner's invitation
 * again, so an owner whose email was lost or ran out was stuck.
 */
final class ResendInvitationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'kitchen-open-2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Mail::fake();
        RateLimiter::clear('invitation-resend:*');
    }

    /** @return array{0: User, 1: User, 2: Restaurant} admin, owner, restaurant */
    private function invitedOwner(): array
    {
        $restaurant = Restaurant::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson('/api/v1/admin/owners', [
            'name' => 'Didier Kabasele',
            'email' => 'didier@burgerlab.test',
            'restaurant_id' => $restaurant->public_id,
        ])->assertCreated();

        return [$admin, User::where('email', 'didier@burgerlab.test')->sole(), $restaurant];
    }

    private function token(AccountInvitation $mail): string
    {
        parse_str((string) parse_url($mail->link, PHP_URL_QUERY), $query);

        return (string) $query['token'];
    }

    #[Test]
    public function the_invitation_is_sent_again_with_a_new_link_and_the_old_one_stops_working(): void
    {
        [$admin, $owner, $restaurant] = $this->invitedOwner();

        // The restaurant page lists the owner as still waiting on it.
        $this->actingAs($admin)->getJson('/api/v1/admin/restaurants/'.$restaurant->public_id)->assertOk()
            ->assertJsonPath('data.members.0.user_id', $owner->public_id)
            ->assertJsonPath('data.members.0.has_signed_in', false)
            ->assertJsonPath('data.members.0.invitation_expired', false);

        $this->actingAs($admin)->postJson('/api/v1/admin/accounts/'.$owner->public_id.'/resend-invitation')
            ->assertOk()->assertJsonPath('data.invitation_sent', true);

        $mails = Mail::queued(AccountInvitation::class);
        $this->assertCount(2, $mails);
        [$first, $second] = [$this->token($mails[0]), $this->token($mails[1])];
        $this->assertNotSame($first, $second);

        $this->app['auth']->forgetGuards();

        // The first link no longer works...
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'didier@burgerlab.test', 'token' => $first,
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertStatus(422);

        // ...the new one does.
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'didier@burgerlab.test', 'token' => $second,
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertOk();

        $this->assertTrue(AuditLog::where('action', 'auth.invitation.resent')->where('actor_id', $admin->id)->exists());
    }

    #[Test]
    public function it_is_limited_to_three_an_hour_per_person(): void
    {
        [$admin, $owner] = $this->invitedOwner();
        $url = '/api/v1/admin/accounts/'.$owner->public_id.'/resend-invitation';

        foreach (range(1, 3) as $ignored) {
            $this->actingAs($admin)->postJson($url)->assertOk();
        }

        $this->actingAs($admin)->postJson($url)->assertStatus(429)->assertJsonPath('error.code', 'RATE_LIMITED');
    }

    #[Test]
    public function someone_who_has_signed_in_is_pointed_to_forgot_password(): void
    {
        [$admin, $owner] = $this->invitedOwner();
        $owner->forceFill(['last_login_at' => now()])->save();

        $this->actingAs($admin)->postJson('/api/v1/admin/accounts/'.$owner->public_id.'/resend-invitation')
            ->assertStatus(422)->assertJsonPath('error.details.user.0', fn (string $m): bool => str_contains($m, 'Forgot password'));
    }

    #[Test]
    public function only_people_who_manage_owners_can_resend_an_owner_invitation(): void
    {
        [, $owner] = $this->invitedOwner();

        $this->actingAs(User::factory()->adminWith(AdminRole::Marketing)->create())
            ->postJson('/api/v1/admin/accounts/'.$owner->public_id.'/resend-invitation')->assertForbidden();
    }
}
