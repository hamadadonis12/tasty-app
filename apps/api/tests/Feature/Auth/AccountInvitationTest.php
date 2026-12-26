<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Jobs\SendPasswordReset;
use App\Mail\AccountInvitation;
use App\Mail\PasswordResetLink;
use App\Models\AuditLog;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Row 5, the critical one: an owner created by an administrator could never
 * sign in. The account was given a random password nobody held, and there was
 * no invitation and no reset.
 */
final class AccountInvitationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'kitchen-open-2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Pull the token out of the link in the email that was sent. */
    private function tokenFrom(string $link): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        return $query['token'];
    }

    private function createOwner(): array
    {
        $restaurant = Restaurant::factory()->create();
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->postJson('/api/v1/admin/owners', [
            'name' => 'Didier Kabasele',
            'email' => 'Didier@BurgerLab.test',
            'restaurant_id' => $restaurant->public_id,
        ])->assertCreated()->assertJsonPath('data.invitation_sent', true);

        $link = null;
        Mail::assertQueued(AccountInvitation::class, function (AccountInvitation $mail) use (&$link): bool {
            $link = $mail->link;

            return $mail->hasTo('didier@burgerlab.test');
        });

        $this->app['auth']->forgetGuards();

        return [$link, $response];
    }

    #[Test]
    public function an_invited_owner_can_set_a_password_and_sign_in(): void
    {
        [$link] = $this->createOwner();

        // The link points at the owner portal's page, not at the API.
        $this->assertStringStartsWith(config('services.portals.owner_url').'/set-password?', $link);

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'didier@burgerlab.test',
            'token' => $this->tokenFrom($link),
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertOk();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'didier@burgerlab.test',
            'password' => self::PASSWORD,
            'device_name' => 'portal',
        ])->assertOk()->assertJsonPath('data.user.role', 'restaurant_owner');
    }

    #[Test]
    public function an_invitation_works_once(): void
    {
        [$link] = $this->createOwner();

        $payload = [
            'email' => 'didier@burgerlab.test',
            'token' => $this->tokenFrom($link),
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];

        $this->postJson('/api/v1/auth/password/reset', $payload)->assertOk();
        $this->postJson('/api/v1/auth/password/reset', $payload)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    #[Test]
    public function an_invitation_lasts_three_days_and_no_longer(): void
    {
        [$link] = $this->createOwner();

        Carbon::setTestNow(now()->addDays(2));
        $this->assertTrue(Password::broker('invites')
            ->tokenExists(User::where('email', 'didier@burgerlab.test')->sole(), $this->tokenFrom($link)));

        Carbon::setTestNow(now()->addDays(2));

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'didier@burgerlab.test',
            'token' => $this->tokenFrom($link),
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertStatus(422);
    }

    #[Test]
    public function an_owner_inviting_staff_sends_them_an_invitation(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id]);

        $this->actingAs($owner)->postJson("/api/v1/owner/restaurants/{$restaurant->public_id}/staff", [
            'name' => 'Grace Ilunga', 'email' => 'grace@burgerlab.test', 'role' => 'staff',
        ])->assertCreated()->assertJsonPath('data.invitation_sent', true);

        Mail::assertQueued(AccountInvitation::class, fn ($mail) => $mail->hasTo('grace@burgerlab.test')
            && $mail->invitedBy === $owner->name);
    }

    #[Test]
    public function an_owner_resends_a_staff_invitation_until_they_sign_in(): void
    {
        $restaurant = Restaurant::factory()->create();
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id]);
        $base = "/api/v1/owner/restaurants/{$restaurant->public_id}/staff";

        $id = $this->actingAs($owner)->postJson($base, [
            'name' => 'Grace Ilunga', 'email' => 'grace@burgerlab.test', 'role' => 'staff',
        ])->assertCreated()->json('data.id');

        $this->getJson($base)->assertOk()
            ->assertJsonPath('data.1.signed_in', false)
            ->assertJsonPath('data.1.last_active_at', null);

        $this->postJson("{$base}/{$id}/resend-invitation")->assertOk()->assertJsonPath('data.invitation_sent', true);
        Mail::assertQueued(AccountInvitation::class, 2);
        $this->assertTrue(AuditLog::where('action', 'restaurant.staff.invitation_resent')->exists());

        // The owner's own invitation is TastyLife's to resend.
        $this->postJson("{$base}/{$owner->public_id}/resend-invitation")->assertForbidden();

        // Once they have signed in there is nothing to resend.
        User::where('public_id', $id)->update(['last_login_at' => now()]);
        $this->getJson($base)->assertJsonPath('data.1.signed_in', true);
        $this->postJson("{$base}/{$id}/resend-invitation")->assertUnprocessable();
    }

    #[Test]
    public function forgot_password_answers_the_same_whether_or_not_the_account_exists(): void
    {
        User::factory()->owner()->create(['email' => 'real@burgerlab.test']);

        $known = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'real@burgerlab.test']);
        $unknown = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@burgerlab.test']);

        $known->assertStatus(202);
        $unknown->assertStatus(202);
        $this->assertSame($known->json('data'), $unknown->json('data'));

        Mail::assertSent(PasswordResetLink::class, 1);
    }

    #[Test]
    public function forgot_password_answers_before_looking_anything_up(): void
    {
        // Audit NF-013: the lookup and the email happen in the background, so
        // a real address cannot be told apart by how long the answer takes.
        Queue::fake();
        User::factory()->owner()->create(['email' => 'real@burgerlab.test']);

        foreach (['real@burgerlab.test', 'nobody@burgerlab.test'] as $email) {
            $this->postJson('/api/v1/auth/password/forgot', ['email' => $email])->assertStatus(202);
        }

        Queue::assertPushed(SendPasswordReset::class, 2);
        Mail::assertNothingSent();
    }

    #[Test]
    public function a_reset_signs_out_every_existing_session(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);
        $stolen = $owner->createToken('somebody-elses-laptop')->plainTextToken;

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'owner@burgerlab.test'])->assertStatus(202);

        $link = null;
        Mail::assertSent(PasswordResetLink::class, function ($mail) use (&$link): bool {
            $link = $mail->link;

            return true;
        });

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'owner@burgerlab.test',
            'token' => $this->tokenFrom($link),
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertOk();

        $this->app['auth']->forgetGuards();

        $this->withToken($stolen)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    #[Test]
    public function a_signed_in_person_changes_their_password_and_other_devices_are_signed_out(): void
    {
        // Staging report, S16.
        $owner = User::factory()->owner()->create(['email' => 'owner@burgerlab.test', 'password' => 'Old-password-2026!']);
        $here = $owner->createToken('owner-portal:this-browser')->plainTextToken;
        $other = $owner->createToken('owner-portal:other-laptop')->plainTextToken;

        // The current password must be right.
        $this->withToken($here)->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertStatus(422)->assertJsonPath('error.details.current_password.0', 'That is not your current password.');

        // The same password again is not a change.
        $this->withToken($here)->putJson('/api/v1/auth/password', [
            'current_password' => 'Old-password-2026!', 'password' => 'Old-password-2026!', 'password_confirmation' => 'Old-password-2026!',
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['password']]]);

        $this->withToken($here)->putJson('/api/v1/auth/password', [
            'current_password' => 'Old-password-2026!', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertOk()->assertJsonPath('data.signed_out', 1);

        $this->assertTrue(Hash::check(self::PASSWORD, (string) $owner->fresh()?->password));
        $this->assertSame(1, AuditLog::where('action', 'auth.password.changed')->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($here)->getJson('/api/v1/auth/me')->assertOk();
    }

    #[Test]
    public function a_reset_link_expires_within_the_hour(): void
    {
        User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'owner@burgerlab.test']);

        $link = null;
        Mail::assertSent(PasswordResetLink::class, function ($mail) use (&$link): bool {
            $link = $mail->link;

            return true;
        });

        Carbon::setTestNow(now()->addMinutes(61));

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'owner@burgerlab.test',
            'token' => $this->tokenFrom($link),
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertStatus(422);
    }

    #[Test]
    public function customers_have_no_password_to_reset(): void
    {
        $customer = User::factory()->create(['email' => 'shopper@example.test']);
        $customer->assignRole('customer');

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'shopper@example.test'])->assertStatus(202);

        Mail::assertNothingSent();
    }

    #[Test]
    public function a_weak_password_is_refused(): void
    {
        [$link] = $this->createOwner();

        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'didier@burgerlab.test',
            'token' => $this->tokenFrom($link),
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    #[Test]
    public function a_failed_email_is_reported_rather_than_claimed(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP unreachable'));

        $restaurant = Restaurant::factory()->create();

        $this->actingAs(User::factory()->admin()->create())->postJson('/api/v1/admin/owners', [
            'name' => 'Didier', 'email' => 'didier@burgerlab.test', 'restaurant_id' => $restaurant->public_id,
        ])->assertCreated()->assertJsonPath('data.invitation_sent', false);

        // The account still exists: they can use "forgot password" later.
        $this->assertDatabaseHas('users', ['email' => 'didier@burgerlab.test']);
    }

    #[Test]
    public function a_live_server_with_no_mail_service_never_logs_the_link(): void
    {
        // Audit G-5: the "log" mailer wrote the live password link into the
        // log, where anyone reading it could take over the account.
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);

        $restaurant = Restaurant::factory()->create();

        $this->actingAs(User::factory()->admin()->create())->postJson('/api/v1/admin/owners', [
            'name' => 'Didier', 'email' => 'didier@burgerlab.test', 'restaurant_id' => $restaurant->public_id,
        ])->assertCreated()->assertJsonPath('data.invitation_sent', false);

        Mail::assertNothingSent();
        $this->assertDatabaseMissing('account_invitation_tokens', ['email' => 'didier@burgerlab.test']);
    }

    #[Test]
    public function the_email_carries_a_link_that_works_when_clicked(): void
    {
        /*
         * Rendered, not just asserted as sent. Mail::fake() never renders the
         * body, which is how the first version shipped a text email whose link
         * read "&amp;email=" - Blade HTML-escaped a plain-text message, the
         * browser saw a parameter called "amp;email", and every invitation
         * opened onto "this link is incomplete". Ten passing tests missed it;
         * a browser following the real email found it.
         */
        $user = User::factory()->owner()->create(['name' => "Celine D'Souza", 'email' => 'celine@shawarmama.test']);

        $mail = new AccountInvitation($user, 'http://127.0.0.1:3001/set-password?token=abc&email=celine%40shawarmama.test&kind=invite', "Aline O'Neil");
        $body = $mail->render();

        $this->assertStringContainsString('?token=abc&email=celine%40shawarmama.test&kind=invite', $body);
        $this->assertStringNotContainsString('&amp;', $body);
        $this->assertStringContainsString("Celine D'Souza", $body);
        $this->assertStringContainsString("Aline O'Neil", $body);
    }
}
