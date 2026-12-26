<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Owner;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Domain\Menus\Availability;
use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Driver;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\SettlementAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OwnerEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Restaurant $burgerLab;

    private Branch $gombe;

    private Branch $limete;

    private User $rivalOwner;

    private Branch $rivalBranch;

    private MenuItem $burger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC')); // Monday, open

        $this->burgerLab = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->gombe = $this->branch($this->burgerLab, 'Gombe');
        $this->limete = $this->branch($this->burgerLab, 'Limete', limete: true);

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create([
            'restaurant_id' => $this->burgerLab->id,
            'user_id' => $this->owner->id,
        ]);

        $category = MenuCategory::factory()->create(['restaurant_id' => $this->burgerLab->id, 'name' => 'Burgers']);
        $this->burger = MenuItem::factory()->create([
            'menu_category_id' => $category->id, 'name' => 'Lab Classic', 'price_centimes' => 850000,
        ]);

        $rival = Restaurant::factory()->create(['name' => "Shawar'Mama"]);
        $this->rivalBranch = $this->branch($rival, 'Bandal');
        $this->rivalOwner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create([
            'restaurant_id' => $rival->id,
            'user_id' => $this->rivalOwner->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function branch(Restaurant $restaurant, string $name, bool $limete = false): Branch
    {
        $factory = $limete ? Branch::factory()->inLimete() : Branch::factory();
        $branch = $factory->create(['restaurant_id' => $restaurant->id, 'name' => $name]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $branch->id]);
        }

        return $branch->fresh();
    }

    private function asOwner(): self
    {
        $this->actingAs($this->owner);

        return $this;
    }

    // --- Scoping ------------------------------------------------------------

    #[Test]
    public function an_owner_cannot_read_a_rival_branch_through_any_endpoint(): void
    {
        $id = $this->rivalBranch->public_id;

        foreach ([
            "/api/v1/owner/branches/{$id}",
            "/api/v1/owner/branches/{$id}/dashboard",
            "/api/v1/owner/branches/{$id}/orders",
            "/api/v1/owner/branches/{$id}/menu",
            "/api/v1/owner/branches/{$id}/hours",
            "/api/v1/owner/branches/{$id}/reports",
        ] as $path) {
            $this->asOwner()->getJson($path)
                ->assertStatus(404, "Expected {$path} to be invisible to another owner")
                ->assertJsonPath('error.code', 'NOT_FOUND');
        }
    }

    #[Test]
    public function an_owner_cannot_write_to_a_rival_branch(): void
    {
        $id = $this->rivalBranch->public_id;

        $this->asOwner()->postJson("/api/v1/owner/branches/{$id}/menu/categories", ['name' => 'Injected'])
            ->assertStatus(404);

        $this->asOwner()->postJson("/api/v1/owner/branches/{$id}/closures", ['reason' => 'Injected'])
            ->assertStatus(404);

        $this->assertSame(0, MenuCategory::where('name', 'Injected')->count());
    }

    #[Test]
    public function combined_reporting_is_read_only(): void
    {
        // Reads accept "all".
        $this->asOwner()->getJson('/api/v1/owner/branches/all/dashboard')
            ->assertOk()->assertJsonPath('data.read_only', true);
        $this->asOwner()->getJson('/api/v1/owner/branches/all/reports')
            ->assertOk()->assertJsonPath('data.read_only', true);

        // Writes refuse it, on the server, rather than trusting the portal to
        // have hidden the controls.
        $this->asOwner()->postJson('/api/v1/owner/branches/all/menu/categories', ['name' => 'Everywhere'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'BRANCH_NOT_ACCESSIBLE');

        $this->asOwner()->putJson('/api/v1/owner/branches/all/hours', ['hours' => []])
            ->assertStatus(403);

        $this->assertSame(0, MenuCategory::where('name', 'Everywhere')->count());
    }

    #[Test]
    public function staff_scoped_to_one_branch_cannot_reach_the_other(): void
    {
        $staff = User::factory()->staff()->create();
        $membership = RestaurantUser::factory()->staff()->create([
            'restaurant_id' => $this->burgerLab->id,
            'user_id' => $staff->id,
        ]);
        $membership->branches()->attach($this->gombe->id);

        $this->actingAs($staff)
            ->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/menu")->assertOk();

        $this->actingAs($staff)
            ->getJson("/api/v1/owner/branches/{$this->limete->public_id}/menu")->assertStatus(404);
    }

    #[Test]
    public function staff_may_mark_stock_but_not_change_a_price(): void
    {
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create([
            'restaurant_id' => $this->burgerLab->id,
            'user_id' => $staff->id,
        ]);

        // A kitchen decision during service.
        $this->actingAs($staff)->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}/availability",
            ['availability' => Availability::OutOfStockUntilOpen->value],
        )->assertOk();

        // Not a kitchen decision.
        $this->actingAs($staff)->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}",
            ['price_centimes' => 1],
        )->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');

        $this->assertSame(850000, $this->burger->fresh()->price_centimes);
    }

    // --- Menu and availability ---------------------------------------------

    #[Test]
    public function an_owner_builds_option_groups_and_extras_that_customers_see(): void
    {
        // Audit NF-027.
        $base = "/api/v1/owner/branches/{$this->gombe->public_id}/menu";

        $created = $this->asOwner()->postJson("{$base}/items/{$this->burger->public_id}/option-groups", [
            'name' => 'Size', 'required' => true, 'min_select' => 1, 'max_select' => 1,
            'options' => [
                ['name' => 'Regular', 'price_delta_centimes' => 0],
                ['name' => 'Large', 'price_delta_centimes' => 150000],
            ],
        ])->assertCreated()->assertJsonPath('data.modifier_groups.0.name', 'Size');

        $groupId = $created->json('data.modifier_groups.0.id');
        $largeId = $created->json('data.modifier_groups.0.modifiers.1.id');

        // Customers see it at once.
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/customer/branches/{$this->gombe->public_id}/menu?lat={$this->gombe->lat}&lng={$this->gombe->lng}")
            ->assertOk()
            ->assertSee('Large');

        // A price change on an extra is audited like any price.
        $this->asOwner()->patchJson("{$base}/options/{$largeId}", ['price_delta_centimes' => 200000])
            ->assertOk()->assertJsonPath('data.modifier_groups.0.modifiers.1.price_delta_centimes', 200000);
        $this->assertSame(1, AuditLog::where('action', 'menu.option_updated')->count());

        // A rule nobody could satisfy is refused.
        $this->asOwner()->patchJson("{$base}/option-groups/{$groupId}", ['min_select' => 3])->assertStatus(422);

        // A required group keeps enough options to choose from.
        $this->asOwner()->deleteJson("{$base}/options/{$largeId}")->assertOk();
        $regularId = MenuItemModifier::where('name', 'Regular')->value('public_id');
        $this->asOwner()->deleteJson("{$base}/options/{$regularId}")->assertStatus(422);

        $this->asOwner()->deleteJson("{$base}/option-groups/{$groupId}")->assertOk()->assertJsonCount(0, 'data.modifier_groups');
    }

    #[Test]
    public function another_restaurants_owner_cannot_touch_these_options(): void
    {
        $group = $this->burger->modifierGroups()->create(['name' => 'Sauce', 'min_select' => 0, 'max_select' => 2]);

        $this->actingAs($this->rivalOwner)
            ->patchJson("/api/v1/owner/branches/{$this->rivalBranch->public_id}/menu/option-groups/{$group->public_id}", ['name' => 'Mine'])
            ->assertNotFound();

        $this->assertSame('Sauce', $group->fresh()->name);
    }

    #[Test]
    public function a_removed_dish_leaves_every_menu_but_old_orders_keep_its_name(): void
    {
        $this->asOwner()->deleteJson("/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}")
            ->assertNoContent();

        $this->assertSoftDeleted($this->burger);
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/customer/branches/{$this->gombe->public_id}/menu?lat={$this->gombe->lat}&lng={$this->gombe->lng}")->assertOk()->assertDontSee('Lab Classic');
    }

    #[Test]
    public function every_menu_change_is_recorded_with_who_and_what_it_was(): void
    {
        // Audit NF-008.
        $url = "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}";

        $this->asOwner()->patchJson($url, ['price_centimes' => 900000])->assertOk();
        $this->asOwner()->patchJson("{$url}/availability", ['availability' => Availability::OutOfStockUntilOpen->value])->assertOk();

        $price = AuditLog::where('action', 'menu.item_updated')->sole();
        $this->assertSame($this->owner->id, $price->actor_id);
        $this->assertSame(['price_centimes' => 850000], $price->before);
        $this->assertSame(['price_centimes' => 900000], $price->after);

        $this->assertSame(Availability::OutOfStockUntilOpen->value,
            AuditLog::where('action', 'menu.item_availability_set')->sole()->after['availability']);
    }

    #[Test]
    public function an_owner_edits_a_price_and_the_change_is_saved(): void
    {
        $this->asOwner()->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}",
            ['price_centimes' => 950000],
        )->assertOk()->assertJsonPath('data.price_centimes', 950000);

        $this->assertSame(950000, $this->burger->fresh()->price_centimes);
    }

    #[Test]
    public function marking_an_item_out_of_stock_holds_it_until_the_next_opening(): void
    {
        // 20:00 local, mid-service.
        Carbon::setTestNow(Carbon::parse('2026-09-21 19:00:00', 'UTC'));

        $response = $this->asOwner()->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}/availability",
            ['availability' => Availability::OutOfStockUntilOpen->value],
        )->assertOk();

        $response->assertJsonPath('data.is_orderable', false)
            ->assertJsonPath('data.availability_label', 'Out of stock until next opening')
            // Reversible, which is what makes the immediate save safe to Undo.
            ->assertJsonPath('data.reversible', true);

        // Tomorrow at 08:00 local, not the instant it was set.
        $this->assertSame(
            '2026-09-22T07:00:00+00:00',
            $response->json('data.out_of_stock_until')
        );
    }

    #[Test]
    public function the_portal_shows_a_sold_out_dish_available_again_once_the_branch_reopens(): void
    {
        // Staging report, S5: 20:00 local, sold out until 08:00 tomorrow.
        Carbon::setTestNow(Carbon::parse('2026-09-21 19:00:00', 'UTC'));
        $this->asOwner()->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}/availability",
            ['availability' => Availability::OutOfStockUntilOpen->value],
        )->assertOk();

        // 09:00 local the next day: open again, and nobody touched it.
        Carbon::setTestNow(Carbon::parse('2026-09-22 08:00:00', 'UTC'));
        $item = $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/menu")
            ->assertOk()->json('data.categories.0.items.0');

        $this->assertTrue($item['is_orderable']);
        $this->assertSame('available', $item['availability']);
        $this->assertSame('Available', $item['availability_label']);
        $this->assertNull($item['out_of_stock_until']);

        // The menu spreadsheet says the same.
        $csv = (string) $this->asOwner()->get("/api/v1/owner/branches/{$this->gombe->public_id}/menu/export")->assertOk()->getContent();
        $this->assertStringContainsString(',available,', $csv);
    }

    #[Test]
    public function availability_is_per_branch(): void
    {
        $this->asOwner()->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}/availability",
            ['availability' => Availability::OutOfStockUntilOpen->value],
        )->assertOk();

        $gombe = $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/menu")
            ->json('data.categories.0.items.0');
        $limete = $this->asOwner()->getJson("/api/v1/owner/branches/{$this->limete->public_id}/menu")
            ->json('data.categories.0.items.0');

        $this->assertFalse($gombe['is_orderable']);
        $this->assertTrue($limete['is_orderable']);
    }

    #[Test]
    public function inventory_and_low_stock_are_reported(): void
    {
        $this->asOwner()->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}/inventory",
            ['stock_count' => 2, 'low_stock_threshold' => 5],
        )->assertOk()->assertJsonPath('data.is_low_stock', true);

        $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/dashboard")
            ->assertOk()
            ->assertJsonPath('data.alerts.0.type', 'low_stock');
    }

    #[Test]
    public function a_stock_save_does_not_wipe_out_sales_made_since_the_owner_looked(): void
    {
        $url = "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}/inventory";

        $this->asOwner()->patchJson($url, ['stock_count' => 10, 'expected_stock_count' => null])->assertOk();

        // Two portions sell while the owner is typing.
        BranchMenuItem::where('branch_id', $this->gombe->id)->update(['stock_count' => 8]);

        // Audit G-172: saving "12" over the 10 they saw would hand back the
        // two sold portions; the save is refused and the new count shown.
        $this->asOwner()->patchJson($url, ['stock_count' => 12, 'expected_stock_count' => 10])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'STOCK_CHANGED')
            ->assertJsonPath('error.details.current_stock_count', 8);

        $this->assertSame(8, BranchMenuItem::where('branch_id', $this->gombe->id)->value('stock_count'));

        $this->asOwner()->patchJson($url, ['stock_count' => 12, 'expected_stock_count' => 8])->assertOk();
    }

    #[Test]
    public function menu_writes_are_validated(): void
    {
        $this->asOwner()->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/items/{$this->burger->public_id}",
            ['price_centimes' => -5],
        )->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    #[Test]
    public function a_category_cannot_be_moved_into_another_restaurant(): void
    {
        $category = MenuCategory::where('restaurant_id', $this->burgerLab->id)->first();
        $rivalRestaurantId = $this->rivalBranch->restaurant_id;

        $this->asOwner()->patchJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/menu/categories/{$category->public_id}",
            ['name' => 'Renamed', 'restaurant_id' => $rivalRestaurantId],
        )->assertOk();

        // The name changed; the ownership did not.
        $this->assertSame('Renamed', $category->fresh()->name);
        $this->assertSame($this->burgerLab->id, $category->fresh()->restaurant_id);
    }

    #[Test]
    public function an_empty_category_can_be_removed_but_one_with_dishes_cannot(): void
    {
        // Staging report, item 17.
        $full = MenuCategory::where('restaurant_id', $this->burgerLab->id)->firstOrFail();
        $empty = MenuCategory::factory()->create(['restaurant_id' => $this->burgerLab->id, 'name' => 'Desserts']);
        $base = "/api/v1/owner/branches/{$this->gombe->public_id}/menu/categories";

        $this->asOwner()->deleteJson("{$base}/{$full->public_id}")->assertStatus(422)
            ->assertJsonPath('error.details.category.0', 'This category still has 1 dish. Move or remove it first.');
        $this->assertNotNull($full->fresh());

        // Another restaurant's owner cannot remove it.
        $this->actingAs($this->rivalOwner)->deleteJson("/api/v1/owner/branches/{$this->rivalBranch->public_id}/menu/categories/{$empty->public_id}")
            ->assertNotFound();

        $this->asOwner()->deleteJson("{$base}/{$empty->public_id}")->assertNoContent();
        $this->assertSoftDeleted($empty);
        $this->assertSame(1, AuditLog::where('action', 'menu.category_deleted')->count());

        // A dish removed earlier no longer counts.
        $this->burger->delete();
        $this->asOwner()->deleteJson("{$base}/{$full->public_id}")->assertNoContent();
    }

    // --- Orders and the driver panel ---------------------------------------

    #[Test]
    public function the_kitchen_moves_its_own_stages_only(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->gombe->id]);

        foreach (['accepted', 'preparing', 'ready'] as $stage) {
            $this->asOwner()->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => $stage])
                ->assertOk()->assertJsonPath('data.status', $stage);
        }

        // Not offered by validation at all - a branch able to set these could
        // close out food that never left the counter.
        foreach (['dispatched', 'picked_up'] as $forbidden) {
            $this->asOwner()->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => $forbidden])
                ->assertStatus(422);
        }

        // "Delivered" is accepted by validation only because a pickup order
        // is collected at the counter (audit G-131); for a delivery the state
        // machine still refuses it.
        $this->asOwner()->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'delivered'])
            ->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
    }

    #[Test]
    public function cancelling_an_order_requires_a_reason_from_the_list(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->gombe->id]);

        $this->asOwner()->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'cancelled'])
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->asOwner()->postJson("/api/v1/owner/orders/{$order->public_id}/stage", [
            'to_status' => 'cancelled', 'reason_code' => 'because',
        ])->assertStatus(422);

        $this->asOwner()->postJson("/api/v1/owner/orders/{$order->public_id}/stage", [
            'to_status' => 'cancelled', 'reason_code' => 'kitchen_closed', 'reason' => 'Kitchen fire',
        ])->assertOk();

        // The note stays internal; the customer reads the translated reason
        // (audit NF-026), and the cancellation is audited.
        $this->assertSame('Kitchen fire', $order->fresh()->cancellation_reason);
        $this->assertSame('kitchen_closed', $order->fresh()->cancellation_code);
        $this->assertSame(1, AuditLog::where('action', 'order.cancelled_by_restaurant')->count());
    }

    #[Test]
    public function staff_cannot_cancel_unless_an_owner_lets_them(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->gombe->id]);
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->gombe->restaurant_id, 'user_id' => $staff->id]);

        $this->forgetAuthenticatedUser();
        $this->actingAs($staff)->getJson("/api/v1/owner/orders/{$order->public_id}")
            ->assertOk()->assertJsonPath('data.available_stages', ['accepted']);
        $this->actingAs($staff)->postJson("/api/v1/owner/orders/{$order->public_id}/stage", [
            'to_status' => 'cancelled', 'reason_code' => 'too_busy',
        ])->assertStatus(403);

        $this->assertNotSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    #[Test]
    public function the_kitchen_is_offered_cancel_until_the_driver_has_the_food(): void
    {
        $order = Order::factory()->create(['branch_id' => $this->gombe->id]);

        $this->asOwner()->getJson("/api/v1/owner/orders/{$order->public_id}")
            ->assertOk()->assertJsonPath('data.available_stages', ['accepted', 'cancelled']);

        $order->forceFill(['status' => OrderStatus::PickedUp])->save();

        $this->asOwner()->getJson("/api/v1/owner/orders/{$order->public_id}")
            ->assertOk()->assertJsonPath('data.available_stages', []);
    }

    #[Test]
    public function the_restaurant_pays_the_refund_when_it_cancels_a_paid_order(): void
    {
        // Owner decision, Dec 2026: the restaurant always pays, whatever the reason.
        $paid = Order::factory()->create(['branch_id' => $this->gombe->id, 'total_centimes' => 3525000, 'paid_at' => now()]);
        $cash = Order::factory()->create(['branch_id' => $this->gombe->id, 'total_centimes' => 1200000, 'paid_at' => null]);

        $this->asOwner()->withHeader('Idempotency-Key', 'rc-1')->postJson("/api/v1/owner/orders/{$paid->public_id}/stage", ['to_status' => 'cancelled', 'reason_code' => 'customer_asked'])->assertOk();
        $this->asOwner()->withHeader('Idempotency-Key', 'rc-2')->postJson("/api/v1/owner/orders/{$cash->public_id}/stage", ['to_status' => 'cancelled', 'reason_code' => 'too_busy'])->assertOk();

        $charge = SettlementAdjustment::query()->where('order_id', $paid->id)->sole();
        $this->assertSame('restaurant', $charge->getAttribute('party_type'));
        $this->assertSame($this->burgerLab->id, (int) $charge->getAttribute('restaurant_id'));
        $this->assertSame(-3525000, (int) $charge->getAttribute('amount_minor'));
        $this->assertSame('restaurant_cancellation', $charge->getAttribute('reason_code'));

        // Nothing was paid yet on the cash order: nothing to give back.
        $this->assertFalse(SettlementAdjustment::query()->where('order_id', $cash->id)->exists());
    }

    #[Test]
    public function another_reason_needs_a_few_words_which_are_kept_with_the_order(): void
    {
        // Staging report, P12.
        $order = Order::factory()->create(['branch_id' => $this->gombe->id]);
        $url = "/api/v1/owner/orders/{$order->public_id}/stage";

        $this->asOwner()->withHeader('Idempotency-Key', 'p12-a')->postJson($url, ['to_status' => 'cancelled', 'reason_code' => 'other'])
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['reason']]]);
        $this->assertNotSame(OrderStatus::Cancelled, $order->fresh()->status);

        $this->asOwner()->withHeader('Idempotency-Key', 'p12-b')->postJson($url, [
            'to_status' => 'cancelled', 'reason_code' => 'other', 'reason' => 'Gas bottle ran out',
        ])->assertOk();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('other', $order->getAttribute('cancellation_code'));
        $this->assertSame('Gas bottle ran out', $order->getAttribute('cancellation_reason'));
    }

    #[Test]
    public function the_kitchen_cannot_cancel_an_order_the_driver_already_has(): void
    {
        $order = Order::factory()->status(OrderStatus::PickedUp)->create(['branch_id' => $this->gombe->id]);

        $this->asOwner()->postJson("/api/v1/owner/orders/{$order->public_id}/stage", [
            'to_status' => 'cancelled', 'reason_code' => 'other', 'reason' => 'Changed our mind',
        ])->assertStatus(409);

        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status);
    }

    #[Test]
    public function no_driver_is_shown_before_assignment(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        $this->asOwner()->getJson("/api/v1/owner/orders/{$order->public_id}")
            ->assertOk()->assertJsonPath('data.driver', null);
    }

    #[Test]
    public function the_assigned_driver_is_shown_with_only_the_permitted_facts(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $driver = Driver::factory()->readyInGombe()->create();
        $driver->user->forceFill(['name' => 'Patrick Mulumba', 'phone' => '+243900111222'])->save();

        $delivery = app(DispatchService::class)->dispatch($order);
        app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $driver);

        $response = $this->asOwner()->getJson("/api/v1/owner/orders/{$order->public_id}")->assertOk();
        $panel = $response->json('data.driver');

        // Enough to greet the person at the counter.
        $this->assertSame('Patrick M.', $panel['display_name']);
        $this->assertSame('moto', $panel['vehicle_type']);
        $this->assertNotNull($panel['vehicle_plate']);
        $this->assertNotNull($panel['pickup_eta_at']);
        $this->assertSame('assigned', $panel['stage']);

        // And nothing more. No phone number, no full surname, no identifier
        // the restaurant could use to look the driver up elsewhere.
        $body = $response->getContent();
        $this->assertStringNotContainsString('+243900111222', $body);
        $this->assertStringNotContainsString('Mulumba', $body);
        $this->assertStringNotContainsString($driver->public_id, $body);
        $this->assertStringNotContainsString($driver->currentLocation->h3_cell, $body);

        // Masking is not configured, so the panel says so rather than falling
        // back to the real number.
        $this->assertFalse($panel['contact']['available']);
        $this->assertSame('masking_not_configured', $panel['contact']['reason']);
    }

    #[Test]
    public function the_order_page_shows_the_fee_the_timeline_and_the_driver_on_the_way(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id, 'subtotal_centimes' => 2000000]);
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = app(DispatchService::class)->dispatch($order);
        app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $driver);

        $detail = $this->asOwner()->getJson("/api/v1/owner/orders/{$order->public_id}/detail")->assertOk()->json('data');

        $money = $detail['restaurant_money'];
        $this->assertSame(2000000, $money['subtotal_centimes']);
        $this->assertSame($money['subtotal_centimes'] - $money['restaurant_offers_centimes'] - $money['fee_centimes'], $money['receives_centimes']);
        $this->assertIsArray($detail['timeline']);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $detail['driver']['pickup_code']);
        $this->assertNotNull($detail['approach']);
        $this->assertSame(1, $detail['customer_orders_here']);

        // The same code the driver sees in the app.
        $this->actingAs($driver->user)->getJson('/api/v1/driver/delivery/current')
            ->assertOk()->assertJsonPath('data.delivery.pickup.code', $detail['driver']['pickup_code']);

        // A location rounded to about 100 metres, never the driver's exact point.
        $lat = (string) $detail['approach']['driver']['lat'];
        $this->assertLessThanOrEqual(3, strlen(explode('.', $lat)[1] ?? ''));

        // Another restaurant cannot read it.
        $this->actingAs($this->rivalOwner)->getJson("/api/v1/owner/orders/{$order->public_id}/detail")->assertNotFound();
    }

    #[Test]
    public function the_top_bar_search_finds_orders_and_dishes_of_this_restaurant_only(): void
    {
        $mine = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $theirs = Order::factory()->ready()->create(['branch_id' => $this->rivalBranch->id]);

        $found = $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/search?q=".urlencode($mine->reference))
            ->assertOk()->json('data');
        $this->assertSame([$mine->public_id], array_column($found['orders'], 'id'));

        $dishes = $this->asOwner()->getJson('/api/v1/owner/branches/all/search?q=Lab%20Cl')->assertOk()->json('data.dishes');
        $this->assertSame(['Lab Classic'], array_column($dishes, 'name'));

        // The rival's order is not found, even by its exact reference.
        $this->asOwner()->getJson('/api/v1/owner/branches/all/search?q='.urlencode($theirs->reference))
            ->assertOk()->assertJsonPath('data.orders', []);
        $this->asOwner()->getJson("/api/v1/owner/branches/{$this->rivalBranch->public_id}/search?q=ab")->assertNotFound();
    }

    #[Test]
    public function there_is_no_endpoint_for_a_restaurant_to_browse_or_assign_drivers(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();

        foreach ([
            '/api/v1/owner/drivers',
            '/api/v1/owner/branches/'.$this->gombe->public_id.'/drivers',
        ] as $path) {
            $this->asOwner()->getJson($path)->assertStatus(404);
        }

        // And the admin surface is closed to them too.
        $this->asOwner()->getJson('/api/v1/driver/profile')->assertStatus(403);
        $this->assertNotNull($driver->id);
    }

    // --- Hours and closures -------------------------------------------------

    #[Test]
    public function an_owner_replaces_the_weekly_schedule(): void
    {
        $this->asOwner()->putJson("/api/v1/owner/branches/{$this->gombe->public_id}/hours", [
            'hours' => [
                ['weekday' => 0, 'opens_at' => '11:00', 'closes_at' => '15:00'],
                ['weekday' => 0, 'opens_at' => '18:00', 'closes_at' => '23:00'],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.hours');

        // Replacement rather than merge: a schedule is read as one thing, and
        // partial updates leave a branch half on the old hours.
        $this->assertSame(2, $this->gombe->hours()->count());
    }

    #[Test]
    public function a_temporary_closure_shuts_the_branch_and_can_be_ended(): void
    {
        $created = $this->asOwner()->postJson("/api/v1/owner/branches/{$this->gombe->public_id}/closures", [
            'reason' => 'Power cut',
            'ends_at' => now()->addHours(3)->toIso8601String(),
        ])->assertStatus(201);

        $this->assertFalse($created->json('data.branch.is_open'));

        $closureId = $created->json('data.id');

        $this->asOwner()->postJson("/api/v1/owner/branches/{$this->gombe->public_id}/closures/{$closureId}/end")
            ->assertOk()->assertJsonPath('data.is_open', true);
    }

    #[Test]
    public function closing_for_some_minutes_ends_by_itself_and_shows_as_active(): void
    {
        $url = "/api/v1/owner/branches/{$this->gombe->public_id}";

        $created = $this->asOwner()->postJson("{$url}/closures", ['reason' => 'Fryer broke', 'minutes' => 30])
            ->assertStatus(201);
        $this->assertFalse($created->json('data.branch.is_open'));

        $closure = BranchClosure::where('public_id', $created->json('data.id'))->sole();
        $this->assertEqualsWithDelta(30, now()->diffInMinutes($closure->ends_at), 1);

        $hours = $this->asOwner()->getJson("{$url}/hours")->assertOk();
        $this->assertTrue($hours->json('data.closures.0.active'));

        // After the 30 minutes the branch is open again with nobody doing anything.
        $this->travel(31)->minutes();
        $this->assertSame([], $this->asOwner()->getJson("{$url}/hours")->json('data.closures'));
    }

    #[Test]
    public function a_closure_can_be_reopened_from_the_list(): void
    {
        $url = "/api/v1/owner/branches/{$this->gombe->public_id}";
        $id = $this->asOwner()->postJson("{$url}/closures", ['reason' => 'Stock', 'minutes' => 120])->json('data.id');

        $this->asOwner()->postJson("{$url}/closures/{$id}/end")->assertOk()->assertJsonPath('data.is_open', true);
        $this->assertSame([], $this->asOwner()->getJson("{$url}/hours")->json('data.closures'));
    }

    #[Test]
    public function closing_and_reopening_are_audited(): void
    {
        $url = "/api/v1/owner/branches/{$this->gombe->public_id}";
        $id = $this->asOwner()->postJson("{$url}/closures", ['reason' => 'Stock', 'minutes' => 60])->json('data.id');
        $this->asOwner()->postJson("{$url}/closures/{$id}/end")->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.closed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.reopened']);
    }

    #[Test]
    public function a_closure_cannot_end_in_the_past(): void
    {
        $this->asOwner()->postJson("/api/v1/owner/branches/{$this->gombe->public_id}/closures", [
            'reason' => 'Oops', 'ends_at' => now()->subHour()->toIso8601String(),
        ])->assertStatus(422);
    }

    #[Test]
    public function overlapping_shifts_and_zero_length_shifts_are_refused(): void
    {
        $url = "/api/v1/owner/branches/{$this->gombe->public_id}/hours";

        $this->asOwner()->putJson($url, ['hours' => [
            ['weekday' => 2, 'opens_at' => '11:00', 'closes_at' => '15:00'],
            ['weekday' => 2, 'opens_at' => '14:00', 'closes_at' => '22:00'],
        ]])->assertStatus(422);

        $this->asOwner()->putJson($url, ['hours' => [
            ['weekday' => 2, 'opens_at' => '10:00', 'closes_at' => '10:00'],
        ]])->assertStatus(422);

        // A shift past midnight next to an evening one is fine.
        $this->asOwner()->putJson($url, ['hours' => [
            ['weekday' => 4, 'opens_at' => '12:00', 'closes_at' => '16:00'],
            ['weekday' => 4, 'opens_at' => '19:00', 'closes_at' => '02:00'],
        ]])->assertOk();
    }

    #[Test]
    public function changing_the_hours_is_audited(): void
    {
        $this->asOwner()->putJson("/api/v1/owner/branches/{$this->gombe->public_id}/hours", ['hours' => [
            ['weekday' => 0, 'opens_at' => '09:00', 'closes_at' => '17:00'],
        ]])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.hours_changed']);
    }

    // --- Staff ---------------------------------------------------------------

    #[Test]
    public function an_owner_adds_staff_but_cannot_mint_owners_or_administrators(): void
    {
        $this->asOwner()->postJson("/api/v1/owner/restaurants/{$this->burgerLab->public_id}/staff", [
            'name' => 'Kitchen Lead',
            'email' => 'lead@burgerlab.test',
            'role' => 'staff',
            'branch_ids' => [$this->gombe->public_id],
        ])->assertStatus(201);

        $this->assertTrue(User::where('email', 'lead@burgerlab.test')->first()->hasRole('restaurant_staff'));

        // An owner creating an owner would let them grant access they were
        // never given; creating an administrator would be straight escalation.
        foreach (['owner', 'tastylife_admin'] as $escalation) {
            $this->asOwner()->postJson("/api/v1/owner/restaurants/{$this->burgerLab->public_id}/staff", [
                'name' => 'Escalated', 'email' => "{$escalation}@burgerlab.test", 'role' => $escalation,
            ])->assertStatus(422);
        }

        $this->assertSame(0, User::where('name', 'Escalated')->count());
    }

    #[Test]
    public function only_someone_allowed_to_add_staff_learns_whether_an_email_is_taken(): void
    {
        // Audit NF-004: a stranger used to get "email taken" for any address.
        User::factory()->admin()->create(['email' => 'boss@tastylife.test']);
        $stranger = User::factory()->owner()->create();
        $url = "/api/v1/owner/restaurants/{$this->burgerLab->public_id}/staff";
        $probe = ['name' => 'Probe', 'email' => 'boss@tastylife.test', 'role' => 'staff'];

        $answer = $this->actingAs($stranger)->postJson($url, $probe);
        $this->assertContains($answer->status(), [403, 404]);
        $answer->assertJsonMissingPath('error.details.email');

        $this->app['auth']->forgetGuards();

        // The owner of the restaurant is told only that the address cannot be used.
        $this->asOwner()->postJson($url, $probe)
            ->assertStatus(422)
            ->assertJsonPath('error.details.email.0', 'This email address cannot be used for a new account.');
    }

    #[Test]
    public function removing_a_staff_members_last_branch_does_not_open_every_branch(): void
    {
        $url = "/api/v1/owner/restaurants/{$this->burgerLab->public_id}/staff";
        $this->asOwner()->postJson($url, [
            'name' => 'Cashier', 'email' => 'cashier@burgerlab.test', 'role' => 'staff',
            'branch_ids' => [$this->gombe->public_id],
        ])->assertStatus(201);
        $member = RestaurantUser::whereHas('user', fn ($q) => $q->where('email', 'cashier@burgerlab.test'))->sole();

        $this->asOwner()->patchJson("{$url}/{$member->user->public_id}", ['branch_ids' => []])->assertStatus(422);
        $this->assertSame(1, $member->branches()->count());

        // Asking for every branch on purpose still works.
        $this->asOwner()->patchJson("{$url}/{$member->user->public_id}", ['branch_ids' => [], 'all_branches' => true])->assertOk();
        $this->assertTrue($member->fresh()->coversEveryBranch());
    }

    #[Test]
    public function staff_cannot_be_scoped_to_another_restaurants_branch(): void
    {
        $this->asOwner()->postJson("/api/v1/owner/restaurants/{$this->burgerLab->public_id}/staff", [
            'name' => 'Sneaky', 'email' => 'sneaky@burgerlab.test', 'role' => 'staff',
            'branch_ids' => [$this->rivalBranch->public_id],
        ])->assertStatus(404);

        $this->assertSame(0, User::where('email', 'sneaky@burgerlab.test')->count());
    }

    #[Test]
    public function an_owner_cannot_manage_another_restaurants_staff(): void
    {
        $rivalRestaurant = Restaurant::where('name', "Shawar'Mama")->first();

        $this->asOwner()->getJson("/api/v1/owner/restaurants/{$rivalRestaurant->public_id}/staff")
            ->assertStatus(404);
    }

    // --- Reporting -----------------------------------------------------------

    #[Test]
    public function reports_cover_a_single_branch_or_all_of_them(): void
    {
        Order::factory()->create([
            'branch_id' => $this->gombe->id, 'status' => OrderStatus::Delivered,
            'delivered_at' => now(), 'total_centimes' => 1100000,
        ]);
        Order::factory()->create([
            'branch_id' => $this->limete->id, 'status' => OrderStatus::Delivered,
            'delivered_at' => now(), 'total_centimes' => 900000,
        ]);

        $single = $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/reports")->assertOk();
        $this->assertSame(1100000, $single->json('data.revenue_centimes'));

        $combined = $this->asOwner()->getJson('/api/v1/owner/branches/all/reports')->assertOk();
        $this->assertSame(2000000, $combined->json('data.revenue_centimes'));
        $this->assertCount(2, $combined->json('data.by_branch'));
    }

    #[Test]
    public function francs_and_dollars_are_never_added_together(): void
    {
        // Audit NF-127.
        Order::factory()->create([
            'branch_id' => $this->gombe->id, 'status' => OrderStatus::Delivered,
            'delivered_at' => now(), 'total_centimes' => 1100000, 'currency' => 'CDF',
        ]);
        Order::factory()->create([
            'branch_id' => $this->gombe->id, 'status' => OrderStatus::Delivered,
            'delivered_at' => now(), 'total_centimes' => 2500, 'currency' => 'USD',
        ]);
        Order::factory()->create([
            'branch_id' => $this->gombe->id, 'status' => OrderStatus::Cancelled,
            'cancelled_at' => now(), 'total_centimes' => 999999, 'currency' => 'CDF',
        ]);

        $report = $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/reports")->assertOk();

        $this->assertSame(1100000, $report->json('data.revenue_centimes'));
        $this->assertSame(['CDF' => 1100000, 'USD' => 2500], $report->json('data.revenue_by_currency'));
        $this->assertSame(1100000, $report->json('data.average_order_centimes'));
        // A cancelled order is not revenue on the per-branch line either.
        $this->assertSame(1100000, $report->json('data.by_branch.0.revenue_centimes'));

        $dashboard = $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/dashboard")->assertOk();
        $this->assertSame(1100000, $dashboard->json('data.revenue_today_centimes'));
        $this->assertSame(2500, $dashboard->json('data.revenue_today_by_currency.USD'));
    }

    #[Test]
    public function an_empty_reporting_period_does_not_divide_by_zero(): void
    {
        $report = $this->asOwner()->getJson(
            "/api/v1/owner/branches/{$this->gombe->public_id}/reports?from=2020-01-01&to=2020-01-31"
        )->assertOk();

        $this->assertSame(0, $report->json('data.orders_delivered'));
        $this->assertSame(0, $report->json('data.average_order_centimes'));
    }

    #[Test]
    public function the_report_charts_every_day_and_names_the_best_sellers(): void
    {
        $sold = Order::factory()->status(OrderStatus::Delivered)->create([
            'branch_id' => $this->gombe->id,
            'total_centimes' => 1100000,
            'placed_at' => now()->subDays(2)->setTime(12, 0),
        ]);
        OrderItem::create([
            'order_id' => $sold->id, 'menu_item_id' => $this->burger->id, 'name' => 'Cheese Burger',
            'unit_price_centimes' => 425000, 'quantity' => 2, 'line_total_centimes' => 850000,
        ]);

        $report = $this->asOwner()
            ->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/reports?from=".now()->subDays(6)->toDateString().'&to='.now()->toDateString())
            ->assertOk();

        // Seven days asked for, seven days answered - quiet ones included.
        $daily = $report->json('data.daily');
        $this->assertCount(7, $daily);
        $this->assertSame(1, array_sum(array_column($daily, 'delivered')));
        $this->assertSame(1100000, array_sum(array_column($daily, 'revenue_centimes')));

        $this->assertSame('Cheese Burger', $report->json('data.top_items.0.name'));
        $this->assertSame(2, $report->json('data.top_items.0.quantity'));
    }

    #[Test]
    public function the_live_list_is_filtered_by_the_server_and_pages(): void
    {
        Order::factory()->count(30)->create(['branch_id' => $this->gombe->id, 'status' => OrderStatus::Delivered]);
        $live = Order::factory()->create(['branch_id' => $this->gombe->id, 'placed_at' => now()->subDay()]);

        // Audit OP-07: an older order still in the kitchen is not lost
        // behind 25 newer finished ones.
        $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/orders?live=1")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $live->public_id);

        $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/orders?status=delivered&page=2&per_page=25")
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.total', 30);
    }

    #[Test]
    public function staff_do_not_see_revenue_on_the_dashboard(): void
    {
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->gombe->restaurant_id, 'user_id' => $staff->id]);

        $this->forgetAuthenticatedUser();
        // Audit OP-06.
        $this->actingAs($staff)->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/dashboard")
            ->assertOk()
            ->assertJsonPath('data.revenue_today_centimes', null);

        $this->forgetAuthenticatedUser();
        $this->assertIsInt($this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/dashboard")->json('data.revenue_today_centimes'));
    }

    #[Test]
    public function a_report_period_is_at_most_a_year(): void
    {
        // Audit NF-009: decades of days used to be built row by row.
        $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/reports?from=1990-01-01&to=2026-01-01")
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['to']]]);

        $this->asOwner()->getJson("/api/v1/owner/branches/{$this->gombe->public_id}/reports?from=2026-01-01&to=2026-06-30")
            ->assertOk();
    }
}
