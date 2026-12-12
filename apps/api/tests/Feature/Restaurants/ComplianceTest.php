<?php

declare(strict_types=1);

namespace Tests\Feature\Restaurants;

use App\Application\Restaurants\RestaurantContracts;
use App\Application\Restaurants\RestaurantKyc;
use App\Application\Settlements\Commission;
use App\Mail\RestaurantComplianceNotice;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\CommissionRule;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RestaurantContract;
use App\Models\RestaurantDocument;
use App\Models\RestaurantPayoutAccount;
use App\Models\RestaurantUser;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Restaurant KYC, contract and payout account (close-out A5).
 */
final class ComplianceTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Mail::fake();
        Storage::fake('documents');

        $this->restaurant = Restaurant::factory()->create(['name' => 'Chez Maman', 'status' => 'pending']);
        $this->owner = User::factory()->owner()->create(['email' => 'maman@chez.test']);
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $this->owner->id]);
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function base(): string
    {
        return "/api/v1/owner/restaurants/{$this->restaurant->public_id}/compliance";
    }

    private function upload(string $type, ?string $expiresOn = null, ?User $as = null): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($as ?? $this->owner)->post($this->base().'/documents', array_filter([
            'type' => $type,
            'file' => UploadedFile::fake()->create("{$type}.pdf", 120, 'application/pdf'),
            'expires_on' => $expiresOn,
            'reference' => $type === 'rccm' ? 'CD/KIN/RCCM/24-B-01234' : null,
        ]), ['Accept' => 'application/json']);
    }

    private function review(string $documentId, string $decision, array $extra = []): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-kyc/documents/{$documentId}/review", ['decision' => $decision] + $extra);
    }

    private function approveAllPapers(): void
    {
        foreach (RestaurantKyc::REQUIRED as $type) {
            $id = $this->upload($type, $type === 'owner_id' ? now()->addYears(3)->toDateString() : null)->assertCreated()->json('data.id');
            $this->review($id, 'approved')->assertOk();
        }
    }

    private function publishContract(string $version, ?Restaurant $for = null, int $commissionBps = 1500): string
    {
        $this->forgetAuthenticatedUser();
        $id = $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/restaurant-kyc/contracts', array_filter([
                'version' => $version,
                'title' => 'Contrat de partenariat TastyLife',
                'body' => 'Le restaurant confie à TastyLife la vente de ses plats en ligne, aux conditions suivantes.',
                'commission_bps' => $commissionBps,
                'payout_terms' => 'Paiement chaque lundi, sur le compte vérifié.',
                'restaurant_id' => $for?->public_id,
            ], fn ($value): bool => $value !== null))->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-kyc/contracts/{$id}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');

        return $id;
    }

    private function accept(string $version): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->owner)->withHeaders(['User-Agent' => 'Firefox/140'])
            ->postJson($this->base().'/contract/accept', ['version' => $version]);
    }

    private function submitPayout(array $input = []): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($this->base().'/payout-account', $input + [
                'method' => 'mobile_money', 'network' => 'orange_money',
                'phone' => '+243 899 000 452', 'holder_name' => 'Chez Maman SARL',
            ]);
    }

    private function show(): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->owner)->getJson($this->base());
    }

    // --- Documents ---------------------------------------------------------

    #[Test]
    public function papers_are_stored_encrypted_and_a_new_upload_replaces_one_waiting(): void
    {
        $first = $this->upload('rccm')->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $firstPath = RestaurantDocument::where('public_id', $first)->sole()->file_path;
        $this->assertNotNull($firstPath);
        $this->assertStringStartsWith("restaurants/{$this->restaurant->public_id}/", $firstPath);
        // Not the plain PDF on disk, and the path itself is not stored in the clear.
        $this->assertStringNotContainsString('%PDF', (string) Storage::disk('documents')->get($firstPath));
        $this->assertStringNotContainsString('restaurants/', (string) DB::table('restaurant_documents')->value('file_path'));

        $this->upload('rccm')->assertCreated();
        $old = RestaurantDocument::where('public_id', $first)->sole();
        $this->assertSame('superseded', $old->status);
        $this->assertNull($old->file_path);
        Storage::disk('documents')->assertMissing($firstPath);

        $this->show()->assertOk()
            ->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.documents.0.type', 'rccm')
            ->assertJsonPath('data.documents.0.state', 'pending')
            ->assertJsonPath('data.documents.0.pending.reference', 'CD/KIN/RCCM/24-B-01234')
            ->assertJsonPath('data.missing', ['documents', 'contract', 'payout_account']);
    }

    #[Test]
    public function only_the_owner_sees_or_sends_papers(): void
    {
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);
        $this->actingAs($staff)->getJson($this->base())->assertForbidden();
        $this->upload('rccm', as: $staff)->assertForbidden();

        // Another restaurant's owner does not even learn it exists.
        $stranger = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => Restaurant::factory()->create()->id, 'user_id' => $stranger->id]);
        $this->forgetAuthenticatedUser();
        $this->actingAs($stranger)->getJson($this->base())->assertNotFound();
    }

    #[Test]
    public function an_administrator_reviews_with_reasons_and_every_opening_is_audited(): void
    {
        $id = $this->upload('nif')->assertCreated()->json('data.id');

        $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurant-kyc/documents')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.restaurant.name', 'Chez Maman');

        $this->actingAs($this->admin)->get("/api/v1/admin/restaurant-kyc/documents/{$id}/file")
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertTrue(AuditLog::where('action', 'restaurant.document_viewed')->exists());

        // A refusal needs a reason, which the owner receives.
        $this->review($id, 'rejected')->assertStatus(422);
        $this->review($id, 'rejected', ['reason' => 'The NIF number is not readable.'])->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.review_note', 'The NIF number is not readable.');
        Mail::assertQueued(RestaurantComplianceNotice::class, fn (RestaurantComplianceNotice $mail): bool => $mail->hasTo('maman@chez.test')
            && $mail->replace['reason'] === 'The NIF number is not readable.');

        $this->show()->assertJsonPath('data.documents.2.type', 'nif')
            ->assertJsonPath('data.documents.2.state', 'rejected')
            ->assertJsonPath('data.documents.2.rejected.review_note', 'The NIF number is not readable.');

        // Deciding twice is refused.
        $this->review($id, 'approved')->assertStatus(409);
    }

    #[Test]
    public function an_identity_document_needs_an_expiry_date_to_be_approved(): void
    {
        $id = $this->upload('owner_id')->assertCreated()->json('data.id');
        $this->review($id, 'approved')->assertStatus(422)->assertJsonPath('error.details.expires_on.0', fn ($m) => is_string($m));
        $this->review($id, 'approved', ['expires_on' => now()->addYear()->toDateString()])->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }

    #[Test]
    public function reviewing_needs_the_restaurant_status_permission(): void
    {
        $id = $this->upload('rccm')->json('data.id');
        $support = User::factory()->create();
        $support->givePermissionTo('admin.support.manage');

        $this->forgetAuthenticatedUser();
        $this->actingAs($support)->getJson('/api/v1/admin/restaurant-kyc/documents')->assertForbidden();
        $this->actingAs($support)->get("/api/v1/admin/restaurant-kyc/documents/{$id}/file")->assertForbidden();
        $this->actingAs($support)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-kyc/documents/{$id}/review", ['decision' => 'approved'])->assertForbidden();
    }

    #[Test]
    public function owners_are_reminded_before_a_paper_expires_once_per_step(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00', 'Africa/Kinshasa'));
        $id = $this->upload('health_permit')->json('data.id');
        $this->review($id, 'approved', ['expires_on' => '2026-12-08'])->assertOk();
        Mail::fake();

        $kyc = app(RestaurantKyc::class);
        $this->assertSame(['reminders' => 1, 'expired' => 0], $kyc->remindExpiring());
        $this->assertSame(['reminders' => 0, 'expired' => 0], $kyc->remindExpiring());
        Mail::assertQueued(RestaurantComplianceNotice::class, fn ($m): bool => $m->replace['days'] === '7');

        Carbon::setTestNow(Carbon::parse('2026-12-07 09:00', 'Africa/Kinshasa'));
        $this->assertSame(['reminders' => 1, 'expired' => 0], $kyc->remindExpiring());

        Carbon::setTestNow(Carbon::parse('2026-12-09 09:00', 'Africa/Kinshasa'));
        $this->assertSame(['reminders' => 0, 'expired' => 1], $kyc->remindExpiring());
        $this->assertSame(['reminders' => 0, 'expired' => 0], $kyc->remindExpiring());

        $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurant-kyc/documents?status=expiring')
            ->assertOk()->assertJsonPath('data.0.id', $id);
    }

    #[Test]
    public function files_are_deleted_on_schedule_after_the_decision(): void
    {
        $refused = $this->upload('rccm')->json('data.id');
        $this->review($refused, 'rejected', ['reason' => 'Blurred'])->assertOk();
        $waiting = $this->upload('nif')->json('data.id');
        $path = RestaurantDocument::where('public_id', $refused)->sole()->file_path;

        $this->travel(31)->days();
        $this->assertSame(['decided' => 1, 'expired' => 0, 'restaurant_ended' => 0], app(RestaurantKyc::class)->prune());

        $doc = RestaurantDocument::where('public_id', $refused)->sole();
        $this->assertNull($doc->file_path);
        $this->assertNotNull($doc->file_removed_at);
        Storage::disk('documents')->assertMissing((string) $path);
        // A paper waiting for a person is never touched.
        $this->assertNotNull(RestaurantDocument::where('public_id', $waiting)->sole()->file_path);
        $this->assertTrue(AuditLog::where('action', 'restaurant.document_file_removed')->exists());

        $this->artisan('restaurants:documents')->assertSuccessful();
    }

    // --- Contract ----------------------------------------------------------

    #[Test]
    public function the_contract_in_force_is_accepted_with_who_when_and_where_and_a_new_version_asks_again(): void
    {
        $this->show()->assertJsonPath('data.contract.in_force', null)->assertJsonPath('data.contract.must_accept', true);
        $this->accept('2026-12')->assertNotFound();

        $this->publishContract('2026-12');
        Mail::assertQueued(RestaurantComplianceNotice::class, fn ($m): bool => $m->replace['version'] === '2026-12');

        $this->show()->assertJsonPath('data.contract.in_force.version', '2026-12')
            ->assertJsonPath('data.contract.in_force.commission_bps', 1500)
            ->assertJsonPath('data.contract.must_accept', true);

        // A stale version is refused: the owner must read the one in force.
        $this->accept('2026-11')->assertStatus(422)->assertJsonPath('error.details.current_version', '2026-12');
        $this->accept('2026-12')->assertOk()->assertJsonPath('data.contract.must_accept', false);
        $this->accept('2026-12')->assertOk();

        $row = DB::table('restaurant_contract_acceptances')->sole();
        $this->assertSame($this->owner->id, (int) $row->accepted_by_user_id);
        $this->assertSame('Firefox/140', $row->user_agent);
        $this->assertNotNull($row->ip_address);

        $this->publishContract('2027-01');
        $this->show()->assertJsonPath('data.contract.must_accept', true)
            ->assertJsonPath('data.contract.last_accepted_version', '2026-12');
    }

    // --- The contract's commission and settlements (close-out) --------------

    private function rule(int $percentBps, string $from, int $fixedMinor = 0): CommissionRule
    {
        return CommissionRule::create([
            'restaurant_id' => $this->restaurant->id, 'percent_bps' => $percentBps, 'fixed_minor' => $fixedMinor,
            'currency' => 'CDF', 'effective_from' => Carbon::parse($from),
        ]);
    }

    private function inForce(): ?CommissionRule
    {
        return app(Commission::class)->ruleAt($this->restaurant->id, now());
    }

    #[Test]
    public function accepting_a_contract_sets_the_commission_rule_settlements_use(): void
    {
        $this->assertNull($this->inForce());
        $this->publishContract('2026-12');
        $this->accept('2026-12')->assertOk();

        $rule = $this->inForce();
        $this->assertNotNull($rule);
        $this->assertSame(1500, $rule->percent_bps);
        $this->assertSame(0, $rule->fixed_minor);
        $this->assertStringContainsString('2026-12', (string) $rule->note);
        $this->assertTrue(AuditLog::where('action', 'commission.rule_added')->exists());
    }

    #[Test]
    public function a_different_rate_is_replaced_from_now_keeping_the_fixed_fee_and_the_past(): void
    {
        $old = $this->rule(1200, '2026-01-01', fixedMinor: 50000);
        $this->publishContract('2026-12', commissionBps: 1800);
        $this->accept('2026-12')->assertOk();

        $rule = $this->inForce();
        $this->assertSame(1800, $rule->percent_bps);
        $this->assertSame(50000, $rule->fixed_minor);
        // Orders placed before keep the rule that applied then.
        $this->assertNotNull($old->fresh()->effective_to);
        $this->assertSame(1200, app(Commission::class)->ruleAt($this->restaurant->id, Carbon::parse('2026-06-01'))->percent_bps);

        // The same rate accepted again (a new version) adds nothing.
        $this->publishContract('2027-01', commissionBps: 1800);
        $this->accept('2027-01')->assertOk();
        $this->assertSame(2, CommissionRule::where('restaurant_id', $this->restaurant->id)->count());
    }

    #[Test]
    public function a_rule_finance_scheduled_for_later_is_left_alone_and_the_difference_is_noted(): void
    {
        $this->rule(1200, '2026-01-01');
        $scheduled = $this->rule(1000, now()->addMonth()->toIso8601String());
        $this->publishContract('2026-12', commissionBps: 1500);
        $this->accept('2026-12')->assertOk();

        $this->assertSame(1200, $this->inForce()->percent_bps);
        $this->assertSame(2, CommissionRule::where('restaurant_id', $this->restaurant->id)->count());
        $note = AuditLog::where('action', 'commission.contract_mismatch')->sole();
        $this->assertSame($scheduled->id, (int) $note->subject_id);
        $this->assertSame(1500, $note->after['contract_percent_bps']);
    }

    #[Test]
    public function a_contract_without_commission_ends_the_rule(): void
    {
        $this->rule(1200, '2026-01-01');
        $this->publishContract('2026-12', commissionBps: 0);
        $this->accept('2026-12')->assertOk();

        $this->assertNull($this->inForce());
    }

    #[Test]
    public function a_negotiated_contract_applies_to_its_restaurant_only(): void
    {
        $this->publishContract('general-1');
        $this->publishContract('chez-maman-1', $this->restaurant);
        $this->show()->assertJsonPath('data.contract.in_force.version', 'chez-maman-1');

        $other = Restaurant::factory()->create();
        $this->assertSame('general-1', app(RestaurantContracts::class)->inForce($other)?->version);
    }

    #[Test]
    public function contracts_need_the_finance_permission(): void
    {
        $ops = User::factory()->create();
        $ops->givePermissionTo('admin.restaurant.status');
        $this->actingAs($ops)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/restaurant-kyc/contracts', [
                'version' => 'x', 'title' => 'x', 'body' => str_repeat('x', 30), 'commission_bps' => 1000, 'payout_terms' => 'weekly',
            ])->assertForbidden();
        $this->assertSame(0, RestaurantContract::count());
    }

    // --- Payout account ----------------------------------------------------

    #[Test]
    public function a_payout_account_is_encrypted_masked_verified_and_held_24_hours(): void
    {
        $this->submitPayout()->assertCreated()
            ->assertJsonPath('data.payout_account.waiting.label', 'Orange Money ••• 0452')
            ->assertJsonPath('data.payout_account.waiting.state', 'pending')
            ->assertJsonPath('data.payout_account.verified', false);
        $this->assertStringNotContainsString('899000452', (string) DB::table('restaurant_payout_accounts')->value('details'));
        $this->assertStringNotContainsString('899000452', $this->show()->getContent());
        // Every owner is told at once.
        Mail::assertQueued(RestaurantComplianceNotice::class, fn ($m): bool => ($m->replace['label'] ?? null) === 'Orange Money ••• 0452');

        $account = RestaurantPayoutAccount::query()->sole();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->getJson("/api/v1/admin/restaurant-kyc/payout-accounts/{$account->public_id}")
            ->assertOk()->assertJsonPath('data.details.phone', '+243899000452');
        $this->assertTrue(AuditLog::where('action', 'restaurant.payout_account.viewed')->exists());

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-kyc/payout-accounts/{$account->public_id}/verify")
            ->assertOk()->assertJsonPath('data.state', 'verified_waiting');

        // Verified is enough to go live; it is used for payouts after 24 hours.
        $this->show()->assertJsonPath('data.payout_account.verified', true)
            ->assertJsonPath('data.payout_account.in_use', null);
        $this->travel(25)->hours();
        $this->show()->assertJsonPath('data.payout_account.in_use.label', 'Orange Money ••• 0452');
    }

    #[Test]
    public function a_refused_account_says_why_and_the_full_number_needs_the_finance_permission(): void
    {
        $this->submitPayout(['method' => 'bank', 'network' => null, 'phone' => null, 'bank_name' => 'Rawbank', 'account_number' => '0501-2345-6789'])
            ->assertCreated()->assertJsonPath('data.payout_account.waiting.label', 'Rawbank ••• 6789');
        $account = RestaurantPayoutAccount::query()->sole();

        $ops = User::factory()->create();
        $ops->givePermissionTo('admin.restaurant.status');
        $this->forgetAuthenticatedUser();
        $this->actingAs($ops)->getJson('/api/v1/admin/restaurant-kyc/payout-accounts')->assertOk()
            ->assertJsonPath('data.0.label', 'Rawbank ••• 6789');
        $this->actingAs($ops)->getJson("/api/v1/admin/restaurant-kyc/payout-accounts/{$account->public_id}")->assertForbidden();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-kyc/payout-accounts/{$account->public_id}/reject", ['reason' => 'Holder name differs from the RCCM'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->show()->assertJsonPath('data.payout_account.rejected.rejection_reason', 'Holder name differs from the RCCM')
            ->assertJsonPath('data.payout_account.waiting', null);
    }

    // --- Going live --------------------------------------------------------

    #[Test]
    public function the_restaurant_goes_live_only_with_papers_contract_and_payout_account(): void
    {
        // The rest of the setup checklist is done.
        $this->restaurant->forceFill(['description' => 'Cuisine congolaise.'])->save();
        $branch = Branch::factory()->create(['restaurant_id' => $this->restaurant->id]);
        BranchHour::factory()->on(1, '08:00:00', '22:00:00')->create(['branch_id' => $branch->id]);
        MenuItem::factory()->create(['menu_category_id' => MenuCategory::factory()->create(['restaurant_id' => $this->restaurant->id])->id]);

        $goLive = function (): TestResponse {
            $this->forgetAuthenticatedUser();

            return $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
                ->postJson("/api/v1/admin/restaurants/{$this->restaurant->public_id}/status", ['status' => 'active']);
        };

        $goLive()->assertStatus(422)->assertJsonPath('error.details.missing', ['compliance']);

        $this->approveAllPapers();
        $this->publishContract('2026-12');
        $this->accept('2026-12')->assertOk();
        $goLive()->assertStatus(422)->assertJsonPath('error.details.missing', ['compliance']);

        $this->submitPayout()->assertCreated();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/restaurant-kyc/payout-accounts/'.RestaurantPayoutAccount::query()->sole()->public_id.'/verify')->assertOk();

        $this->show()->assertJsonPath('data.ready', true)->assertJsonPath('data.missing', []);
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->getJson("/api/v1/admin/restaurant-kyc/restaurants/{$this->restaurant->public_id}")
            ->assertOk()->assertJsonPath('data.ready', true)->assertJsonCount(4, 'data.history');

        $goLive()->assertOk()->assertJsonPath('data.status', 'active');
    }
}
