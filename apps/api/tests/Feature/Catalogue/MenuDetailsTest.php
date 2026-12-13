<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CartValidator;
use App\Application\Customers\CatalogueCache;
use App\Application\Customers\OrderPlacement;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\BranchMenuItem;
use App\Models\MenuCombo;
use App\Models\MenuItem;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Serving times, allergens, photos and combos (audit G-125).
 */
final class MenuDetailsTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private MenuItem $fries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('menu_images');
        // Thursday 10:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->buildShop();
        $this->fries = MenuItem::factory()->create(['menu_category_id' => $this->category->id, 'name' => 'Fries', 'price_centimes' => 300000, 'position' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function owner(string $method, string $path, array $body = []): TestResponse
    {
        return $this->actingAs($this->owner)->json($method, "/api/v1/owner/branches/{$this->branch->public_id}/menu/{$path}", $body);
    }

    private function menu(): TestResponse
    {
        app(CatalogueCache::class)->bump();

        return $this->getJson("/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    private function photo(): UploadedFile
    {
        $image = imagecreatetruecolor(40, 30);
        $path = tempnam(sys_get_temp_dir(), 'dish').'.jpg';
        imagejpeg($image, $path);

        return new UploadedFile($path, 'dish.jpg', 'image/jpeg', null, true);
    }

    #[Test]
    public function a_breakfast_category_is_only_sold_at_breakfast(): void
    {
        $this->owner('PUT', "categories/{$this->category->public_id}/serving-times", [
            'windows' => [['weekday' => 3, 'starts_at' => '06:00', 'ends_at' => '09:30']],
        ])->assertOk()->assertJsonPath('data.serving_times.0.ends_at', '09:30');

        // 10:00 local: past breakfast.
        $this->menu()
            ->assertJsonPath('data.categories.0.serving_times.0.starts_at', '06:00')
            ->assertJsonPath('data.categories.0.items.0.available', false)
            ->assertJsonPath('data.categories.0.items.0.served_now', false);

        try {
            app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), [
                ['item_id' => $this->dish->public_id, 'quantity' => 1],
                ['item_id' => $this->fries->public_id, 'quantity' => 1],
            ], ...self::HOME);
            $this->fail('Breakfast dishes were priced at ten o\'clock.');
        } catch (DomainException $e) {
            $this->assertSame('unavailable', $e->details['changes'][0]['type']);
        }

        // A dish with its own window overrides the category's: fries all morning.
        $this->owner('PUT', "items/{$this->fries->public_id}/serving-times", [
            'windows' => [['weekday' => 3, 'starts_at' => '06:00', 'ends_at' => '12:00']],
        ])->assertOk();
        $quote = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), [
            ['item_id' => $this->fries->public_id, 'quantity' => 1],
        ], ...self::HOME);
        $this->assertTrue($quote['orderable']);

        // An empty list means all day again.
        $this->owner('PUT', "categories/{$this->category->public_id}/serving-times", ['windows' => []])->assertOk();
        $this->menu()->assertJsonPath('data.categories.0.items.0.available', true);
    }

    #[Test]
    public function a_window_must_end_after_it_starts_and_staff_cannot_set_one(): void
    {
        $this->owner('PUT', "categories/{$this->category->public_id}/serving-times", [
            'windows' => [['weekday' => 1, 'starts_at' => '11:00', 'ends_at' => '10:00']],
        ])->assertStatus(422);

        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);
        $this->actingAs($staff)->putJson("/api/v1/owner/branches/{$this->branch->public_id}/menu/categories/{$this->category->public_id}/serving-times", ['windows' => []])
            ->assertForbidden();
    }

    #[Test]
    public function allergens_and_dietary_marks_are_codes_shown_in_the_readers_language(): void
    {
        $this->owner('PATCH', "items/{$this->dish->public_id}", ['allergens' => ['gluten', 'milk', 'gluten'], 'dietary' => ['halal']])
            ->assertOk()->assertJsonPath('data.allergens.0.code', 'gluten');
        $this->assertSame(['gluten', 'milk'], $this->dish->fresh()->allergens);

        $this->owner('PATCH', "items/{$this->dish->public_id}", ['allergens' => ['glue']])->assertStatus(422);

        app(CatalogueCache::class)->bump();
        $this->getJson("/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1], ['Accept-Language' => 'fr'])
            ->assertOk()
            ->assertJsonPath('data.categories.0.items.0.allergens.1.label', 'Lait')
            ->assertJsonPath('data.categories.0.items.0.dietary.0.code', 'halal');
    }

    #[Test]
    public function a_dish_can_have_several_photos_up_to_a_limit(): void
    {
        $first = $this->owner('POST', "items/{$this->dish->public_id}/photos", ['image' => $this->photo()])->assertCreated()->json('data.id');
        for ($i = 1; $i < 6; $i++) {
            $this->owner('POST', "items/{$this->dish->public_id}/photos", ['image' => $this->photo()])->assertCreated();
        }
        $this->owner('POST', "items/{$this->dish->public_id}/photos", ['image' => $this->photo()])->assertStatus(422);

        $this->menu()->assertJsonCount(6, 'data.categories.0.items.0.photos');

        $path = $this->dish->photos()->where('public_id', $first)->value('path');
        $this->owner('DELETE', "photos/{$first}")->assertNoContent();
        Storage::disk('menu_images')->assertMissing($path);
        $this->assertSame(5, $this->dish->photos()->count());
    }

    #[Test]
    public function a_combo_is_charged_its_bundle_price_and_takes_stock_from_its_dishes(): void
    {
        $comboId = $this->owner('POST', 'combos', [
            'name' => 'Lunch deal', 'price_centimes' => 1000000,
            'items' => [['item_id' => $this->dish->public_id], ['item_id' => $this->fries->public_id, 'quantity' => 2]],
        ])->assertCreated()->assertJsonCount(2, 'data.items')->json('data.id');

        $this->menu()->assertJsonPath('data.combos.0.price_centimes', 1000000)->assertJsonPath('data.combos.0.items.1.quantity', 2);

        BranchMenuItem::create(['branch_id' => $this->branch->id, 'menu_item_id' => $this->fries->id, 'availability' => 'available', 'stock_count' => 5]);

        $lines = [['combo_id' => $comboId, 'quantity' => 2]];
        $quote = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $lines, ...self::HOME);
        $this->assertSame(2000000, $quote['subtotal_centimes']);

        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $lines, 'combo-1',
            clientTotalCentimes: $quote['total_centimes']);

        $this->assertSame(2000000, $order->subtotal_centimes);
        $this->assertSame('Lunch deal', $order->items->first()->name);
        $this->assertCount(2, $order->items->first()->components);
        // Two combos, two fries each: four of five gone.
        $this->assertSame(1, BranchMenuItem::where('menu_item_id', $this->fries->id)->value('stock_count'));

        // Not enough left for another.
        try {
            app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), [['combo_id' => $comboId, 'quantity' => 1]], ...self::HOME);
            $this->fail('A combo was priced with too few fries left.');
        } catch (DomainException $e) {
            $this->assertSame('unavailable', $e->details['changes'][0]['type']);
        }

        // Cancelling returns the fries.
        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'test', CancellationReason::CustomerCancelled);
        $this->assertSame(5, BranchMenuItem::where('menu_item_id', $this->fries->id)->value('stock_count'));
    }

    #[Test]
    public function a_combo_must_cost_less_than_its_dishes_unless_the_owner_confirms(): void
    {
        // Staging report, S4: dish 8 500 FC + two fries at 3 000 FC = 14 500 FC.
        $items = [['item_id' => $this->dish->public_id], ['item_id' => $this->fries->public_id, 'quantity' => 2]];

        $this->owner('POST', 'combos', ['name' => 'Dear deal', 'price_centimes' => 1450000, 'items' => $items])
            ->assertStatus(422)
            ->assertJsonPath('error.details.price_centimes.0', 'The dishes in this combo cost 14 500 FC bought separately. Set a lower price so the combo saves the customer money, or confirm that it saves nothing.')
            ->assertJsonPath('error.details.separate_price_centimes', 1450000);
        $this->assertSame(0, MenuCombo::count());

        $id = $this->owner('POST', 'combos', ['name' => 'Deal', 'price_centimes' => 1000000, 'items' => $items])
            ->assertCreated()
            ->assertJsonPath('data.separate_price_centimes', 1450000)
            ->assertJsonPath('data.saving_centimes', 450000)
            ->json('data.id');

        // Raising the price above the dishes is refused too, then allowed when confirmed.
        $this->owner('PATCH', "combos/{$id}", ['price_centimes' => 9000000])->assertStatus(422);
        $this->owner('PATCH', "combos/{$id}", ['price_centimes' => 1450000, 'confirm_no_saving' => true])->assertOk()
            ->assertJsonPath('data.saving_centimes', 0);
        $this->owner('PATCH', "combos/{$id}", ['price_centimes' => 1000000])->assertOk();

        // The customer's menu carries the comparison at this branch's prices.
        BranchMenuItem::create(['branch_id' => $this->branch->id, 'menu_item_id' => $this->fries->id, 'availability' => 'available', 'price_centimes' => 400000]);
        $this->menu()
            ->assertJsonPath('data.combos.0.price_centimes', 1000000)
            ->assertJsonPath('data.combos.0.separate_price_centimes', 1650000)
            ->assertJsonPath('data.combos.0.saving_centimes', 650000);
    }

    #[Test]
    public function a_combo_needs_two_dishes_from_this_restaurant(): void
    {
        $this->owner('POST', 'combos', ['name' => 'Solo', 'price_centimes' => 100, 'items' => [['item_id' => $this->dish->public_id]]])
            ->assertStatus(422);

        $elsewhere = MenuItem::factory()->create();
        $this->owner('POST', 'combos', ['name' => 'Stolen', 'price_centimes' => 100, 'items' => [
            ['item_id' => $this->dish->public_id], ['item_id' => $elsewhere->public_id],
        ]])->assertNotFound();
        $this->assertSame(0, MenuCombo::count());
    }

    #[Test]
    public function a_combo_with_a_sold_out_dish_cannot_be_ordered(): void
    {
        $comboId = $this->owner('POST', 'combos', [
            'name' => 'Deal', 'price_centimes' => 900000,
            'items' => [['item_id' => $this->dish->public_id], ['item_id' => $this->fries->public_id]],
        ])->json('data.id');
        BranchMenuItem::create(['branch_id' => $this->branch->id, 'menu_item_id' => $this->dish->id, 'availability' => 'out_of_stock_until_open']);

        try {
            app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), [['combo_id' => $comboId, 'quantity' => 1]], ...self::HOME);
            $this->fail('A combo with a sold-out dish was priced.');
        } catch (DomainException $e) {
            $this->assertSame('unavailable', $e->details['changes'][0]['type']);
        }
    }

    #[Test]
    public function a_combo_line_goes_through_the_order_endpoint(): void
    {
        $comboId = $this->owner('POST', 'combos', [
            'name' => 'Deal', 'price_centimes' => 900000,
            'items' => [['item_id' => $this->dish->public_id], ['item_id' => $this->fries->public_id]],
        ])->json('data.id');

        $this->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id, 'lat' => self::HOME[0], 'lng' => self::HOME[1],
            'lines' => [['combo_id' => $comboId, 'quantity' => 1]],
        ])->assertOk()
            ->assertJsonPath('data.subtotal_centimes', 900000)
            ->assertJsonPath('data.currency', 'CDF')
            ->assertJsonPath('data.lines.0.components.1.name', 'Fries');
    }
}
