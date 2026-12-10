<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Accounts\AdminNetwork;
use App\Domain\Accounts\Permission;
use App\Mail\AdminAccessDecided;
use App\Mail\AdminAccessLink;
use App\Mail\AdminAccessWaiting;
use App\Models\AdminAccessRequest;
use App\Models\AdminNetworkAllowance;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\AdminNetworkSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who may use the admin console, by network address (docs/ops/admin-vpn.md):
 * the check Caddy asks, the same check on the admin API, the console's list
 * of addresses, and "Request access".
 */
final class AdminNetworkAccessTest extends TestCase
{
    use RefreshDatabase;

    private const OFFICE = '203.0.113.5';

    private const VPN = '10.8.0.7';

    private const OUTSIDE = '198.51.100.9';

    private User $admin;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config([
            'admin_network.fixed' => '203.0.113.0/24',
            'admin_network.vpn_range' => '10.8.0.0/24',
            'services.portals.admin_url' => 'https://admin.example.test',
        ]);
        $this->admin = User::factory()->admin()->create(['name' => 'Marie', 'email' => 'marie@tastylife.test']);
        $this->other = User::factory()->admin()->create(['name' => 'Jean', 'email' => 'jean@tastylife.test']);
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    private function fromIp(string $ip): self
    {
        $this->forgetAuthenticatedUser();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function check(string $ip, array $headers = []): TestResponse
    {
        return $this->fromIp($ip)->withHeaders(['Accept' => 'text/html'] + $headers)->get('/api/v1/admin-gate/check');
    }

    private function allow(string $cidr, array $extra = []): AdminNetworkAllowance
    {
        return app(AdminNetwork::class)->record($cidr, 'Test', 'manual', $extra['expires_at'] ?? null, $this->admin);
    }

    // --- The check Caddy asks -------------------------------------------------------

    #[Test]
    public function the_office_the_vpn_and_added_addresses_are_let_in(): void
    {
        $this->check(self::OFFICE)->assertNoContent();
        $this->check(self::VPN)->assertNoContent();

        $this->allow('198.51.100.9/32');
        $this->check(self::OUTSIDE)->assertNoContent();
    }

    #[Test]
    public function anyone_else_sees_the_not_allowed_page_with_request_access(): void
    {
        $page = $this->check(self::OUTSIDE)->assertForbidden();

        $page->assertSee('This address isn’t allowed', false);
        $page->assertSee('Request access');
        $page->assertSee(self::OUTSIDE);
        $page->assertSee('action="/_access/request"', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        $this->fromIp(self::OUTSIDE)->getJson('/api/v1/admin-gate/check')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ADMIN_NETWORK_NOT_ALLOWED');
    }

    #[Test]
    public function the_page_speaks_french_when_the_browser_does(): void
    {
        $this->check(self::OUTSIDE, ['Accept-Language' => 'fr-FR,fr;q=0.9'])
            ->assertForbidden()
            ->assertSee('Cette adresse n’est pas autorisée', false)
            ->assertSee('Demander l’accès', false);
    }

    #[Test]
    public function an_entry_past_its_end_date_stops_at_once_even_from_the_cache(): void
    {
        $this->allow('198.51.100.9/32', ['expires_at' => now()->addHour()]);
        $this->check(self::OUTSIDE)->assertNoContent();

        // The list is cached; the end date travels with it.
        $this->travel(61)->minutes();
        $this->check(self::OUTSIDE)->assertForbidden();
    }

    #[Test]
    public function a_change_in_the_console_applies_to_the_next_check(): void
    {
        $this->check(self::OUTSIDE)->assertForbidden();

        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->postJson('/api/v1/admin/network/allowances', ['cidr' => self::OUTSIDE, 'label' => 'Hotel in Lubumbashi'])
            ->assertCreated();
        $this->check(self::OUTSIDE)->assertNoContent();

        $id = AdminNetworkAllowance::where('cidr', '198.51.100.9/32')->sole()->public_id;
        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/network/allowances/{$id}", ['reason' => 'Back home'])
            ->assertOk();
        $this->check(self::OUTSIDE)->assertForbidden();
    }

    #[Test]
    public function without_fixed_addresses_the_check_is_off(): void
    {
        config(['admin_network.fixed' => '']);

        $this->check(self::OUTSIDE)->assertNoContent();
    }

    #[Test]
    public function the_check_is_hidden_on_the_public_api_address(): void
    {
        config(['app.public_api_host' => 'api.example.test']);

        $this->fromIp(self::OFFICE)->get('http://api.example.test/api/v1/admin-gate/check')->assertNotFound();
        $this->fromIp(self::OFFICE)->post('http://api.example.test/api/v1/admin-gate/request', ['email' => 'x@y.test'])->assertNotFound();
        // As Caddy asks it: by the internal name.
        $this->fromIp(self::OFFICE)->get('http://web:8080/api/v1/admin-gate/check')->assertNoContent();
    }

    // --- Forwarded addresses cannot be made up -------------------------------------

    #[Test]
    public function a_client_cannot_name_its_own_address(): void
    {
        // Nobody is trusted to forward an address: the header is ignored.
        $this->check(self::OUTSIDE, ['X-Forwarded-For' => self::OFFICE])->assertForbidden();
        $this->check(self::OUTSIDE, ['X-Forwarded-For' => self::VPN, 'X-Real-IP' => self::VPN])->assertForbidden();
    }

    #[Test]
    public function behind_caddy_the_address_caddy_saw_is_the_one_checked(): void
    {
        // As on the server: Caddy and the console are on the private network.
        TrustProxies::at(['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);

        // Caddy forwards the visitor's address.
        $this->check('172.18.0.5', ['X-Forwarded-For' => self::OFFICE])->assertNoContent();
        $this->check('172.18.0.5', ['X-Forwarded-For' => self::OUTSIDE])->assertForbidden();

        // A made-up address put in front of the real one by the client counts
        // for nothing: the nearest address not on the private network wins.
        $this->check('172.18.0.5', ['X-Forwarded-For' => self::OFFICE.', '.self::OUTSIDE])->assertForbidden();
        $this->check('172.18.0.5', ['X-Forwarded-For' => self::VPN.', '.self::OUTSIDE])->assertForbidden();

        // From the internet straight to the API, the header is still ignored.
        $this->check(self::OUTSIDE, ['X-Forwarded-For' => self::OFFICE])->assertForbidden();
    }

    // --- The admin API checks again --------------------------------------------------

    #[Test]
    public function the_admin_api_refuses_an_address_that_is_not_allowed(): void
    {
        $this->fromIp(self::OUTSIDE)->actingAs($this->admin)->getJson('/api/v1/admin/network')
            ->assertForbidden()->assertJsonPath('error.code', 'ADMIN_NETWORK_NOT_ALLOWED');
        $this->fromIp(self::OUTSIDE)->actingAs($this->admin)->getJson('/api/v1/admin/audit-logs')
            ->assertForbidden()->assertJsonPath('error.code', 'ADMIN_NETWORK_NOT_ALLOWED');
        $this->fromIp(self::OUTSIDE)->actingAs($this->admin)->getJson('/api/v1/admin/cities')
            ->assertForbidden()->assertJsonPath('error.code', 'ADMIN_NETWORK_NOT_ALLOWED');
        $this->fromIp(self::OUTSIDE)->actingAs($this->admin)->withHeaders(['X-Forwarded-For' => self::OFFICE])
            ->getJson('/api/v1/admin/audit-logs')->assertForbidden();

        $this->fromIp(self::OFFICE)->actingAs($this->admin)->getJson('/api/v1/admin/audit-logs')->assertOk();
        $this->fromIp(self::VPN)->actingAs($this->admin)->getJson('/api/v1/admin/audit-logs')->assertOk();

        TrustProxies::at(['172.16.0.0/12']);
        // The console's server passes the person's address on (G-162).
        $this->fromIp('172.18.0.9')->actingAs($this->admin)->withHeaders(['X-Forwarded-For' => self::OUTSIDE])
            ->getJson('/api/v1/admin/audit-logs')->assertForbidden();
        $this->fromIp('172.18.0.9')->actingAs($this->admin)->withHeaders(['X-Forwarded-For' => self::VPN])
            ->getJson('/api/v1/admin/audit-logs')->assertOk();
    }

    #[Test]
    public function only_the_admin_console_is_limited_by_address(): void
    {
        $owner = User::factory()->owner()->create();

        $this->fromIp(self::OUTSIDE)->actingAs($owner)->getJson('/api/v1/owner/restaurants')->assertOk();
        $this->fromIp(self::OUTSIDE)->getJson('/api/v1/health/live')->assertOk();
    }

    // --- The console's list ----------------------------------------------------------

    #[Test]
    public function an_address_is_added_written_one_way_and_audited(): void
    {
        $response = $this->fromIp(self::OFFICE)->actingAs($this->admin)->postJson('/api/v1/admin/network/allowances', [
            'cidr' => '198.51.100.77/24',
            'label' => 'Branch office',
            'expires_at' => now()->addDays(3)->toIso8601String(),
        ])->assertCreated();

        $response->assertJsonPath('data.cidr', '198.51.100.0/24')
            ->assertJsonPath('data.label', 'Branch office')
            ->assertJsonPath('data.added_by', 'Marie')
            ->assertJsonPath('data.in_force', true);

        $audit = AuditLog::where('action', 'admin_network.allowance_added')->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame('198.51.100.0/24', $audit->after['cidr']);
        $this->assertSame(self::OFFICE, $audit->ip_address);
    }

    #[Test]
    public function an_address_that_is_not_one_or_too_wide_is_refused(): void
    {
        $as = fn () => $this->fromIp(self::OFFICE)->actingAs($this->admin);

        $as()->postJson('/api/v1/admin/network/allowances', ['cidr' => 'not-an-address', 'label' => 'x y'])->assertUnprocessable();
        $as()->postJson('/api/v1/admin/network/allowances', ['cidr' => '0.0.0.0/0', 'label' => 'Everyone'])
            ->assertUnprocessable()->assertJsonPath('error.details.cidr.0', fn (string $m) => str_contains($m, 'too wide'));
        $as()->postJson('/api/v1/admin/network/allowances', ['cidr' => '2001:db8::/16', 'label' => 'Everyone'])->assertUnprocessable();
        $as()->postJson('/api/v1/admin/network/allowances', ['cidr' => '2001:db8:1::/48', 'label' => 'IPv6 office'])
            ->assertCreated()->assertJsonPath('data.cidr', '2001:db8:1::/48');
        $as()->postJson('/api/v1/admin/network/allowances', ['cidr' => '198.51.100.9', 'label' => 'x', 'expires_at' => now()->subDay()->toIso8601String()])
            ->assertUnprocessable();

        $this->assertSame(1, AdminNetworkAllowance::count());
    }

    #[Test]
    public function only_holders_of_the_network_permission_may_see_or_change_the_list(): void
    {
        // An administrator given other permissions only.
        $dispatcher = User::factory()->create();
        $dispatcher->givePermissionTo(Permission::AdminAuditView->value);
        $entry = $this->allow('198.51.100.0/24');

        $as = fn () => $this->fromIp(self::OFFICE)->actingAs($dispatcher);
        $as()->getJson('/api/v1/admin/network')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $as()->getJson('/api/v1/admin/network/waiting')->assertForbidden();
        $as()->postJson('/api/v1/admin/network/allowances', ['cidr' => '198.51.100.9', 'label' => 'Me'])->assertForbidden();
        $as()->deleteJson("/api/v1/admin/network/allowances/{$entry->public_id}")->assertForbidden();

        $request = $this->waitingRequest($this->other);
        $as()->postJson("/api/v1/admin/network/requests/{$request->public_id}/approve", ['duration' => '24h'])->assertForbidden();
        $as()->postJson("/api/v1/admin/network/requests/{$request->public_id}/deny")->assertForbidden();

        $this->assertNull($entry->fresh()->revoked_at);
        $this->assertSame(AdminAccessRequest::WAITING, $request->fresh()->status);

        $this->fromIp(self::OFFICE)->actingAs($this->admin)->getJson('/api/v1/admin/network')->assertOk()
            ->assertJsonPath('data.your_address', self::OFFICE)
            ->assertJsonPath('data.vpn_range', '10.8.0.0/24')
            ->assertJsonPath('data.fixed_ranges.0', '203.0.113.0/24')
            ->assertJsonPath('data.allowances.0.cidr', '198.51.100.0/24')
            ->assertJsonPath('data.waiting.0.address', self::OUTSIDE);
    }

    #[Test]
    public function removing_an_entry_keeps_it_marked_removed_with_who_and_why(): void
    {
        $entry = $this->allow('198.51.100.0/24');

        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/network/allowances/{$entry->public_id}", ['reason' => 'Office closed'])
            ->assertOk()
            ->assertJsonPath('data.in_force', false)
            ->assertJsonPath('data.revoked_by', 'Marie')
            ->assertJsonPath('data.revoke_reason', 'Office closed');

        $audit = AuditLog::where('action', 'admin_network.allowance_removed')->sole();
        $this->assertSame('Office closed', $audit->reason);
        $this->assertSame('198.51.100.0/24', $audit->before['cidr']);

        // Not twice.
        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/network/allowances/{$entry->public_id}")->assertUnprocessable();
    }

    #[Test]
    public function the_last_entry_for_the_vpn_cannot_be_removed(): void
    {
        $this->seed(AdminNetworkSeeder::class);
        $vpn = AdminNetworkAllowance::where('source', 'vpn')->sole();
        $this->assertSame('10.8.0.0/24', $vpn->cidr);

        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/network/allowances/{$vpn->public_id}")
            ->assertUnprocessable()
            ->assertJsonPath('error.details.allowance.0', fn (string $m) => str_contains($m, 'admin VPN'));
        $this->assertTrue($vpn->fresh()->isInForce());

        // With a second entry that holds the VPN's range, one may go.
        $wider = $this->allow('10.8.0.0/16');
        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/network/allowances/{$vpn->public_id}")->assertOk();
        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/network/allowances/{$wider->public_id}")->assertUnprocessable();
    }

    #[Test]
    public function the_vpn_entry_is_added_once_on_deploy(): void
    {
        $this->seed(AdminNetworkSeeder::class);
        $this->seed(AdminNetworkSeeder::class);

        $this->assertSame(1, AdminNetworkAllowance::where('source', 'vpn')->count());
        $this->assertSame(1, AuditLog::where('action', 'admin_network.allowance_added')->count());
    }

    #[Test]
    public function nobody_removes_the_entry_that_lets_them_in_right_now(): void
    {
        $entry = $this->allow('198.51.100.0/24');

        $this->fromIp(self::OUTSIDE)->actingAs($this->admin)
            ->deleteJson("/api/v1/admin/network/allowances/{$entry->public_id}")
            ->assertUnprocessable()
            ->assertJsonPath('error.details.allowance.0', fn (string $m) => str_contains($m, 'lock you out'));
        $this->assertTrue($entry->fresh()->isInForce());
    }

    // --- Request access --------------------------------------------------------------

    #[Test]
    public function asking_answers_the_same_whether_or_not_the_email_is_an_administrators(): void
    {
        Mail::fake();
        $owner = User::factory()->owner()->create(['email' => 'owner@burgerlab.test']);

        $unknown = $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => 'nobody@example.test'])->assertStatus(202);
        $notAdmin = $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => $owner->email])->assertStatus(202);
        $admin = $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => 'MARIE@tastylife.test'])->assertStatus(202);

        $this->assertSame($unknown->getContent(), $admin->getContent());
        $this->assertSame($notAdmin->getContent(), $admin->getContent());
        $admin->assertSee('If that address belongs to an administrator');

        Mail::assertQueued(AdminAccessLink::class, 1);
        Mail::assertQueued(AdminAccessLink::class, fn (AdminAccessLink $m) => $m->hasTo('marie@tastylife.test')
            && $m->address === self::OUTSIDE
            && str_starts_with($m->link, 'https://admin.example.test/_access/confirm?token='));

        $this->assertSame(2, AuditLog::where('action', 'admin_network.access_request_unmatched')->count());
        $this->assertSame(1, AuditLog::where('action', 'admin_network.access_requested')->count());
        // Only a hash of the link's token is kept.
        $token = $this->tokenFromMail();
        $this->assertSame(hash('sha256', $token), AdminAccessRequest::sole()->token_hash);
    }

    #[Test]
    public function a_suspended_administrator_gets_no_link(): void
    {
        Mail::fake();
        $this->admin->suspend('Left');

        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => 'marie@tastylife.test'])->assertStatus(202);

        Mail::assertNothingQueued();
        $this->assertSame(0, AdminAccessRequest::count());
    }

    #[Test]
    public function asking_is_limited_per_address_and_per_account(): void
    {
        Mail::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => "someone{$i}@example.test"])->assertStatus(202);
        }
        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => 'marie@tastylife.test'])
            ->assertStatus(429)->assertSee('Too many requests');

        // From many addresses, one inbox still gets at most three links an hour.
        foreach (['198.51.100.20', '198.51.100.21', '198.51.100.22', '198.51.100.23', '198.51.100.24'] as $ip) {
            $this->fromIp($ip)->post('/api/v1/admin-gate/request', ['email' => 'jean@tastylife.test'])->assertStatus(202);
        }
        Mail::assertQueued(AdminAccessLink::class, 3);
    }

    #[Test]
    public function an_empty_or_malformed_email_is_asked_for_again(): void
    {
        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => 'not an email'])
            ->assertStatus(422)->assertSee('Enter your email address.');
    }

    #[Test]
    public function the_link_confirms_from_the_same_address_only_and_then_the_deciders_are_told(): void
    {
        Mail::fake();
        $third = User::factory()->admin()->create(['email' => 'paul@tastylife.test']);
        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => 'marie@tastylife.test']);
        $token = $this->tokenFromMail();

        // Opening the link shows a button; nothing happens yet (mail filters open links).
        $this->fromIp(self::OUTSIDE)->get('/api/v1/admin-gate/confirm?token='.$token)->assertOk()
            ->assertSee('Confirm and send')->assertSee('name="token" value="'.$token.'"', false);
        $this->assertSame(AdminAccessRequest::UNCONFIRMED, AdminAccessRequest::sole()->status);
        Mail::assertNotQueued(AdminAccessWaiting::class);

        // From another network: refused.
        $this->fromIp('192.0.2.50')->post('/api/v1/admin-gate/confirm', ['token' => $token])
            ->assertStatus(422)->assertSee('same network you asked from');
        $this->assertSame(1, AuditLog::where('action', 'admin_network.access_confirm_wrong_address')->count());

        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/confirm', ['token' => $token])
            ->assertOk()->assertSee('Your request has been sent');

        $request = AdminAccessRequest::sole();
        $this->assertSame(AdminAccessRequest::WAITING, $request->status);
        $this->assertNull($request->token_hash);
        $this->assertSame(1, AuditLog::where('action', 'admin_network.access_confirmed')->count());

        // Every other administrator who decides is told; not the one asking.
        Mail::assertQueued(AdminAccessWaiting::class, 2);
        Mail::assertQueued(AdminAccessWaiting::class, fn (AdminAccessWaiting $m) => $m->hasTo('jean@tastylife.test') && $m->link === 'https://admin.example.test/network');
        Mail::assertQueued(AdminAccessWaiting::class, fn (AdminAccessWaiting $m) => $m->hasTo($third->email));
        Mail::assertNotQueued(AdminAccessWaiting::class, fn (AdminAccessWaiting $m) => $m->hasTo('marie@tastylife.test'));

        // The console's notice.
        $this->fromIp(self::OFFICE)->actingAs($this->other)->getJson('/api/v1/admin/network/waiting')->assertOk()->assertJsonPath('data.count', 1);

        // The link works once.
        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/confirm', ['token' => $token])->assertStatus(422);
        $this->fromIp(self::OUTSIDE)->get('/api/v1/admin-gate/confirm?token='.$token)->assertStatus(410);
    }

    #[Test]
    public function the_link_stops_after_fifteen_minutes(): void
    {
        Mail::fake();
        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/request', ['email' => 'marie@tastylife.test']);
        $token = $this->tokenFromMail();

        $this->travel(16)->minutes();

        $this->fromIp(self::OUTSIDE)->get('/api/v1/admin-gate/confirm?token='.$token)->assertStatus(410)->assertSee('no longer works');
        $this->fromIp(self::OUTSIDE)->post('/api/v1/admin-gate/confirm', ['token' => $token])->assertStatus(422);
        $this->assertSame(AdminAccessRequest::UNCONFIRMED, AdminAccessRequest::sole()->status);
    }

    #[Test]
    public function approving_lets_that_one_address_in_for_the_time_chosen(): void
    {
        Mail::fake();
        $request = $this->waitingRequest($this->admin);
        $this->check(self::OUTSIDE)->assertForbidden();

        $this->fromIp(self::OFFICE)->actingAs($this->other)
            ->postJson("/api/v1/admin/network/requests/{$request->public_id}/approve", ['duration' => '24h'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decided_by', 'Jean');

        $entry = AdminNetworkAllowance::where('source', 'request')->sole();
        $this->assertSame('198.51.100.9/32', $entry->cidr);
        $this->assertSame($request->id, $entry->access_request_id);
        $this->assertEqualsWithDelta(now()->addHours(24)->getTimestamp(), $entry->expires_at?->getTimestamp(), 5);
        $this->assertStringContainsString('marie@tastylife.test', $entry->label);

        $this->check(self::OUTSIDE)->assertNoContent();
        // Only that address.
        $this->check('198.51.100.10')->assertForbidden();

        $audit = AuditLog::where('action', 'admin_network.access_approved')->sole();
        $this->assertSame($this->other->id, $audit->actor_id);
        $this->assertSame('24h', $audit->after['for']);
        Mail::assertQueued(AdminAccessDecided::class, fn (AdminAccessDecided $m) => $m->hasTo('marie@tastylife.test') && $m->approved && $m->until !== null);

        // After a day it stops, and the clean-up says so.
        $this->travel(25)->hours();
        $this->check(self::OUTSIDE)->assertForbidden();
        $this->artisan('admin-network:expire')->assertSuccessful();
        $this->assertNotNull($entry->fresh()->revoked_at);
        $this->assertSame(1, AuditLog::where('action', 'admin_network.allowance_expired')->count());
    }

    #[Test]
    public function seven_days_and_permanently_are_offered_too(): void
    {
        Mail::fake();
        $week = $this->waitingRequest($this->admin);
        $this->fromIp(self::OFFICE)->actingAs($this->other)
            ->postJson("/api/v1/admin/network/requests/{$week->public_id}/approve", ['duration' => '7d'])->assertOk();
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), AdminNetworkAllowance::latest('id')->first()->expires_at?->getTimestamp(), 5);

        $forGood = $this->waitingRequest($this->admin, '192.0.2.77');
        $this->fromIp(self::OFFICE)->actingAs($this->other)
            ->postJson("/api/v1/admin/network/requests/{$forGood->public_id}/approve", ['duration' => 'permanent'])->assertOk();
        $this->assertNull(AdminNetworkAllowance::where('cidr', '192.0.2.77/32')->sole()->expires_at);

        $other = $this->waitingRequest($this->admin, '192.0.2.78');
        $this->fromIp(self::OFFICE)->actingAs($this->other)
            ->postJson("/api/v1/admin/network/requests/{$other->public_id}/approve", ['duration' => '1y'])->assertUnprocessable();
    }

    #[Test]
    public function denying_lets_nobody_in_and_tells_the_person(): void
    {
        Mail::fake();
        $request = $this->waitingRequest($this->admin);

        $this->fromIp(self::OFFICE)->actingAs($this->other)
            ->postJson("/api/v1/admin/network/requests/{$request->public_id}/deny", ['reason' => 'Use the VPN'])
            ->assertOk()->assertJsonPath('data.status', 'denied');

        $this->assertSame(0, AdminNetworkAllowance::count());
        $this->check(self::OUTSIDE)->assertForbidden();
        $this->assertSame('Use the VPN', AuditLog::where('action', 'admin_network.access_denied')->sole()->reason);
        Mail::assertQueued(AdminAccessDecided::class, fn (AdminAccessDecided $m) => ! $m->approved && $m->reason === 'Use the VPN');

        // Decided once.
        $this->fromIp(self::OFFICE)->actingAs($this->other)
            ->postJson("/api/v1/admin/network/requests/{$request->public_id}/approve", ['duration' => '24h'])->assertUnprocessable();
    }

    #[Test]
    public function nobody_decides_on_their_own_request(): void
    {
        $request = $this->waitingRequest($this->admin);

        $this->fromIp(self::OFFICE)->actingAs($this->admin)
            ->postJson("/api/v1/admin/network/requests/{$request->public_id}/approve", ['duration' => 'permanent'])
            ->assertForbidden();
        $this->assertSame(0, AdminNetworkAllowance::count());
    }

    #[Test]
    public function a_request_nobody_decides_on_within_a_day_expires(): void
    {
        $request = $this->waitingRequest($this->admin);

        $this->travel(25)->hours();
        $this->fromIp(self::OFFICE)->actingAs($this->other)
            ->postJson("/api/v1/admin/network/requests/{$request->public_id}/approve", ['duration' => '24h'])->assertUnprocessable();

        $this->artisan('admin-network:expire')->assertSuccessful();
        $this->assertSame(AdminAccessRequest::EXPIRED, $request->fresh()->status);
    }

    private function waitingRequest(User $user, string $ip = self::OUTSIDE): AdminAccessRequest
    {
        return AdminAccessRequest::create([
            'user_id' => $user->id,
            'ip_address' => $ip,
            'status' => AdminAccessRequest::WAITING,
            'confirmed_at' => now(),
        ]);
    }

    private function tokenFromMail(): string
    {
        $token = null;
        Mail::assertQueued(AdminAccessLink::class, function (AdminAccessLink $m) use (&$token): bool {
            parse_str((string) parse_url($m->link, PHP_URL_QUERY), $query);
            $token = (string) ($query['token'] ?? '');

            return true;
        });

        $this->assertNotEmpty($token);

        return (string) $token;
    }
}
