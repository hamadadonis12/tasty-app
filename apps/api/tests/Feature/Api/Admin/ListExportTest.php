<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Reporting\Exports\CsvFile;
use App\Domain\Orders\OrderStatus;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The admin lists as spreadsheet files (tracker G-129).
 */
final class ListExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
    }

    /** @return list<list<string>> */
    private function rows(string $csv, string $separator = ','): array
    {
        $this->assertStringStartsWith(CsvFile::BOM, $csv, 'Excel needs the byte order mark to read UTF-8.');
        $lines = preg_split("/\r\n/", substr($csv, strlen(CsvFile::BOM)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn (string $line): array => str_getcsv($line, $separator, '"', ''), $lines);
    }

    private function download(string $path)
    {
        return $this->actingAs($this->admin)->withHeader('Accept-Language', 'en')->get('/api/v1/admin/exports/'.$path);
    }

    #[Test]
    public function orders_come_out_with_the_list_pages_filters_and_on_the_record(): void
    {
        $today = now('Africa/Kinshasa')->toDateString();
        $delivered = Order::factory()->create(['status' => OrderStatus::Delivered, 'delivered_at' => now()]);
        Order::factory()->create(['status' => OrderStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_code' => 'no_driver']);
        Order::factory()->create(['status' => OrderStatus::Delivered, 'created_at' => now()->subDays(10)]);

        $response = $this->download("orders?from={$today}&to={$today}&status=delivered");
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=tastylife-orders-', (string) $response->headers->get('Content-Disposition'));

        $rows = $this->rows($response->streamedContent());
        $this->assertCount(2, $rows, 'A heading and the one delivered order of today.');
        $this->assertSame('Reference', $rows[0][0]);
        $this->assertSame($delivered->reference, $rows[1][0]);
        $this->assertContains('11000.00', $rows[1], 'Amounts are plain numbers in the currency, not centimes.');
        // No phone numbers unless asked for (NF-169).
        $this->assertNotContains('Customer phone', $rows[0]);
        $this->assertNotContains($delivered->customer->phone, $rows[1]);

        $audit = AuditLog::where('action', 'export.downloaded')->sole();
        $this->assertSame('orders', $audit->after['list']);
        $this->assertSame('delivered', $audit->after['filters']['status']);
        $this->assertFalse($audit->after['with_contacts']);
    }

    #[Test]
    public function customer_phones_and_emails_come_out_only_when_asked_for_by_someone_allowed(): void
    {
        // PR #60 review, NF-169.
        $today = now('Africa/Kinshasa')->toDateString();
        $order = Order::factory()->create();
        $phone = $order->customer->phone;
        Customer::whereKey($order->customer_id)->update(['email' => 'didier@example.cd', 'name' => 'Didier Mbuyi']);

        $rows = $this->rows($this->download("orders?from={$today}&to={$today}&contacts=1")->assertOk()->streamedContent());
        $this->assertSame('Customer phone', $rows[0][6]);
        $this->assertSame($phone, $rows[1][6], 'Phones without an apostrophe.');
        $this->assertTrue(AuditLog::where('action', 'export.downloaded')->latest('id')->first()->after['with_contacts']);

        $rows = $this->rows($this->download('customers?q=didier&contacts=1')->assertOk()->streamedContent());
        $this->assertSame(['Name', 'Phone', 'Email'], array_slice($rows[0], 0, 3));
        $this->assertSame('didier@example.cd', $rows[1][2]);
        $rows = $this->rows($this->download('customers?q=didier')->assertOk()->streamedContent());
        $this->assertNotContains('didier@example.cd', $rows[1]);
        $this->assertNotContains('Email', $rows[0]);

        // Orders and downloads, given one by one, do not bring phone numbers.
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(['admin.order.view', 'admin.data.export']);
        $this->forgetAuthenticatedUser();
        $this->actingAs($viewer)->get("/api/v1/admin/exports/orders?from={$today}&to={$today}&contacts=1")->assertForbidden();
        $this->actingAs($viewer)->get("/api/v1/admin/exports/orders?from={$today}&to={$today}")->assertOk();
    }

    #[Test]
    public function text_a_spreadsheet_would_run_is_written_as_plain_text(): void
    {
        $customer = Customer::factory()->create(['name' => '=HYPERLINK("http://evil.example","Click")']);
        Order::factory()->create(['customer_id' => $customer->id]);
        $today = now('Africa/Kinshasa')->toDateString();

        $rows = $this->rows($this->download("orders?from={$today}&to={$today}")->streamedContent());

        $this->assertSame('\'=HYPERLINK("http://evil.example","Click")', $rows[1][5]);
        $this->assertSame("'+1+1", CsvFile::neutralise('+1+1'));
        // A phone number stays as it is (review L2); a plus with anything else does not.
        $this->assertSame('+243891234567', CsvFile::neutralise('+243891234567'));
        $this->assertSame("'+243891234567+1", CsvFile::neutralise('+243891234567+1'));
        $this->assertSame("'+12", CsvFile::neutralise('+12'));
        $this->assertSame("'@SUM(A1)", CsvFile::neutralise('@SUM(A1)'));
        $this->assertSame("'  =1+1", CsvFile::neutralise('  =1+1'));
        $this->assertSame('Mbuyi Kabengélé', CsvFile::neutralise('Mbuyi Kabengélé'));
    }

    #[Test]
    public function a_cancellation_is_explained_in_staff_words(): void
    {
        // Review L3: the same wording as the business figures page.
        Order::factory()->create(['status' => OrderStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_code' => 'no_driver']);
        $today = now('Africa/Kinshasa')->toDateString();

        $rows = $this->rows($this->download("orders?from={$today}&to={$today}")->streamedContent());

        $this->assertSame('No driver was available', end($rows[1]));
    }

    #[Test]
    public function a_french_spreadsheet_gets_semicolons_and_decimal_commas(): void
    {
        Order::factory()->create();
        $today = now('Africa/Kinshasa')->toDateString();

        $rows = $this->rows($this->download("orders?from={$today}&to={$today}&separator=semicolon")->streamedContent(), ';');

        $this->assertCount(2, $rows);
        $this->assertContains('11000,00', $rows[1]);
    }

    #[Test]
    public function orders_and_deliveries_need_a_period_of_at_most_ninety_two_days(): void
    {
        $this->download('orders')->assertStatus(422);
        $this->download('deliveries?from=2026-01-01&to=2026-06-30')->assertStatus(422);
        $this->download('orders?from=2026-01-01&to=2026-04-02')->assertOk();
        $this->download('customers?from=2024-01-01&to=2026-01-01')->assertStatus(422);
        $this->assertSame(1, AuditLog::where('action', 'export.downloaded')->count());
    }

    #[Test]
    public function every_list_can_be_downloaded(): void
    {
        $order = Order::factory()->create();
        Delivery::query()->create([
            'order_id' => $order->id, 'stage' => 'offerPending', 'branch_h3' => '8a2a1072b59ffff', 'customer_h3' => '8a2a1072b59ffff', 'payout_centimes' => 150000,
        ]);
        Driver::factory()->approved()->create();
        Restaurant::factory()->create(['name' => 'Chez Mama']);
        Customer::factory()->create(['name' => 'Mbuyi Kabengélé']);
        $today = now('Africa/Kinshasa')->toDateString();

        foreach ([
            "deliveries?from={$today}&to={$today}" => 1,
            'drivers' => 1,
            'restaurants?search=mama' => 1,
            'customers?q=kabeng' => 1,
        ] as $path => $count) {
            $rows = $this->rows($this->download($path)->assertOk()->streamedContent());
            $this->assertCount(1 + $count, $rows, $path);
        }
    }

    #[Test]
    public function downloading_needs_its_own_permission_as_well_as_the_lists(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('admin.order.view');

        $this->actingAs($viewer)->get('/api/v1/admin/exports/orders?from=2026-01-01&to=2026-01-02')->assertForbidden();

        $viewer->givePermissionTo('admin.data.export');
        $this->forgetAuthenticatedUser();
        $this->actingAs($viewer->fresh())->get('/api/v1/admin/exports/orders?from=2026-01-01&to=2026-01-02')->assertOk();
        // Seeing orders is not seeing drivers.
        $this->actingAs($viewer->fresh())->get('/api/v1/admin/exports/drivers')->assertForbidden();
    }
}
