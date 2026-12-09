<?php

declare(strict_types=1);

namespace Tests\Feature\Partners;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\PartnerApiKey;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The partner API (tracker G-126): apps and keys managed by administrators,
 * keys shown once and stored hashed, every answer limited to the app's
 * restaurants and scopes, and a limit per key.
 */
final class PartnerApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Restaurant $mine;

    private Restaurant $theirs;

    private Order $myOrder;

    private Order $theirOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();

        $this->mine = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->theirs = Restaurant::factory()->create(['name' => 'Pizza Place']);
        $this->myOrder = Order::factory()->create(['branch_id' => Branch::factory()->create(['restaurant_id' => $this->mine->id])->id]);
        $this->theirOrder = Order::factory()->create(['branch_id' => Branch::factory()->create(['restaurant_id' => $this->theirs->id])->id]);
    }

    /** @param  list<string>  $scopes */
    private function partner(array $scopes = ['orders:read', 'menu:read'], bool $platformWide = false): array
    {
        $app = $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/partners', [
                'name' => 'Kitchen POS',
                'scopes' => $scopes,
                'platform_wide' => $platformWide,
                'restaurant_ids' => $platformWide ? [] : [$this->mine->public_id],
            ])->assertCreated()->json('data');
        $this->flushHeaders();

        $key = $this->actingAs($this->admin)->postJson("/api/v1/admin/partners/{$app['id']}/keys", ['name' => 'Production'])
            ->assertCreated()->json('data');

        $this->forgetAuthenticatedUser();

        return [$app, $key];
    }

    private function asPartner(string $key): self
    {
        $this->forgetAuthenticatedUser();

        return $this->withHeader('Authorization', "Bearer {$key}");
    }

    #[Test]
    public function a_key_is_shown_once_stored_hashed_and_reads_only_its_restaurants_orders(): void
    {
        [$app, $key] = $this->partner();

        $this->assertStringStartsWith('tlp_', $key['key']);
        $stored = PartnerApiKey::query()->sole();
        $this->assertSame(hash('sha256', $key['key']), $stored->key_hash);
        $this->assertStringNotContainsString($key['key'], (string) json_encode($stored->getAttributes()));

        // The console never shows it again.
        $listed = $this->actingAs($this->admin)->getJson('/api/v1/admin/partners')->assertOk()->json('data.apps.0.keys.0');
        $this->assertArrayNotHasKey('key', $listed);
        $this->assertSame($key['last_four'], $listed['last_four']);

        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->myOrder->public_id)
            ->assertJsonPath('data.0.restaurant_id', $this->mine->public_id)
            ->assertJsonMissingPath('data.0.customer');

        $this->asPartner($key['key'])->getJson("/api/v1/partner/orders/{$this->myOrder->public_id}")->assertOk();
        // Another restaurant's order is indistinguishable from one that does not exist.
        $this->asPartner($key['key'])->getJson("/api/v1/partner/orders/{$this->theirOrder->public_id}")->assertNotFound();

        // Also by the other header.
        $this->forgetAuthenticatedUser();
        $this->withHeader('X-Api-Key', $key['key'])->getJson('/api/v1/partner/orders')->assertOk();

        $this->assertTrue(AuditLog::query()->where('action', 'partner.key.issued')->exists());
        $this->assertStringNotContainsString($key['key'], (string) json_encode(AuditLog::query()->get()->toArray()));
    }

    #[Test]
    public function no_key_a_wrong_key_and_a_revoked_key_are_refused(): void
    {
        [$app, $key] = $this->partner();

        $this->getJson('/api/v1/partner/orders')->assertUnauthorized()->assertJsonPath('error.code', 'UNAUTHENTICATED');
        // One character changed (never to the one already there, or it is the right key).
        $wrong = substr($key['key'], 0, -1).(str_ends_with($key['key'], 'x') ? 'y' : 'x');
        $this->asPartner($wrong)->getJson('/api/v1/partner/orders')->assertUnauthorized();
        $this->asPartner('tlp_nonsense')->getJson('/api/v1/partner/orders')->assertUnauthorized();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/partners/{$app['id']}/keys/{$key['id']}/revoke")
            ->assertOk()->assertJsonPath('data.active', false);

        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertUnauthorized();
    }

    #[Test]
    public function a_switched_off_app_and_a_missing_scope_are_refused(): void
    {
        [$app, $key] = $this->partner(['orders:read']);

        $this->asPartner($key['key'])->getJson('/api/v1/partner/restaurants')->assertForbidden();

        $this->actingAs($this->admin)->patchJson("/api/v1/admin/partners/{$app['id']}", ['active' => false])->assertOk();
        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertUnauthorized();
    }

    #[Test]
    public function rotating_a_key_gives_a_new_one_and_stops_the_old(): void
    {
        [$app, $key] = $this->partner();

        $new = $this->actingAs($this->admin)->postJson("/api/v1/admin/partners/{$app['id']}/keys/{$key['id']}/rotate")
            ->assertCreated()->json('data');

        $this->assertNotSame($key['key'], $new['key']);
        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertUnauthorized();
        $this->asPartner($new['key'])->getJson('/api/v1/partner/orders')->assertOk();

        // With a grace period the old one keeps working for a while.
        $newer = $this->actingAs($this->admin)->postJson("/api/v1/admin/partners/{$app['id']}/keys/{$new['id']}/rotate", ['grace_hours' => 24])
            ->assertCreated()->json('data');
        $this->asPartner($new['key'])->getJson('/api/v1/partner/orders')->assertOk();
        $this->asPartner($newer['key'])->getJson('/api/v1/partner/orders')->assertOk();
    }

    #[Test]
    public function rotating_a_key_that_already_expired_does_not_bring_it_back(): void
    {
        // Review of PR #48: a grace period only ever shortens the old key's life.
        [$app, $key] = $this->partner();
        PartnerApiKey::query()->where('public_id', $key['id'])->update(['expires_at' => now()->subMonth()]);

        $new = $this->actingAs($this->admin)->postJson("/api/v1/admin/partners/{$app['id']}/keys/{$key['id']}/rotate", ['grace_hours' => 24])
            ->assertCreated()->json('data');

        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertUnauthorized();
        $this->asPartner($new['key'])->getJson('/api/v1/partner/orders')->assertOk();
        $this->assertTrue(PartnerApiKey::query()->where('public_id', $key['id'])->sole()->expires_at->isPast());
    }

    #[Test]
    public function a_retried_key_request_makes_one_key_and_never_stores_it(): void
    {
        // Review of PR #48: partner POSTs are idempotent like the other admin
        // writes, and the key shown once is not kept for the replay.
        [$app] = $this->partner();
        $retry = (string) Str::uuid();

        $first = $this->actingAs($this->admin)->withHeader('Idempotency-Key', $retry)
            ->postJson("/api/v1/admin/partners/{$app['id']}/keys", ['name' => 'Till'])->assertCreated()->json('data');
        $this->flushHeaders();
        $again = $this->actingAs($this->admin)->withHeader('Idempotency-Key', $retry)
            ->postJson("/api/v1/admin/partners/{$app['id']}/keys", ['name' => 'Till'])->assertCreated()->json('data');

        $this->assertSame(1, PartnerApiKey::query()->where('name', 'Till')->count());
        $this->assertSame($first['id'], $again['id']);
        $this->assertArrayNotHasKey('key', $again);
        $this->assertStringNotContainsString($first['key'], (string) json_encode(DB::table('idempotency_keys')->get()));
    }

    #[Test]
    public function an_order_of_a_closed_branch_reads_the_same_in_the_list_and_on_its_own(): void
    {
        // Review of PR #48: the list includes orders of a deleted branch; so does the lookup.
        [, $key] = $this->partner();
        $this->myOrder->branch()->first()?->delete();

        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertOk()->assertJsonPath('data.0.id', $this->myOrder->public_id);
        $this->asPartner($key['key'])->getJson("/api/v1/partner/orders/{$this->myOrder->public_id}")->assertOk();
    }

    #[Test]
    public function a_platform_wide_app_reads_every_restaurant_and_filters_work(): void
    {
        [, $key] = $this->partner(platformWide: true);

        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertOk()->assertJsonCount(2, 'data');
        $this->asPartner($key['key'])->getJson("/api/v1/partner/orders?restaurant_id={$this->theirs->public_id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->theirOrder->public_id);
        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders?per_page=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.per_page', 1);
        $this->asPartner($key['key'])->getJson('/api/v1/partner/restaurants')->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function the_menu_shows_items_prices_and_availability_per_branch(): void
    {
        [, $key] = $this->partner();
        $category = MenuCategory::factory()->create(['restaurant_id' => $this->mine->id, 'name' => 'Burgers']);
        MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => 'Lab Classic', 'price_centimes' => 850000]);

        $this->asPartner($key['key'])->getJson("/api/v1/partner/restaurants/{$this->mine->public_id}/menu")
            ->assertOk()
            ->assertJsonPath('data.restaurant.name', 'Burger Lab')
            ->assertJsonPath('data.categories.0.name', 'Burgers')
            ->assertJsonPath('data.categories.0.items.0.price_centimes', 850000);

        $this->asPartner($key['key'])->getJson("/api/v1/partner/restaurants/{$this->theirs->public_id}/menu")->assertNotFound();
    }

    #[Test]
    public function each_key_has_its_own_limit(): void
    {
        config(['partners.api.per_minute' => 2]);
        [, $key] = $this->partner();

        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertOk();
        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertOk();
        $this->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertStatus(429);
    }

    #[Test]
    public function knowing_a_keys_prefix_does_not_use_up_its_partners_limit(): void
    {
        // NF-161: the limit was counted by the key's public prefix before
        // the key was checked, so anyone who saw the prefix could use it up.
        config(['partners.api.per_minute' => 3, 'partners.api.failed_per_minute' => 4]);
        [, $key] = $this->partner();
        $forged = Str::beforeLast($key['key'], '_').'_'.Str::random(40);
        $from = fn (string $ip): self => $this->withServerVariables(['REMOTE_ADDR' => $ip]);

        foreach (range(1, 4) as $try) {
            $from('203.0.113.9')->asPartner($forged)->getJson('/api/v1/partner/orders')->assertUnauthorized();
        }

        // Refused keys are limited per address: that address is stopped, whatever key it tries.
        $from('203.0.113.9')->asPartner($forged)->getJson('/api/v1/partner/orders')->assertStatus(429);
        $from('203.0.113.9')->asPartner('tlp_zzzzzzzzzzzz_'.Str::random(40))->getJson('/api/v1/partner/orders')->assertStatus(429);

        // The partner still has its whole budget, counted only for its verified key.
        foreach (range(1, 3) as $call) {
            $from('198.51.100.7')->asPartner($key['key'])->getJson('/api/v1/partner/orders')
                ->assertOk()->assertHeader('X-RateLimit-Limit', '3')->assertHeader('X-RateLimit-Remaining', (string) (3 - $call));
        }
        $from('198.51.100.7')->asPartner($key['key'])->getJson('/api/v1/partner/orders')->assertStatus(429);
    }

    #[Test]
    public function only_administrators_with_the_permission_manage_partners_and_choices_are_checked(): void
    {
        $this->actingAs(User::factory()->owner()->create())->getJson('/api/v1/admin/partners')->assertForbidden();
        $this->forgetAuthenticatedUser();

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/partners', ['name' => 'X', 'scopes' => ['orders:write'], 'restaurant_ids' => [$this->mine->public_id]])
            ->assertStatus(422);

        // A partner for no restaurant at all is refused.
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/partners', ['name' => 'X', 'scopes' => ['orders:read']])
            ->assertStatus(422);
    }
}
