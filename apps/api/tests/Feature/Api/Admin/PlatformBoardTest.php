<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Cities\CityDirectory;
use App\Http\Api\V1\Admin\OrderCancelController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Cities, team and settings as the portal redesign draws it. */
final class PlatformBoardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_shows_the_city_zones_with_their_fee_the_rules_and_the_services(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();
        $city = app(CityDirectory::class)->default();
        $zone = DB::table('delivery_zones')->insertGetId(['public_id' => (string) Str::uuid(), 'name' => 'Gombe', 'active' => true, 'city_id' => $city->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('delivery_fee_rules')->insert(['public_id' => (string) Str::uuid(), 'delivery_zone_id' => $zone, 'name' => 'Gombe', 'base_fee_centimes' => 150_000, 'per_ring_centimes' => 0,
            'max_fee_centimes' => 500_000, 'minimum_order_centimes' => 0, 'currency' => 'CDF', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        config(['wallet.topups_enabled' => false, 'dispatch.starved_cancel_after_minutes' => 25]);

        $data = $this->actingAs($admin)->getJson('/api/v1/admin/platform/board')->assertOk()->json('data');

        $this->assertSame('Gombe', $data['zones'][0]['name']);
        $this->assertSame(150_000, $data['zones'][0]['fee_minor']);
        $this->assertSame(25, $data['rules']['no_driver_cancel_minutes']);
        $this->assertFalse($data['rules']['wallet_topups']);
        $this->assertSame('not_set_up', $data['services']['sms']);
        $this->assertSame('test_mode', $data['services']['mobile_money']);

        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/platform/board')->assertForbidden();

        // The rules can be changed from the page, audited, and are used at once.
        $this->actingAs($admin)->putJson('/api/v1/admin/platform/rules', ['refund_limit_minor' => 3_000_000, 'no_driver_cancel_minutes' => 30])
            ->assertOk()->assertJsonPath('data.refund_approval_minor', 3_000_000)->assertJsonPath('data.no_driver_cancel_minutes', 30);
        $this->assertSame(3_000_000, OrderCancelController::limitFor('CDF'));
        $this->assertSame(30, $this->actingAs($admin)->getJson('/api/v1/admin/platform/board')->json('data.rules.no_driver_cancel_minutes'));
        $this->actingAs($admin)->putJson('/api/v1/admin/platform/rules', ['no_driver_cancel_minutes' => 2])->assertUnprocessable();
    }
}
