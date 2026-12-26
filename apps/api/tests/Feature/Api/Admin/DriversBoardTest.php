<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Domain\Deliveries\DeliveryStage;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\FleetPartner;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Drivers and delivery companies on one page (portal redesign). */
final class DriversBoardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_companies_and_each_drivers_state_rating_and_cash(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $company = FleetPartner::factory()->create(['name' => 'Kin Express', 'status' => 'active']);
        $busy = Driver::factory()->readyInGombe()->create(['fleet_partner_id' => $company->id, 'managed_by' => 'fleet', 'rating_count' => 2, 'rating_total' => 9]);
        Delivery::factory()->forOrder(Order::factory()->ready()->create())->carriedBy($busy, DeliveryStage::ToCustomer)->create();
        $free = Driver::factory()->readyInGombe()->create();
        DB::table('driver_cash_entries')->insert(['public_id' => (string) Str::uuid(), 'driver_id' => $free->id, 'currency' => 'CDF', 'amount_minor' => 1_260_000, 'kind' => 'collected', 'occurred_at' => now(), 'created_at' => now()]);
        $off = Driver::factory()->approved()->create();
        $off->user->forceFill(['suspended_at' => now()])->save();

        $res = $this->actingAs($admin)->getJson('/api/v1/admin/drivers/board')->assertOk();
        $rows = collect($res->json('data'))->keyBy('id');

        $this->assertSame('delivering', $rows[$busy->public_id]['now']);
        $this->assertSame('Kin Express', $rows[$busy->public_id]['company']);
        $this->assertEquals(4.5, $rows[$busy->public_id]['rating']);
        $this->assertSame('free', $rows[$free->public_id]['now']);
        $this->assertSame(1_260_000, $rows[$free->public_id]['cash_minor']);
        $this->assertSame('suspended', $rows[$off->public_id]['now']);

        $this->assertSame(['all' => 3, 'online' => 2, 'delivering' => 1, 'cash' => 1, 'suspended' => 1], $res->json('meta.counts'));
        $cards = collect($res->json('meta.companies'));
        $this->assertSame(1, $cards->firstWhere('name', 'Kin Express')['drivers']);
        $this->assertNull($cards->last()['name'], 'TastyLife\'s own drivers last');

        $only = $this->actingAs($admin)->getJson('/api/v1/admin/drivers/board?company='.$company->public_id)->assertOk()->json('meta.counts.all');
        $this->assertSame(1, $only);
    }
}
