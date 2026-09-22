<?php

declare(strict_types=1);

namespace Tests\Feature\Menus;

use App\Application\Menus\AvailabilityService;
use App\Domain\Menus\Availability;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private AvailabilityService $service;

    private Branch $gombe;

    private Branch $limete;

    private MenuItem $burger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(AvailabilityService::class);

        // Monday 2026-09-21, 20:00 local (19:00 UTC) - mid-evening service.
        Carbon::setTestNow(Carbon::parse('2026-09-21 19:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->gombe = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);
        $this->limete = Branch::factory()->inLimete()->create([
            'restaurant_id' => $restaurant->id, 'name' => 'Limete',
        ]);

        foreach ([$this->gombe, $this->limete] as $branch) {
            foreach (range(0, 6) as $weekday) {
                BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')
                    ->create(['branch_id' => $branch->id]);
            }
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create([
            'menu_category_id' => $category->id, 'name' => 'Lab Classic',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function an_item_is_orderable_by_default(): void
    {
        $setting = $this->service->set($this->gombe, $this->burger, Availability::Available);

        $this->assertTrue($setting->isOrderable());
        $this->assertNull($setting->out_of_stock_until);
    }

    #[Test]
    public function out_of_stock_until_open_holds_the_item_until_the_next_opening(): void
    {
        $setting = $this->service->set($this->gombe, $this->burger, Availability::OutOfStockUntilOpen);

        $this->assertFalse($setting->isOrderable());

        // 20:00 Monday, so the hold runs to 08:00 Tuesday local = 07:00 UTC.
        $this->assertSame('2026-09-22 07:00', $setting->out_of_stock_until->utc()->format('Y-m-d H:i'));
    }

    #[Test]
    public function the_hold_lifts_by_itself_once_the_branch_has_reopened(): void
    {
        $setting = $this->service->set($this->gombe, $this->burger, Availability::OutOfStockUntilOpen);

        $this->assertFalse($setting->isOrderable());

        // Tuesday morning, after opening. Nobody has touched the item.
        Carbon::setTestNow(Carbon::parse('2026-09-22 08:00:00', 'UTC'));

        // An owner who runs out of buns at 20:00 should not have to remember
        // to switch the item back on at 08:00.
        $this->assertTrue($setting->fresh()->isOrderable());
        $this->assertSame(Availability::Available, $setting->fresh()->effectiveAvailability());
    }

    #[Test]
    public function the_deadline_is_pinned_at_the_moment_of_the_decision(): void
    {
        $setting = $this->service->set($this->gombe, $this->burger, Availability::OutOfStockUntilOpen);
        $pinned = $setting->out_of_stock_until->copy();

        // The owner later edits next week's hours. That must not move when
        // tonight's sold-out burger comes back.
        $this->gombe->hours()->update(['opens_at' => '11:00:00']);

        $this->assertTrue($pinned->equalTo($setting->fresh()->out_of_stock_until));
    }

    #[Test]
    public function a_branch_closed_indefinitely_holds_the_item_with_no_deadline(): void
    {
        BranchClosure::factory()->indefinite()->create([
            'branch_id' => $this->gombe->id,
            'starts_at' => now()->subHour(),
            'reason' => 'Flooded kitchen',
        ]);

        $setting = $this->service->set($this->gombe->fresh(), $this->burger, Availability::OutOfStockUntilOpen);

        // Null, and still not orderable. "Until next opening" against a branch
        // with no next opening must mean "not yet", never "right away".
        $this->assertNull($setting->out_of_stock_until);
        $this->assertFalse($setting->isOrderable());
    }

    #[Test]
    public function availability_is_per_branch(): void
    {
        $this->service->set($this->gombe, $this->burger, Availability::OutOfStockUntilOpen);
        $limeteSetting = $this->service->set($this->limete, $this->burger, Availability::Available);

        // The same burger, sold out in Gombe and on the shelf in Limete.
        $this->assertFalse(
            $this->burger->branchSettings()->where('branch_id', $this->gombe->id)->first()->isOrderable()
        );
        $this->assertTrue($limeteSetting->isOrderable());
    }

    #[Test]
    public function a_hidden_item_is_neither_orderable_nor_shown(): void
    {
        $setting = $this->service->set($this->gombe, $this->burger, Availability::Hidden);

        $this->assertFalse($setting->isOrderable());
        $this->assertFalse($setting->availability->isVisibleToCustomers());

        // Unlike the out-of-stock hold, this one does not expire on its own.
        Carbon::setTestNow(Carbon::parse('2026-09-30 09:00:00', 'UTC'));
        $this->assertFalse($setting->fresh()->isOrderable());
    }

    #[Test]
    public function an_out_of_stock_item_is_still_visible_to_customers(): void
    {
        $setting = $this->service->set($this->gombe, $this->burger, Availability::OutOfStockUntilOpen);

        // Shown and marked unavailable, rather than vanishing - a regular who
        // came for that burger should learn it is sold out, not that it never
        // existed.
        $this->assertTrue($setting->availability->isVisibleToCustomers());
    }

    #[Test]
    public function zero_stock_makes_an_available_item_unorderable(): void
    {
        $this->service->set($this->gombe, $this->burger, Availability::Available);
        $setting = $this->service->setStock($this->gombe, $this->burger, 0, 3);

        $this->assertSame(Availability::Available, $setting->availability);
        $this->assertFalse($setting->isOrderable());
    }

    #[Test]
    public function an_uncounted_item_is_orderable(): void
    {
        $setting = $this->service->setStock($this->gombe, $this->burger, null);

        // A null count means the branch does not track this item, not that it
        // has none of it.
        $this->assertTrue($setting->isOrderable());
    }

    #[Test]
    public function low_stock_is_reported_at_and_below_the_threshold(): void
    {
        $setting = $this->service->setStock($this->gombe, $this->burger, 4, 3);
        $this->assertFalse($setting->isLowOnStock());

        $this->assertTrue($this->service->setStock($this->gombe, $this->burger, 3)->isLowOnStock());
        $this->assertTrue($this->service->setStock($this->gombe, $this->burger, 1)->isLowOnStock());
    }

    #[Test]
    public function switching_back_to_available_clears_the_hold(): void
    {
        $this->service->set($this->gombe, $this->burger, Availability::OutOfStockUntilOpen);
        $setting = $this->service->set($this->gombe, $this->burger, Availability::Available);

        // This is the Undo path. It has to leave no residue.
        $this->assertNull($setting->out_of_stock_until);
        $this->assertTrue($setting->isOrderable());
    }
}
