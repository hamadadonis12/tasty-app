<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CartValidator;
use App\Application\Customers\CatalogueCache;
use App\Application\Customers\OrderPlacement;
use App\Application\Menus\BranchMenus;
use App\Application\Partners\PartnerReads;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Menu;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Restaurant ops, item 4: several menus per restaurant, given to branches,
 * per-branch prices, copying and menu serving times - through the owner
 * portal's endpoints, the customer menu, pricing and ordering.
 */
final class MultiBranchMenusTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private Branch $limete;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Thursday 10:00 in Kinshasa.
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->buildShop();

        // A second branch at the same spot, so both reach the customer.
        $this->limete = Branch::factory()->create([
            'restaurant_id' => $this->restaurant->id, 'name' => 'Limete',
            'lat' => $this->branch->lat, 'lng' => $this->branch->lng,
        ]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $this->limete->id]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function owner(): self
    {
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->owner)->withHeader('Idempotency-Key', (string) Str::uuid());

        return $this;
    }

    private function menuAt(Branch $branch): TestResponse
    {
        app(CatalogueCache::class)->bump();
        $this->forgetAuthenticatedUser();

        return $this->getJson("/api/v1/customer/branches/{$branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    private function mainMenu(): Menu
    {
        return Menu::where('restaurant_id', $this->restaurant->id)->where('name', 'Main menu')->sole();
    }

    #[Test]
    public function the_first_menu_is_the_main_menu_and_every_branch_sells_it(): void
    {
        $main = $this->mainMenu();

        $this->assertSame('Main menu', $main->name);
        $this->assertSame($main->id, $this->category->fresh()->getAttribute('menu_id'));
        $this->assertSame([$main->id], app(BranchMenus::class)->menuIds($this->branch));
        $this->assertSame([$main->id], app(BranchMenus::class)->menuIds($this->limete));

        // A branch opened later sells it too.
        $later = Branch::factory()->create(['restaurant_id' => $this->restaurant->id]);
        $this->assertSame([$main->id], app(BranchMenus::class)->menuIds($later));

        $this->owner()->getJson("/api/v1/owner/branches/{$this->branch->public_id}/menus")->assertOk()
            ->assertJsonCount(1, 'data.menus')
            ->assertJsonPath('data.menus.0.name', 'Main menu')
            ->assertJsonPath('data.menus.0.shared', true)
            ->assertJsonPath('data.menus.0.sold_here', true);
    }

    #[Test]
    public function the_migration_turns_every_restaurants_menu_into_main_menu_for_all_branches(): void
    {
        $migration = require database_path('migrations/2026_12_12_300100_create_menus_per_branch.php');
        // As if the restaurant predated menus.
        DB::table('branch_menus')->delete();
        MenuCategory::query()->update(['menu_id' => null]);
        Menu::query()->forceDelete();

        $migration->backfill();

        $this->menuAt($this->branch)->assertJsonPath('data.categories.0.items.0.name', 'Lab Classic');
        $this->menuAt($this->limete)->assertJsonPath('data.categories.0.items.0.name', 'Lab Classic');
    }

    #[Test]
    public function a_branch_price_is_what_its_customers_see_pay_and_are_charged(): void
    {
        $this->owner()->patchJson("/api/v1/owner/branches/{$this->limete->public_id}/menu/items/{$this->dish->public_id}/branch-price", [
            'price_centimes' => 990000,
        ])->assertOk()->assertJsonPath('data.effective_price_centimes', 990000)->assertJsonPath('data.price_centimes', 850000);

        // Limete charges its own price; Gombe the menu price.
        $this->menuAt($this->limete)->assertJsonPath('data.categories.0.items.0.price_centimes', 990000);
        $this->menuAt($this->branch)->assertJsonPath('data.categories.0.items.0.price_centimes', 850000);

        $line = [['item_id' => $this->dish->public_id, 'quantity' => 2]];
        $cart = app(CartValidator::class)->validate($this->limete, $line, ...self::HOME);
        $this->assertSame(1980000, $cart['subtotal_centimes']);
        $this->assertSame(990000, $cart['lines'][0]['unit_price_centimes']);

        $order = app(OrderPlacement::class)->place($this->customer, $this->limete, $this->address, $line, (string) Str::uuid());
        $this->assertSame(1980000, (int) $order->subtotal_centimes);
        $this->assertSame(990000, (int) $order->items->first()->unit_price_centimes);

        // Search shows the branch price too.
        $this->getJson('/api/v1/customer/search?q=classic&lat='.self::HOME[0].'&lng='.self::HOME[1])->assertOk()
            ->assertJsonPath('data.dishes.0.name', 'Lab Classic');

        // Back to the menu price.
        $this->owner()->patchJson("/api/v1/owner/branches/{$this->limete->public_id}/menu/items/{$this->dish->public_id}/branch-price", [
            'price_centimes' => null,
        ])->assertOk()->assertJsonPath('data.effective_price_centimes', 850000);
    }

    #[Test]
    public function a_quote_locked_before_a_branch_reprice_is_not_honoured_at_the_old_price(): void
    {
        $line = [['item_id' => $this->dish->public_id, 'quantity' => 1]];
        $before = app(CartValidator::class)->validate($this->limete, $line, ...self::HOME);

        BranchMenuItem::create(['branch_id' => $this->limete->id, 'menu_item_id' => $this->dish->id, 'price_centimes' => 900000]);

        $after = app(CartValidator::class)->validate($this->limete, $line, ...self::HOME);
        $this->assertNotSame($before['menu_hash'], $after['menu_hash']);
    }

    #[Test]
    public function a_branch_with_its_own_menu_does_not_sell_the_others_dishes(): void
    {
        // Give Limete its own copy, then add a dish only Limete sells.
        $copy = $this->owner()->postJson("/api/v1/owner/branches/{$this->limete->public_id}/menus/{$this->mainMenu()->public_id}/copy", [
            'name' => 'Limete menu', 'for_branch' => true,
        ])->assertCreated()->assertJsonPath('data.sold_here', true)->assertJsonPath('data.branch_ids', [$this->limete->public_id])->json('data.id');

        $limeteCategory = MenuCategory::whereHas('menu', fn ($q) => $q->where('public_id', $copy))->sole();
        $special = MenuItem::factory()->create(['menu_category_id' => $limeteCategory->id, 'name' => 'Limete Special', 'price_centimes' => 500000]);

        $this->menuAt($this->limete)->assertJsonCount(2, 'data.categories.0.items');
        $this->menuAt($this->branch)->assertJsonCount(1, 'data.categories.0.items')
            ->assertJsonPath('data.categories.0.items.0.name', 'Lab Classic');

        // Gombe's basket cannot hold Limete's dish.
        $cart = app(CartValidator::class)->validate($this->branch, [
            ['item_id' => $this->dish->public_id, 'quantity' => 1],
            ['item_id' => $special->public_id, 'quantity' => 1],
        ], ...self::HOME);
        $this->assertSame('removed', $cart['changes'][0]['type']);
        $this->assertFalse($cart['orderable']);
    }

    #[Test]
    public function an_edit_to_a_shared_menu_changes_every_branch_selling_it(): void
    {
        $this->owner()->patchJson("/api/v1/owner/branches/{$this->branch->public_id}/menu/items/{$this->dish->public_id}", [
            'name' => 'Lab Classic XL', 'price_centimes' => 900000,
        ])->assertOk();

        $this->menuAt($this->limete)->assertJsonPath('data.categories.0.items.0.name', 'Lab Classic XL')
            ->assertJsonPath('data.categories.0.items.0.price_centimes', 900000);
    }

    #[Test]
    public function copying_for_a_branch_keeps_its_prices_and_availability_on_the_copy(): void
    {
        BranchMenuItem::create(['branch_id' => $this->limete->id, 'menu_item_id' => $this->dish->id, 'price_centimes' => 777700]);
        MenuAvailabilityWindow::create(['menu_category_id' => $this->category->id, 'weekday' => 3, 'starts_at' => '08:00:00', 'ends_at' => '23:00:00']);

        $this->owner()->postJson("/api/v1/owner/branches/{$this->limete->public_id}/menus/{$this->mainMenu()->public_id}/copy", ['for_branch' => true])
            ->assertCreated()->assertJsonPath('data.name', 'Main menu (copy)');

        $this->menuAt($this->limete)
            ->assertJsonPath('data.categories.0.items.0.price_centimes', 777700)
            ->assertJsonPath('data.categories.0.serving_times.0.starts_at', '08:00');
        $this->assertNotSame($this->dish->public_id, $this->menuAt($this->limete)->json('data.categories.0.items.0.id'));

        // The original is untouched and still Gombe's.
        $this->menuAt($this->branch)->assertJsonPath('data.categories.0.items.0.id', $this->dish->public_id);
    }

    #[Test]
    public function a_menu_with_serving_times_is_only_orderable_inside_them(): void
    {
        $breakfast = $this->owner()->postJson("/api/v1/owner/branches/{$this->branch->public_id}/menus", ['name' => 'Breakfast'])
            ->assertCreated()->json('data.id');

        $this->owner()->putJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$breakfast}/serving-times", [
            'windows' => [['weekday' => 3, 'starts_at' => '06:00', 'ends_at' => '09:00']],
        ])->assertOk()->assertJsonPath('data.serving_times.0.starts_at', '06:00');

        $category = $this->owner()->postJson("/api/v1/owner/branches/{$this->branch->public_id}/menu/categories", [
            'name' => 'Morning', 'menu_id' => $breakfast,
        ])->assertCreated()->json('data.id');
        $egg = MenuItem::factory()->create(['menu_category_id' => MenuCategory::where('public_id', $category)->value('id'), 'name' => 'Omelette']);

        // 10:00 local: past breakfast.
        $menu = $this->menuAt($this->branch);
        $morning = collect($menu->json('data.categories'))->firstWhere('name', 'Morning');
        $this->assertFalse($morning['items'][0]['available']);
        $this->assertSame('06:00', $morning['serving_times'][0]['starts_at']);

        // Nothing in the basket is served now: refused outright.
        try {
            app(CartValidator::class)->validate($this->branch, [['item_id' => $egg->public_id, 'quantity' => 1]], ...self::HOME);
            $this->fail('A breakfast dish was orderable at 10:00.');
        } catch (DomainException $e) {
            $this->assertSame('This item is not served at this time.', $e->details['changes'][0]['detail'] ?? null);
        }

        // Limete does not sell the breakfast menu at all.
        $this->assertNull(collect($this->menuAt($this->limete)->json('data.categories'))->firstWhere('name', 'Morning'));
    }

    #[Test]
    public function giving_and_taking_a_menu_from_branches_is_checked(): void
    {
        $main = $this->mainMenu();
        $lunch = $this->owner()->postJson("/api/v1/owner/branches/{$this->branch->public_id}/menus", ['name' => 'Lunch'])->assertCreated()->json('data.id');

        $this->owner()->putJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$lunch}/branches", [
            'branch_ids' => [$this->branch->public_id, $this->limete->public_id],
        ])->assertOk()->assertJsonPath('data.shared', true);

        // Limete would be left with nothing.
        $this->owner()->putJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$main->public_id}/branches", [
            'branch_ids' => [$this->branch->public_id],
        ])->assertOk();
        $this->owner()->putJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$lunch}/branches", [
            'branch_ids' => [$this->branch->public_id],
        ])->assertStatus(422);
        $this->owner()->deleteJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$lunch}")->assertStatus(422);

        // A branch of somebody else's is not found.
        $other = Branch::factory()->create();
        $this->owner()->putJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$lunch}/branches", [
            'branch_ids' => [$other->public_id],
        ])->assertNotFound();

        // Combined reporting is read-only.
        $this->owner()->postJson('/api/v1/owner/branches/all/menus', ['name' => 'X'])->assertStatus(403);
    }

    #[Test]
    public function the_owner_portal_reads_one_menu_at_a_time_with_the_branch_prices(): void
    {
        BranchMenuItem::create(['branch_id' => $this->limete->id, 'menu_item_id' => $this->dish->id, 'price_centimes' => 880000]);

        $this->owner()->getJson("/api/v1/owner/branches/{$this->limete->public_id}/menu")->assertOk()
            ->assertJsonPath('data.menu.name', 'Main menu')
            ->assertJsonPath('data.menu.sold_here', true)
            ->assertJsonPath('data.categories.0.items.0.price_centimes', 850000)
            ->assertJsonPath('data.categories.0.items.0.branch_price_centimes', 880000)
            ->assertJsonPath('data.categories.0.items.0.effective_price_centimes', 880000);
    }

    #[Test]
    public function kitchen_staff_cannot_change_menus_or_branch_prices(): void
    {
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);

        $this->actingAs($staff)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->patchJson("/api/v1/owner/branches/{$this->branch->public_id}/menu/items/{$this->dish->public_id}/branch-price", ['price_centimes' => 1])
            ->assertStatus(403);
        $this->assertNull(BranchMenuItem::where('menu_item_id', $this->dish->id)->value('price_centimes'));
    }

    #[Test]
    public function partners_see_each_branchs_price_and_which_branches_sell_a_dish(): void
    {
        BranchMenuItem::create(['branch_id' => $this->limete->id, 'menu_item_id' => $this->dish->id, 'price_centimes' => 880000]);
        $payload = app(PartnerReads::class)->menu($this->restaurant);
        $item = $payload['categories'][0]['items'][0];

        $this->assertSame([$this->limete->public_id => 880000], (array) $item['branch_prices']);
        $this->assertSame('available', $item['availability'][$this->branch->public_id]);
    }

    #[Test]
    public function owners_writing_in_french_get_french_messages(): void
    {
        $lunch = $this->owner()->postJson("/api/v1/owner/branches/{$this->branch->public_id}/menus", ['name' => 'Lunch'])->assertCreated()->json('data.id');

        $this->owner()->withHeader('Accept-Language', 'fr')
            ->deleteJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$this->mainMenu()->public_id}")
            ->assertStatus(422)
            ->assertJsonPath('error.details.menu.0', "Un établissement ne vend que cette carte. Donnez-lui d'abord une autre carte.");

        $this->owner()->withHeader('Accept-Language', 'fr')
            ->postJson("/api/v1/owner/branches/{$this->branch->public_id}/menus/{$lunch}/copy")
            ->assertCreated()->assertJsonPath('data.name', 'Lunch (copie)');
    }

    #[Test]
    public function a_price_before_a_discount_shows_crossed_out_only_while_it_is_above_the_price(): void
    {
        $this->owner()->patchJson("/api/v1/owner/branches/{$this->branch->public_id}/menu/items/{$this->dish->public_id}", [
            'compare_at_centimes' => 1200000,
        ])->assertOk()->assertJsonPath('data.compare_at_centimes', 1200000);

        $this->menuAt($this->branch)->assertJsonPath('data.categories.0.items.0.compare_at_centimes', 1200000);

        // A branch price above it: nothing crossed out there.
        $this->owner()->patchJson("/api/v1/owner/branches/{$this->limete->public_id}/menu/items/{$this->dish->public_id}/branch-price", [
            'price_centimes' => 1300000,
        ])->assertOk();
        $this->menuAt($this->limete)->assertJsonPath('data.categories.0.items.0.compare_at_centimes', null);

        $this->owner()->patchJson("/api/v1/owner/branches/{$this->branch->public_id}/menu/items/{$this->dish->public_id}", [
            'compare_at_centimes' => null,
        ])->assertOk()->assertJsonPath('data.compare_at_centimes', null);
    }
}
