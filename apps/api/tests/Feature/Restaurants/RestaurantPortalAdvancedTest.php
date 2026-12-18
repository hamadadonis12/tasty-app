<?php

declare(strict_types=1);

namespace Tests\Feature\Restaurants;

use App\Domain\Accounts\Role;
use App\Domain\Menus\Availability;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\BranchMenuItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\OrderItem;
use App\Models\OrderRating;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The restaurant portal's advanced pages, API side: sales report figures and
 * their spreadsheet, answering and reporting reviews, the menu table (many
 * dishes at once, spreadsheet in and out) and dish photos in several sizes.
 */
final class RestaurantPortalAdvancedTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Thursday 3 December, 11:00 in Kinshasa.
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function base(string $path): string
    {
        return '/api/v1/owner/branches/'.$this->branch->public_id.$path;
    }

    private function rating(int $score, ?string $comment, array $overrides = []): OrderRating
    {
        // Placed long before the periods the report tests look at.
        $order = $this->deliveredOrder(['placed_at' => Carbon::parse('2026-09-01 10:00:00', 'UTC')]);

        return OrderRating::factory()->create($overrides + [
            'order_id' => $order->id,
            'customer_id' => $this->customer->id,
            'restaurant_id' => $this->restaurant->id,
            'branch_id' => $this->branch->id,
            'restaurant_score' => $score,
            'comment' => $comment,
            'status' => 'published',
        ]);
    }

    // ----- Sales reports ---------------------------------------------------

    #[Test]
    public function the_report_has_best_dishes_busy_hours_cancellations_ratings_and_a_comparison(): void
    {
        // This period: two delivered orders on Wednesday at 10:xx Kinshasa time, one cancelled.
        $one = $this->deliveredOrder(['placed_at' => Carbon::parse('2026-12-02 09:10:00', 'UTC'), 'total_centimes' => 1000000]);
        $two = $this->deliveredOrder(['placed_at' => Carbon::parse('2026-12-02 09:40:00', 'UTC'), 'total_centimes' => 2000000]);
        $this->deliveredOrder([
            'placed_at' => Carbon::parse('2026-12-02 12:00:00', 'UTC'),
            'status' => OrderStatus::Cancelled,
            'cancellation_code' => CancellationReason::KitchenClosed->value,
        ]);
        foreach ([[$one, 'Lab Classic', 2, 1000000], [$two, 'Lab Classic', 1, 500000], [$two, 'Fries', 3, 1500000]] as [$order, $name, $qty, $total]) {
            OrderItem::create(['order_id' => $order->id, 'menu_item_id' => $this->dish->id, 'name' => $name, 'quantity' => $qty,
                'unit_price_centimes' => intdiv($total, $qty), 'line_total_centimes' => $total]);
        }
        // The period before: one delivered order.
        $this->deliveredOrder(['placed_at' => Carbon::parse('2026-11-28 09:00:00', 'UTC'), 'total_centimes' => 500000]);
        $this->rating(4, 'Good', ['created_at' => Carbon::parse('2026-12-02 11:00:00', 'UTC')]);
        $this->rating(2, null, ['created_at' => Carbon::parse('2026-12-03 08:00:00', 'UTC')]);

        $report = $this->actingAs($this->owner)->getJson($this->base('/reports?from=2026-12-01&to=2026-12-03'))->assertOk()->json('data');

        $this->assertSame(['Fries', 'Lab Classic'], array_column($report['best_dishes'], 'name'));
        $this->assertSame([3, 3], array_column($report['best_dishes'], 'quantity'));

        $this->assertCount(7 * 24, $report['busy_hours']);
        $wednesdayTen = collect($report['busy_hours'])->firstWhere(fn (array $c): bool => $c['day'] === 3 && $c['hour'] === 10);
        $this->assertSame(2, $wednesdayTen['orders']);

        // Sales by hour: the two delivered orders at 10:xx, the cancelled one left out.
        $this->assertCount(24, $report['hourly']);
        $this->assertSame(['hour' => 10, 'orders' => 2, 'revenue_centimes' => 3000000], $report['hourly'][10]);
        $this->assertSame(0, $report['hourly'][13]['orders']);

        // The kitchen: two taken, one refused (kitchen closed).
        $this->assertSame(1, $report['kitchen']['refused']);
        $this->assertSame($report['kitchen']['accepted'] + 1, $report['kitchen']['answered']);

        $this->assertSame(1, collect($report['cancellations'])->sum('count'));
        // Worded for the restaurant, not the customer's "The restaurant had
        // to close." sentence (staging report, S17).
        $this->assertSame('The restaurant had to close', $report['cancellations'][0]['reason']);

        $this->assertSame(3, $report['current']['orders_placed']);
        $this->assertSame(2, $report['current']['orders_delivered']);
        $this->assertSame(1, $report['current']['orders_cancelled']);
        $this->assertSame(3000000, $report['current']['revenue_centimes']);
        $this->assertSame(1500000, $report['current']['average_order_centimes']);
        $this->assertSame(3.0, (float) $report['current']['average_rating']);
        // The three days before 1 December.
        $this->assertStringStartsWith('2026-11-28', $report['previous']['from']);
        $this->assertSame(1, $report['previous']['orders_delivered']);
        $this->assertSame(500000, $report['previous']['revenue_centimes']);

        $week = collect($report['ratings_trend'])->firstWhere('week_of', '2026-11-30');
        $this->assertSame(2, $week['ratings']);
    }

    #[Test]
    public function backwards_or_too_long_report_dates_get_plain_messages_on_the_dates(): void
    {
        // Staging report, S10.
        $this->actingAs($this->owner)->getJson($this->base('/reports?from=2026-12-07&to=2026-12-01'))
            ->assertStatus(422)
            ->assertJsonPath('error.details.to.0', 'The end date must be on or after the start date.');
        $this->actingAs($this->owner)->getJson($this->base('/reports/export?from=2024-01-01&to=2026-12-01'))
            ->assertStatus(422)
            ->assertJsonPath('error.details.to.0', 'Choose a period of one year or less.');
    }

    #[Test]
    public function the_report_downloads_as_a_spreadsheet_with_amounts_in_francs(): void
    {
        $order = $this->deliveredOrder(['placed_at' => Carbon::parse('2026-12-02 09:10:00', 'UTC'), 'total_centimes' => 1250000]);
        OrderItem::create(['order_id' => $order->id, 'menu_item_id' => $this->dish->id, 'name' => '=HYPERLINK("x")', 'quantity' => 1,
            'unit_price_centimes' => 1250000, 'line_total_centimes' => 1250000]);

        $response = $this->actingAs($this->owner)->get($this->base('/reports/export?from=2026-12-01&to=2026-12-03'));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('tastylife-sales-2026-12-01-2026-12-03.csv', (string) $response->headers->get('Content-Disposition'));
        $csv = $response->getContent();
        $this->assertStringContainsString('12500.00', (string) $csv);
        $this->assertStringContainsString('Best dishes', (string) $csv);
        // A dish name never runs as a formula in a spreadsheet.
        $this->assertStringNotContainsString(',=HYPERLINK', (string) $csv);

        // Staff without the reports permission get nothing.
        $staff = $this->staff();
        $this->actingAs($staff)->get($this->base('/reports/export'), ['Accept' => 'application/json'])->assertForbidden();
    }

    // ----- Reviews ---------------------------------------------------------

    #[Test]
    public function an_owner_lists_reviews_and_answers_in_public_with_checks(): void
    {
        $angry = $this->rating(1, 'Cold food');
        $this->rating(5, 'Great');
        $this->rating(4, null);
        $this->rating(3, 'Hidden one', ['status' => 'hidden']);

        $list = $this->actingAs($this->owner)->getJson($this->base('/reviews'))->assertOk();
        $list->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.summary.unanswered', 2)
            ->assertJsonPath('meta.summary.by_score.1', 1);
        $this->actingAs($this->owner)->getJson($this->base('/reviews?filter=unanswered'))->assertJsonCount(2, 'data');
        $this->actingAs($this->owner)->getJson($this->base('/reviews?score=1'))->assertJsonCount(1, 'data');

        // Contact details are refused: the reply is public.
        foreach (['Call us on +243 81 234 5678', 'Write to chef@example.com', 'See www.example.com', 'x'] as $bad) {
            $this->actingAs($this->owner)->putJson($this->base("/reviews/{$angry->public_id}/reply"), ['reply' => $bad])
                ->assertUnprocessable();
        }

        $this->actingAs($this->owner)->putJson($this->base("/reviews/{$angry->public_id}/reply"), ['reply' => 'Sorry, we have changed our packaging.'])
            ->assertOk()->assertJsonPath('data.reply', 'Sorry, we have changed our packaging.');

        // Customers read it under the review, without who wrote the review.
        $public = $this->getJson("/api/v1/customer/restaurants/{$this->restaurant->public_id}/reviews")->assertOk();
        $public->assertJsonCount(2, 'data');
        $answered = collect($public->json('data'))->firstWhere('id', $angry->public_id);
        $this->assertSame('Sorry, we have changed our packaging.', $answered['reply']);
        $this->assertArrayNotHasKey('customer', $answered);

        $this->actingAs($this->owner)->deleteJson($this->base("/reviews/{$angry->public_id}/reply"))->assertOk()->assertJsonPath('data.reply', null);
    }

    #[Test]
    public function an_abusive_review_is_reported_once_and_reaches_the_administrators(): void
    {
        $abusive = $this->rating(1, 'Insults here');

        $this->actingAs($this->owner)->postJson($this->base("/reviews/{$abusive->public_id}/report"), ['reason' => 'not-a-reason'])
            ->assertUnprocessable();
        $this->actingAs($this->owner)->postJson($this->base("/reviews/{$abusive->public_id}/report"), ['reason' => 'abusive', 'note' => 'Insults the cook'])
            ->assertOk()->assertJsonPath('data.reported', true);
        $this->actingAs($this->owner)->postJson($this->base("/reviews/{$abusive->public_id}/report"), ['reason' => 'abusive'])
            ->assertUnprocessable();

        // Still published: a report alone hides nothing.
        $this->assertSame('published', $abusive->fresh()?->getAttribute('status'));

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/v1/admin/ratings?reported=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.report_reason', 'abusive')
            ->assertJsonPath('data.0.report_note', 'Insults the cook');
    }

    #[Test]
    public function another_restaurants_review_cannot_be_answered_and_staff_only_read(): void
    {
        $other = OrderRating::factory()->create(['restaurant_score' => 1, 'comment' => 'x', 'status' => 'published']);
        $this->actingAs($this->owner)->putJson($this->base("/reviews/{$other->public_id}/reply"), ['reply' => 'Hello there'])
            ->assertNotFound();

        $mine = $this->rating(2, 'Slow');
        $staff = $this->staff();
        $staff->givePermissionTo('owner.report.view');
        $this->actingAs($staff)->getJson($this->base('/reviews'))->assertOk();
        $this->actingAs($staff)->putJson($this->base("/reviews/{$mine->public_id}/reply"), ['reply' => 'Hello there'])->assertForbidden();
    }

    // ----- Menu table --------------------------------------------------------

    #[Test]
    public function the_menu_table_checks_every_row_first_and_saves_all_or_nothing(): void
    {
        $sides = MenuCategory::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => 'Sides']);
        $fries = MenuItem::factory()->create(['menu_category_id' => $sides->id, 'name' => 'Fries', 'price_centimes' => 300000]);

        $rows = [
            ['id' => $this->dish->public_id, 'price_centimes' => 900000, 'availability' => 'out_of_stock_until_open'],
            ['id' => $fries->public_id, 'category_id' => $this->category->public_id],
        ];

        $preview = $this->actingAs($this->owner)->patchJson($this->base('/menu/bulk'), ['items' => $rows, 'dry_run' => true], ['Idempotency-Key' => 'b-1'])
            ->assertOk()->assertJsonPath('data.valid', true)->assertJsonPath('data.summary.update', 2)->assertJsonPath('data.saved', 0);
        $this->assertSame([850000, 900000], $preview->json('data.rows.0.changes.price_centimes'));
        $this->assertSame(850000, (int) $this->dish->fresh()?->price_centimes);

        // One bad row: nothing is saved.
        $bad = [...$rows, ['id' => $fries->public_id, 'price_centimes' => -5]];
        $this->actingAs($this->owner)->patchJson($this->base('/menu/bulk'), ['items' => $bad], ['Idempotency-Key' => 'b-2'])
            ->assertUnprocessable();
        $this->assertSame(850000, (int) $this->dish->fresh()?->price_centimes);

        $this->actingAs($this->owner)->patchJson($this->base('/menu/bulk'), ['items' => $rows], ['Idempotency-Key' => 'b-3'])
            ->assertOk()->assertJsonPath('data.saved', 2);
        $this->assertSame(900000, (int) $this->dish->fresh()?->price_centimes);
        $this->assertSame($this->category->id, (int) $fries->fresh()?->menu_category_id);
        $this->assertSame(Availability::OutOfStockUntilOpen, BranchMenuItem::where('branch_id', $this->branch->id)
            ->where('menu_item_id', $this->dish->id)->first()?->availability);
    }

    #[Test]
    public function staff_may_change_availability_in_the_table_but_not_prices(): void
    {
        $staff = $this->staff();

        $this->actingAs($staff)->patchJson($this->base('/menu/bulk'), ['items' => [['id' => $this->dish->public_id, 'price_centimes' => 1]]], ['Idempotency-Key' => 's-1'])
            ->assertUnprocessable();
        $this->actingAs($staff)->patchJson($this->base('/menu/bulk'), ['items' => [['id' => $this->dish->public_id, 'availability' => 'hidden']]], ['Idempotency-Key' => 's-2'])
            ->assertOk()->assertJsonPath('data.saved', 1);
    }

    #[Test]
    public function the_menu_goes_out_as_a_spreadsheet_and_comes_back_with_a_row_by_row_check(): void
    {
        $csv = (string) $this->actingAs($this->owner)->get($this->base('/menu/export'))->assertOk()->getContent();
        $this->assertStringContainsString('id,category,name,price,availability,description', $csv);
        $this->assertStringContainsString($this->dish->public_id.',Burgers,"Lab Classic",8500.00,available', str_replace('Lab Classic,', '"Lab Classic",', $csv));

        // Edited in a spreadsheet: semicolons, a price with a comma, a new dish and a mistake.
        $edited = "\u{FEFF}id;category;name;price;availability;description\n"
            ."{$this->dish->public_id};Burgers;Lab Classic;9000,50;available;\n"
            .";Burgers;Lab Double;12000;available;Two patties\n"
            .";Desserts;Cake;3000;available;\n";

        $file = UploadedFile::fake()->createWithContent('menu.csv', $edited);
        $check = $this->actingAs($this->owner)->post($this->base('/menu/import'), ['file' => $file, 'dry_run' => '1'],
            ['Accept' => 'application/json', 'Idempotency-Key' => 'i-1'])->assertOk();
        $check->assertJsonPath('data.valid', false)
            ->assertJsonPath('data.summary.update', 1)
            ->assertJsonPath('data.summary.create', 1)
            ->assertJsonPath('data.summary.problems', 1)
            ->assertJsonPath('data.rows.2.row', 4);
        $this->assertStringContainsString('Desserts', $check->json('data.rows.2.errors.0'));

        $fixed = UploadedFile::fake()->createWithContent('menu.csv', str_replace(";Desserts;Cake;3000;available;\n", '', $edited));
        $this->actingAs($this->owner)->post($this->base('/menu/import'), ['file' => $fixed], ['Accept' => 'application/json', 'Idempotency-Key' => 'i-2'])
            ->assertOk()->assertJsonPath('data.saved', 2);
        $this->assertSame(900050, (int) $this->dish->fresh()?->price_centimes);
        $this->assertTrue(MenuItem::where('name', 'Lab Double')->where('price_centimes', 1200000)->where('menu_category_id', $this->category->id)->exists());
    }

    #[Test]
    public function an_import_refuses_dish_names_a_spreadsheet_would_run_as_a_formula(): void
    {
        // Staging report, S6.
        $edited = "id,category,name,price,availability,description\n"
            .',Burgers,"=HYPERLINK(""http://evil.example"",""Click"")",5000,available,'."\n"
            .",Burgers,@SUM(A1),5000,available,\n"
            .",Burgers,Safe dish,5000,available,+cmd|' /C calc'!A0\n";

        $file = UploadedFile::fake()->createWithContent('menu.csv', $edited);
        $check = $this->actingAs($this->owner)->post($this->base('/menu/import'), ['file' => $file, 'dry_run' => '1'],
            ['Accept' => 'application/json', 'Idempotency-Key' => 'f-1'])->assertOk();
        $check->assertJsonPath('data.valid', false)->assertJsonPath('data.summary.problems', 3);
        $this->assertStringContainsString('formula', (string) $check->json('data.rows.0.errors.0'));
        $this->assertStringContainsString('formula', (string) $check->json('data.rows.1.errors.0'));
        $this->assertStringContainsString('formula', (string) $check->json('data.rows.2.errors.0'));

        // A dish already called like that (from before this check) exports
        // as plain text and comes back unchanged, not refused.
        $this->dish->forceFill(['name' => '=1+1'])->save();
        $csv = (string) $this->actingAs($this->owner)->get($this->base('/menu/export'))->assertOk()->getContent();
        $this->assertStringContainsString(",'=1+1,", $csv);
        $again = UploadedFile::fake()->createWithContent('menu.csv', $csv);
        $this->actingAs($this->owner)->post($this->base('/menu/import'), ['file' => $again, 'dry_run' => '1'],
            ['Accept' => 'application/json', 'Idempotency-Key' => 'f-2'])->assertOk()
            ->assertJsonPath('data.valid', true)->assertJsonPath('data.summary.unchanged', 1);
    }

    // ----- Dish photos ---------------------------------------------------------

    #[Test]
    public function a_dish_photo_is_resized_into_a_square_thumbnail_and_a_medium_copy(): void
    {
        Storage::fake('menu_images');

        $small = $this->jpeg(300, 200);
        $this->actingAs($this->owner)->post($this->base("/menu/items/{$this->dish->public_id}/image"), ['image' => $small], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        $this->actingAs($this->owner)->post($this->base("/menu/items/{$this->dish->public_id}/image"), ['image' => $this->jpeg(1600, 1000)], ['Accept' => 'application/json'])
            ->assertSuccessful();

        $variants = (array) $this->dish->fresh()?->getAttribute('image_variants');
        $thumb = getimagesizefromstring((string) Storage::disk('menu_images')->get($variants['thumb']));
        $medium = getimagesizefromstring((string) Storage::disk('menu_images')->get($variants['medium']));
        $this->assertSame([400, 400], [$thumb[0] ?? 0, $thumb[1] ?? 0]);
        $this->assertSame([800, 500], [$medium[0] ?? 0, $medium[1] ?? 0]);

        // Replaced: the old copies go with the old photo.
        $this->actingAs($this->owner)->post($this->base("/menu/items/{$this->dish->public_id}/image"), ['image' => $this->jpeg(1200, 1200)], ['Accept' => 'application/json'])
            ->assertSuccessful();
        Storage::disk('menu_images')->assertMissing($variants['thumb']);
        Storage::disk('menu_images')->assertMissing($variants['medium']);
    }

    #[Test]
    public function a_dish_photo_can_be_removed_with_its_copies(): void
    {
        // Staging report, S15.
        Storage::fake('menu_images');
        $this->actingAs($this->owner)->post($this->base("/menu/items/{$this->dish->public_id}/image"), ['image' => $this->jpeg(1600, 1000)], ['Accept' => 'application/json'])
            ->assertSuccessful();
        $dish = $this->dish->fresh();
        $files = [(string) $dish?->image_path, ...array_values((array) $dish?->getAttribute('image_variants'))];

        $this->actingAs($this->owner)->deleteJson($this->base("/menu/items/{$this->dish->public_id}/image"))
            ->assertOk()->assertJsonPath('data.image_url', null);

        $this->assertNull($this->dish->fresh()?->image_path);
        foreach ($files as $file) {
            Storage::disk('menu_images')->assertMissing($file);
        }
        $this->assertSame(1, AuditLog::where('action', 'menu.item_photo_removed')->count());

        // Staff who only mark stock cannot.
        $this->actingAs($this->staff())->deleteJson($this->base("/menu/items/{$this->dish->public_id}/image"))->assertForbidden();
    }

    private function jpeg(int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 120, 40));
        ob_start();
        imagejpeg($image);
        $path = tempnam(sys_get_temp_dir(), 'dish').'.jpg';
        file_put_contents($path, (string) ob_get_clean());

        return new UploadedFile($path, 'dish.jpg', 'image/jpeg', null, true);
    }

    private function staff(): User
    {
        $staff = User::factory()->withRole(Role::RestaurantStaff)->create();
        $link = RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);
        $link->branches()->sync([$this->branch->id]);

        return $staff;
    }
}
