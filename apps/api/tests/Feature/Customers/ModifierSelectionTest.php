<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CartValidator;
use App\Application\Customers\OrderPlacement;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\Order;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a customer may choose, and what happens when the cart says otherwise.
 *
 * The rule throughout is that an invalid selection is explained rather than
 * corrected. Quietly fixing it would mean sending someone food they did not
 * choose at a price they were never shown, with a kitchen ticket that looks
 * perfectly normal - nobody would find out until the bag was opened.
 */
final class ModifierSelectionTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $pizza;

    private MenuItemModifierGroup $size;      // required, exactly one

    private MenuItemModifierGroup $toppings;  // optional, up to two

    private MenuItemModifier $small;

    private MenuItemModifier $large;

    private MenuItemModifier $olives;

    private MenuItemModifier $ham;

    private MenuItemModifier $chilli;

    private Customer $customer;

    private CustomerAddress $address;

    private CartValidator $cart;

    private OrderPlacement $orders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-30 09:00:00', 'UTC'));

        $this->cart = app(CartValidator::class);
        $this->orders = app(OrderPlacement::class);

        $restaurant = Restaurant::factory()->create(['name' => 'Pizza Kin']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')
                ->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->pizza = MenuItem::factory()->create([
            'menu_category_id' => $category->id,
            'name' => 'Margherita',
            'price_centimes' => 1000000,
        ]);

        $this->size = MenuItemModifierGroup::create([
            'menu_item_id' => $this->pizza->id,
            'name' => 'Size', 'min_select' => 1, 'max_select' => 1, 'required' => true,
        ]);
        $this->small = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $this->size->id,
            'name' => 'Small', 'price_delta_centimes' => 0,
        ]);
        $this->large = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $this->size->id,
            'name' => 'Large', 'price_delta_centimes' => 400000,
        ]);

        $this->toppings = MenuItemModifierGroup::create([
            'menu_item_id' => $this->pizza->id,
            'name' => 'Toppings', 'min_select' => 0, 'max_select' => 2, 'required' => false,
        ]);
        $this->olives = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $this->toppings->id,
            'name' => 'Olives', 'price_delta_centimes' => 100000,
        ]);
        $this->ham = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $this->toppings->id,
            'name' => 'Ham', 'price_delta_centimes' => 150000,
        ]);
        $this->chilli = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $this->toppings->id,
            'name' => 'Chilli', 'price_delta_centimes' => 50000,
        ]);

        $this->customer = Customer::factory()->create(['phone' => '+243850000021']);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create([
            'customer_id' => $this->customer->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function validate(array $modifierIds): array
    {
        return $this->cart->validate($this->branch, [[
            'item_id' => $this->pizza->public_id,
            'quantity' => 1,
            'modifier_ids' => $modifierIds,
        ]], ...self::HOME);
    }

    private function changeTypes(array $result): array
    {
        return array_column($result['changes'], 'type');
    }

    // --- Valid selections ------------------------------------------------------

    #[Test]
    public function a_valid_selection_across_two_groups_is_priced(): void
    {
        $result = $this->validate([
            $this->large->public_id,
            $this->olives->public_id,
            $this->ham->public_id,
        ]);

        // 1,000,000 + 400,000 + 100,000 + 150,000
        $this->assertSame(1650000, $result['subtotal_centimes']);
        $this->assertTrue($result['orderable']);
        $this->assertCount(3, $result['lines'][0]['modifiers']);
    }

    #[Test]
    public function the_minimum_is_satisfied_without_touching_the_optional_group(): void
    {
        $result = $this->validate([$this->small->public_id]);

        $this->assertTrue($result['orderable']);
        $this->assertSame(1000000, $result['subtotal_centimes']);
    }

    // --- Invalid selections ----------------------------------------------------

    #[Test]
    public function a_required_group_with_nothing_chosen_blocks_the_cart(): void
    {
        $result = $this->validate([]);

        $this->assertFalse($result['orderable']);
        $this->assertContains('modifier_required', $this->changeTypes($result));

        // Named down to the group, so the app can scroll to it rather than
        // saying "something is wrong".
        $change = collect($result['changes'])->firstWhere('type', 'modifier_required');
        $this->assertSame('Size', $change['group']);
        $this->assertSame($this->size->public_id, $change['group_id']);
        $this->assertSame('Margherita', $change['item']);
    }

    #[Test]
    public function choosing_more_than_a_group_allows_blocks_the_cart(): void
    {
        $result = $this->validate([
            $this->small->public_id,
            $this->olives->public_id,
            $this->ham->public_id,
            $this->chilli->public_id,
        ]);

        $this->assertFalse($result['orderable']);

        $change = collect($result['changes'])->firstWhere('type', 'modifier_above_maximum');
        $this->assertNotNull($change);
        $this->assertSame('Toppings', $change['group']);
        $this->assertSame(2, $change['allowed_max']);
        $this->assertSame(3, $change['chosen']);
    }

    #[Test]
    public function choosing_fewer_than_a_group_requires_blocks_the_cart(): void
    {
        $this->toppings->forceFill(['min_select' => 2])->save();

        $result = $this->validate([$this->small->public_id, $this->olives->public_id]);

        $this->assertFalse($result['orderable']);

        $change = collect($result['changes'])->firstWhere('type', 'modifier_below_minimum');
        $this->assertNotNull($change);
        $this->assertSame(2, $change['required_min']);
        $this->assertSame(1, $change['chosen']);
    }

    #[Test]
    public function a_modifier_from_another_item_is_reported_and_never_priced(): void
    {
        $other = MenuItem::factory()->create([
            'menu_category_id' => $this->pizza->menu_category_id,
            'name' => 'Pasta',
        ]);
        $otherGroup = MenuItemModifierGroup::create([
            'menu_item_id' => $other->id,
            'name' => 'Sauce', 'min_select' => 0, 'max_select' => 1,
        ]);
        $foreign = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $otherGroup->id,
            'name' => 'Free upgrade', 'price_delta_centimes' => -900000,
        ]);

        $result = $this->validate([$this->small->public_id, $foreign->public_id]);

        $this->assertSame(1000000, $result['subtotal_centimes'], 'A foreign discount was applied.');
        $this->assertFalse($result['orderable']);
        $this->assertContains('modifier_unknown', $this->changeTypes($result));
    }

    #[Test]
    public function an_invented_modifier_id_is_reported(): void
    {
        $result = $this->validate([$this->small->public_id, (string) Str::uuid()]);

        $this->assertFalse($result['orderable']);
        $this->assertContains('modifier_unknown', $this->changeTypes($result));
    }

    #[Test]
    public function a_modifier_deleted_since_the_cart_was_built_is_reported(): void
    {
        $chosen = [$this->small->public_id, $this->olives->public_id];

        // The restaurant takes olives off the menu while the cart sits open.
        $this->olives->delete();

        $result = $this->validate($chosen);

        $this->assertFalse($result['orderable']);
        $this->assertContains('modifier_unknown', $this->changeTypes($result));
        $this->assertSame(1000000, $result['subtotal_centimes']);
    }

    #[Test]
    public function the_same_modifier_sent_twice_is_charged_once_and_reported(): void
    {
        $result = $this->validate([
            $this->small->public_id,
            $this->olives->public_id,
            $this->olives->public_id,
        ]);

        // Charged once. A duplicate id must never become a duplicate charge,
        // whatever else happens.
        $this->assertSame(1100000, $result['subtotal_centimes']);
        $this->assertCount(2, $result['lines'][0]['modifiers']);

        $this->assertFalse($result['orderable']);
        $change = collect($result['changes'])->firstWhere('type', 'modifier_duplicated');
        $this->assertNotNull($change);
        $this->assertSame('Toppings', $change['group']);
    }

    #[Test]
    public function a_duplicate_does_not_count_towards_the_group_maximum(): void
    {
        // Two distinct toppings, one of them sent twice: still two choices,
        // so the only complaint should be the duplicate itself.
        $result = $this->validate([
            $this->small->public_id,
            $this->olives->public_id,
            $this->ham->public_id,
            $this->olives->public_id,
        ]);

        $types = $this->changeTypes($result);
        $this->assertContains('modifier_duplicated', $types);
        $this->assertNotContains('modifier_above_maximum', $types);
    }

    // --- Placement -------------------------------------------------------------

    #[Test]
    public function an_order_with_an_invalid_selection_is_refused_by_name(): void
    {
        try {
            $this->orders->place($this->customer, $this->branch, $this->address, [[
                'item_id' => $this->pizza->public_id,
                'quantity' => 1,
                'modifier_ids' => [],
            ]], 'k');

            $this->fail('An order missing a required choice should not be placed.');
        } catch (DomainException $e) {
            $this->assertSame('MODIFIER_SELECTION_INVALID', $e->errorCode->value);
            $this->assertSame('confirm_changes', $e->details['hint']);
        }

        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function placement_never_repairs_a_selection_on_the_customers_behalf(): void
    {
        $other = MenuItem::factory()->create([
            'menu_category_id' => $this->pizza->menu_category_id,
            'name' => 'Pasta',
        ]);
        $otherGroup = MenuItemModifierGroup::create([
            'menu_item_id' => $other->id, 'name' => 'Sauce', 'min_select' => 0, 'max_select' => 1,
        ]);
        $foreign = MenuItemModifier::create([
            'menu_item_modifier_group_id' => $otherGroup->id,
            'name' => 'Free upgrade', 'price_delta_centimes' => -900000,
        ]);

        try {
            $this->orders->place($this->customer, $this->branch, $this->address, [[
                'item_id' => $this->pizza->public_id,
                'quantity' => 1,
                'modifier_ids' => [$this->small->public_id, $foreign->public_id],
            ]], 'k');

            $this->fail('A cart carrying a foreign modifier should not be placed.');
        } catch (DomainException $e) {
            $this->assertSame('MODIFIER_SELECTION_INVALID', $e->errorCode->value);
        }

        // Not placed with the bad option stripped out and not placed with it
        // honoured. Not placed at all.
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function a_corrected_selection_goes_through(): void
    {
        $order = $this->orders->place($this->customer, $this->branch, $this->address, [[
            'item_id' => $this->pizza->public_id,
            'quantity' => 1,
            'modifier_ids' => [$this->large->public_id, $this->olives->public_id],
        ]], 'k');

        $this->assertSame(1500000, $order->subtotal_centimes);
        $this->assertCount(2, $order->items->first()->modifiers);
    }
}
