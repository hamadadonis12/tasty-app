<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Show number": the console shows customers' and drivers' phone numbers
 * masked; the full number needs admin.contact.reveal and every look is
 * audited.
 */
final class PhoneRevealTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create(['name' => 'Grace Ops']);
    }

    private function customer(): Customer
    {
        $user = User::factory()->create(['phone' => '+243891234567']);

        return Customer::factory()->create(['name' => 'Didier Mbuyi', 'phone' => '+243891234567', 'user_id' => $user->id]);
    }

    #[Test]
    public function the_order_page_shows_the_customers_number_masked(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->customer()->id]);

        $page = $this->actingAs($this->admin)->getJson("/api/v1/admin/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.customer.name', 'Didier Mbuyi')
            ->assertJsonPath('data.customer.phone', '••••••••4567');

        $this->assertStringNotContainsString('891234567', (string) $page->getContent());
        $this->assertSame(0, AuditLog::where('action', 'contact.phone_revealed')->count());
    }

    #[Test]
    public function show_number_on_an_order_gives_the_full_number_and_writes_who_whose_and_which_order(): void
    {
        $didier = $this->customer();
        $order = Order::factory()->create(['customer_id' => $didier->id]);

        foreach (range(1, 2) as $_) {
            $this->actingAs($this->admin)->postJson("/api/v1/admin/orders/{$order->public_id}/customer-phone")
                ->assertOk()->assertJsonPath('data.phone', '+243891234567');
        }

        // Every press, not once in ten minutes.
        $entries = AuditLog::where('action', 'contact.phone_revealed')->get();
        $this->assertCount(2, $entries);
        $entry = $entries->first();
        $this->assertSame($this->admin->id, (int) $entry->actor_id);
        $this->assertSame(Customer::class, $entry->subject_type);
        $this->assertSame($didier->id, (int) $entry->subject_id);
        $this->assertEquals(['whose' => 'customer', 'order' => $order->reference], $entry->after);
        $this->assertNotNull($entry->created_at);

        // The number is encrypted at rest (G-71): the audit entry does not copy it.
        $this->assertStringNotContainsString('891234567', (string) json_encode($entry->after));
        $this->assertStringNotContainsString('891234567', (string) DB::table('customers')->where('id', $didier->id)->value('phone'));
    }

    #[Test]
    public function show_number_needs_its_own_permission(): void
    {
        $didier = $this->customer();
        $order = Order::factory()->create(['customer_id' => $didier->id]);
        $driver = Driver::factory()->create();

        // Allowed to see orders and drivers, not to see full numbers.
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(['admin.order.view', 'admin.driver.view']);

        $this->actingAs($viewer)->getJson("/api/v1/admin/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.customer.phone', '••••••••4567');
        $this->actingAs($viewer)->postJson("/api/v1/admin/orders/{$order->public_id}/customer-phone")->assertForbidden();
        $this->actingAs($viewer)->postJson("/api/v1/admin/customers/{$didier->public_id}/phone")->assertForbidden();
        $this->actingAs($viewer)->postJson("/api/v1/admin/drivers/{$driver->public_id}/phone")->assertForbidden();

        // The permission alone is not enough either: the page's own is needed.
        $other = User::factory()->create();
        $other->givePermissionTo('admin.contact.reveal');
        $this->actingAs($other)->postJson("/api/v1/admin/orders/{$order->public_id}/customer-phone")->assertForbidden();
        $this->actingAs($other)->postJson("/api/v1/admin/drivers/{$driver->public_id}/phone")->assertForbidden();

        // And never a GET: a browser or a link preview must not fetch it.
        $this->actingAs($this->admin)->getJson("/api/v1/admin/orders/{$order->public_id}/customer-phone")->assertStatus(405);

        $this->assertSame(0, AuditLog::where('action', 'contact.phone_revealed')->count());
    }

    #[Test]
    public function the_customer_page_masks_the_number_and_show_number_reveals_it_audited(): void
    {
        $didier = $this->customer();

        $this->actingAs($this->admin)->getJson("/api/v1/admin/customers/{$didier->public_id}")->assertOk()
            ->assertJsonPath('data.phone', '••••••••4567');

        $this->actingAs($this->admin)->postJson("/api/v1/admin/customers/{$didier->public_id}/phone")
            ->assertOk()->assertJsonPath('data.phone', '+243891234567');

        $entry = AuditLog::where('action', 'contact.phone_revealed')->sole();
        $this->assertSame($didier->id, (int) $entry->subject_id);
        $this->assertSame(['whose' => 'customer'], $entry->after);
    }

    #[Test]
    public function the_driver_pages_mask_the_number_and_show_number_reveals_it_audited(): void
    {
        $user = User::factory()->create(['phone' => '+243811112222']);
        $driver = Driver::factory()->create(['user_id' => $user->id]);

        $list = $this->actingAs($this->admin)->getJson('/api/v1/admin/drivers')->assertOk();
        $this->assertStringNotContainsString('811112222', (string) $list->getContent());
        $this->actingAs($this->admin)->getJson("/api/v1/admin/drivers/{$driver->public_id}")->assertOk()
            ->assertJsonPath('data.phone', '••••••••2222');

        $this->actingAs($this->admin)->postJson("/api/v1/admin/drivers/{$driver->public_id}/phone")
            ->assertOk()->assertJsonPath('data.phone', '+243811112222');

        $entry = AuditLog::where('action', 'contact.phone_revealed')->sole();
        $this->assertSame(User::class, $entry->subject_type);
        $this->assertSame($user->id, (int) $entry->subject_id);
        $this->assertSame(['whose' => 'driver'], $entry->after);
    }

    #[Test]
    public function nothing_is_written_when_there_is_no_number_or_no_such_order(): void
    {
        $user = User::factory()->create(['phone' => null]);
        $customer = Customer::factory()->create(['phone' => null, 'user_id' => $user->id]);
        $order = Order::factory()->create(['customer_id' => $customer->id]);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/orders/{$order->public_id}/customer-phone")
            ->assertOk()->assertJsonPath('data.phone', null);
        $this->actingAs($this->admin)->postJson('/api/v1/admin/orders/'.fake()->uuid().'/customer-phone')->assertNotFound();

        $this->assertSame(0, AuditLog::where('action', 'contact.phone_revealed')->count());
    }
}
