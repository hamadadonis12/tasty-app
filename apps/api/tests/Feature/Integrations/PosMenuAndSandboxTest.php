<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Application\Integrations\PosConnections;
use App\Application\Integrations\PosMenuPush;
use App\Application\Integrations\PosPayloads;
use App\Application\Partners\PartnerApps;
use App\Application\Partners\PartnerScopes;
use App\Domain\Providers\HostResolver;
use App\Models\Branch;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PosConnection;
use App\Models\PosMenuImport;
use App\Models\Restaurant;
use App\Models\User;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Menu push (docs/integrations/pos-api.md, "Menu push") and the sandbox:
 * test locations, simulated orders, credentials in one step.
 */
final class PosMenuAndSandboxTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Restaurant $restaurant;

    private Branch $branch;

    private PartnerApp $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['pos.menu.fetch_images' => false, 'partners.webhooks.enabled' => true]);
        $this->app->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return str_ends_with($host, '.example') ? ['93.184.216.34'] : [];
            }
        });

        $this->admin = User::factory()->admin()->create();
        $this->restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $this->restaurant->id, 'currency' => 'CDF']);
        $this->provider = app(PartnerApps::class)->create(['name' => 'Kitchen POS', 'scopes' => [PartnerScopes::POS]], $this->admin);
    }

    /** @return array{0: PosConnection, 1: string} */
    private function connected(string $environment = PosConnection::PRODUCTION): array
    {
        $service = app(PosConnections::class);
        $connection = $service->create($this->provider, $this->branch, $environment, $this->admin);
        $service->enable($connection, $this->admin);
        $service->setWebhook($connection, 'https://till.example/hooks', PosPayloads::EVENT_TYPES, $this->admin);

        return [$connection->fresh(), $service->issueKey($connection, 'Till', $this->admin)['key']];
    }

    /** @return array<string, mixed> */
    private function menu(): array
    {
        return [
            'currency' => 'CDF',
            'categories' => [
                ['external_id' => 'CAT-1', 'name' => 'Burgers', 'schedule' => [['weekday' => 0, 'starts_at' => '11:00', 'ends_at' => '15:00']]],
                ['external_id' => 'CAT-2', 'name' => 'Drinks'],
            ],
            'option_groups' => [
                ['external_id' => 'GRP-1', 'name' => 'Extras', 'min_select' => 0, 'max_select' => 2, 'options' => [
                    ['external_id' => 'OPT-1', 'name' => 'Cheese', 'price_centimes' => 50000],
                    ['external_id' => 'OPT-2', 'name' => 'Bacon', 'price_centimes' => 100000, 'available' => false],
                ]],
            ],
            'items' => [
                ['external_id' => 'PLU-1', 'category_external_id' => 'CAT-1', 'name' => 'Lab Classic', 'price_centimes' => 850000, 'option_group_external_ids' => ['GRP-1']],
                ['external_id' => 'PLU-2', 'category_external_id' => 'CAT-2', 'name' => 'Ginger juice', 'price_centimes' => 250000, 'available' => false],
            ],
        ];
    }

    private function push(string $key, PosConnection $connection, array $menu, bool $dryRun = false): array
    {
        return $this->withHeader('Authorization', 'Bearer '.$key)
            ->postJson("/api/v1/pos/locations/{$connection->public_id}/menu".($dryRun ? '?dry_run=true' : ''), $menu)
            ->assertStatus(202)->json('data');
    }

    #[Test]
    public function a_dry_run_shows_the_diff_and_changes_nothing(): void
    {
        [$connection, $key] = $this->connected();
        $import = $this->push($key, $connection, $this->menu(), dryRun: true);

        $status = $this->withHeader('Authorization', 'Bearer '.$key)->getJson("/api/v1/pos/locations/{$connection->public_id}/menu/imports/{$import['id']}")
            ->assertOk()->json('data');

        $this->assertSame('succeeded', $status['status']);
        $this->assertTrue($status['dry_run']);
        $this->assertFalse($status['summary']['applied']);
        $this->assertSame(2, $status['summary']['categories.create']);
        $this->assertSame(2, $status['summary']['items.create']);
        $this->assertSame(1, $status['summary']['options.create']);
        $this->assertSame('PLU-2', $status['diff']['availability']['sold_out'][0]['external_id']);
        $this->assertSame(0, MenuItem::query()->count());
    }

    #[Test]
    public function a_push_builds_the_menu_and_the_same_push_again_changes_nothing(): void
    {
        [$connection, $key] = $this->connected();
        $this->push($key, $connection, $this->menu());

        $burger = MenuItem::query()->where('external_id', 'PLU-1')->sole();
        $this->assertSame(850000, $burger->price_centimes);
        $this->assertSame(['OPT-1'], MenuItemModifier::query()->pluck('external_id')->all());
        $this->assertSame(1, MenuAvailabilityWindow::query()->count());
        $juice = MenuItem::query()->where('external_id', 'PLU-2')->sole();
        $this->assertSame('out_of_stock_until_open', DB::table('branch_menu_items')->where('menu_item_id', $juice->id)->value('availability'));

        $again = $this->push($key, $connection, $this->menu());
        $this->assertSame(['applied' => true], PosMenuImport::query()->where('public_id', $again['id'])->sole()->summary);

        // A new price, and a dish no longer on the POS: hidden at this branch.
        $menu = $this->menu();
        $menu['items'][0]['price_centimes'] = 900000;
        unset($menu['items'][1]);
        $menu['items'] = array_values($menu['items']);
        $last = $this->push($key, $connection, $menu);
        $diff = PosMenuImport::query()->where('public_id', $last['id'])->sole()->diff;

        $this->assertEquals(['from' => 850000, 'to' => 900000], $diff['items']['update'][0]['changes']['price_centimes']);
        $this->assertSame('PLU-2', $diff['availability']['disable'][0]['external_id']);
        $this->assertSame(900000, $burger->fresh()->price_centimes);
        $this->assertSame('hidden', DB::table('branch_menu_items')->where('menu_item_id', $juice->id)->value('availability'));
    }

    /**
     * A dish photo is read only up to the size limit (security review,
     * December 2026): an image address that sends without end used to be
     * held whole in the worker's memory before its size was checked.
     */
    #[Test]
    public function an_image_bigger_than_the_limit_is_not_read_past_the_limit(): void
    {
        config(['pos.menu.fetch_images' => true, 'pos.menu.image_max_bytes' => 100_000]);
        $sent = 0;
        // Ten megabytes, made only as they are read.
        $endless = Utils::streamFor(function (int $length) use (&$sent): string|false {
            if ($sent >= 10_000_000) {
                return false;
            }
            $chunk = str_repeat('x', min($length, 10_000_000 - $sent));
            $sent += strlen($chunk);

            return $chunk;
        });
        Http::fake(fn () => Create::promiseFor(new Psr7Response(200, ['Content-Type' => 'image/jpeg'], $endless)));

        [$connection, $key] = $this->connected();
        $menu = $this->menu();
        $menu['items'][0]['image_url'] = 'https://cdn.example/huge.jpg';
        $import = $this->push($key, $connection, $menu);

        $this->assertLessThan(300_000, $sent, 'read no further than the limit');
        $this->assertNull(MenuItem::query()->where('external_id', 'PLU-1')->sole()->image_path);
        $this->assertStringContainsString('could not be fetched', implode(' ', (array) PosMenuImport::query()->where('public_id', $import['id'])->sole()->warnings));
    }

    #[Test]
    public function dishes_made_in_the_portal_are_left_alone(): void
    {
        [$connection, $key] = $this->connected();
        $own = MenuItem::factory()->create(['menu_category_id' => MenuCategory::factory()->create(['restaurant_id' => $this->restaurant->id])->id, 'name' => 'House special']);

        $import = $this->push($key, $connection, $this->menu());

        $this->assertNotNull($own->fresh());
        $this->assertSame(0, DB::table('branch_menu_items')->where('menu_item_id', $own->id)->count());
        $this->assertNotEmpty(PosMenuImport::query()->where('public_id', $import['id'])->sole()->warnings);
    }

    #[Test]
    public function a_menu_that_does_not_hold_together_is_refused_whole(): void
    {
        [$connection, $key] = $this->connected();
        $menu = $this->menu();
        $menu['items'][0]['category_external_id'] = 'NOPE';
        $menu['currency'] = 'USD';

        $this->withHeader('Authorization', 'Bearer '.$key)->postJson("/api/v1/pos/locations/{$connection->public_id}/menu", $menu)
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['currency', 'items.0.category_external_id']]]);

        $this->withHeader('Authorization', 'Bearer '.$key)->postJson("/api/v1/pos/locations/{$connection->public_id}/menu", ['items' => [['name' => 'x']]])
            ->assertStatus(422);

        $this->assertSame(0, MenuItem::query()->count());
    }

    #[Test]
    public function the_pos_reads_the_menu_back_and_hears_when_a_push_is_done(): void
    {
        [$connection, $key] = $this->connected();
        $import = $this->push($key, $connection, $this->menu());

        $done = PartnerWebhookDelivery::query()->where('event_type', 'menu.import_finished')->sole();
        $this->assertSame($import['id'], $done->payload['data']['import']['id']);
        $this->assertSame('succeeded', $done->payload['data']['import']['status']);

        $menu = $this->withHeader('Authorization', 'Bearer '.$key)
            ->getJson("/api/v1/pos/locations/{$connection->public_id}/menu")->assertOk()->json('data');

        $this->assertSame(['CAT-1', 'CAT-2'], array_column($menu['categories'], 'external_id'));
        $this->assertSame([['weekday' => 0, 'starts_at' => '11:00', 'ends_at' => '15:00']], $menu['categories'][0]['schedule']);
        $items = array_column($menu['items'], null, 'external_id');
        $this->assertSame(850000, $items['PLU-1']['price_centimes']);
        $this->assertSame(['GRP-1'], $items['PLU-1']['option_group_external_ids']);
        $this->assertTrue($items['PLU-1']['available']);
        $this->assertFalse($items['PLU-2']['available']);
        $this->assertSame(['OPT-1'], array_column($menu['option_groups'][0]['options'], 'external_id'));

        // A failed push is announced too.
        $failing = PosMenuImport::create(['pos_connection_id' => $connection->id, 'status' => PosMenuImport::QUEUED, 'dry_run' => false, 'payload' => ['currency' => 'USD'] + $this->menu()]);
        app(PosMenuPush::class)->run($failing);
        $this->assertSame(['succeeded', 'failed'], PartnerWebhookDelivery::query()->where('event_type', 'menu.import_finished')->orderBy('id')
            ->get()->map(fn ($d): string => $d->payload['data']['import']['status'])->all());
    }

    #[Test]
    public function a_sandbox_push_is_always_a_dry_run(): void
    {
        [$connection, $key] = $this->connected(PosConnection::SANDBOX);
        $import = $this->push($key, $connection, $this->menu());

        $this->assertTrue($import['dry_run']);
        $this->assertSame(0, MenuItem::query()->count());
    }

    #[Test]
    public function a_simulated_order_goes_to_the_pos_and_moves_like_a_real_one(): void
    {
        [$connection, $key] = $this->connected(PosConnection::SANDBOX);

        $order = $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/integrations/connections/{$connection->public_id}/simulate-order", ['fulfilment' => 'pickup'])
            ->assertCreated()->json('data.order');

        $this->flushHeaders();
        $this->assertTrue($order['sandbox']);
        $this->assertSame('order.created', PartnerWebhookDelivery::query()->sole()->event_type);

        $base = "/api/v1/pos/locations/{$connection->public_id}/orders/{$order['id']}";
        $this->withHeader('Authorization', 'Bearer '.$key)->postJson("{$base}/accept", ['prep_minutes' => 12])->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->withHeader('Authorization', 'Bearer '.$key)->postJson("{$base}/status", ['status' => 'ready'])->assertOk()->assertJsonPath('data.status', 'ready');
        $this->withHeader('Authorization', 'Bearer '.$key)->postJson("{$base}/status", ['status' => 'picked_up'])->assertOk()->assertJsonPath('data.status', 'delivered');
        $this->withHeader('Authorization', 'Bearer '.$key)->getJson("/api/v1/pos/locations/{$connection->public_id}/orders")->assertOk()->assertJsonCount(1, 'data');

        $this->assertSame(['order.created', 'order.updated', 'order.updated', 'order.updated'], PartnerWebhookDelivery::query()->orderBy('id')->pluck('event_type')->all());

        // Production locations cannot simulate.
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/integrations/connections/'.$this->connectedProductionId().'/simulate-order')->assertStatus(422);
    }

    #[Test]
    public function a_pos_makes_its_own_test_order_with_its_sandbox_key(): void
    {
        [$connection, $key] = $this->connected(PosConnection::SANDBOX);

        $order = $this->withHeader('Authorization', 'Bearer '.$key)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/pos/locations/{$connection->public_id}/sandbox/orders")
            ->assertCreated()->json('data');

        $this->assertTrue($order['sandbox']);
        $this->assertSame('order.created', PartnerWebhookDelivery::query()->sole()->event_type);
        $this->withHeader('Authorization', 'Bearer '.$key)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/pos/locations/{$connection->public_id}/orders/{$order['id']}/accept", ['prep_minutes' => 10])
            ->assertOk()->assertJsonPath('data.status', 'accepted');

        // A production key cannot make test orders.
        [$live, $liveKey] = $this->connected();
        $this->withHeader('Authorization', 'Bearer '.$liveKey)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/pos/locations/{$live->public_id}/sandbox/orders")->assertStatus(422);
    }

    private function connectedProductionId(): string
    {
        return app(PosConnections::class)->create($this->provider, $this->branch, PosConnection::PRODUCTION, $this->admin)->public_id;
    }

    #[Test]
    public function sandbox_credentials_are_made_in_one_step_and_shown_once(): void
    {
        $issued = $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/integrations/sandbox-credentials', ['provider_id' => $this->provider->public_id])
            ->assertCreated()->json('data');

        $this->assertStringStartsWith('tlp_', $issued['api_key']);
        $this->assertStringStartsWith('whsec_', $issued['webhook_secret']);
        $this->assertSame('sandbox', $issued['connection']['environment']);
        $this->assertSame('TastyLife POS Sandbox', $issued['connection']['branch']['restaurant']);
        $env = collect($issued['postman_environment']['values'])->pluck('value', 'key');
        $this->assertSame($issued['location_id'], $env['location_id']);
        $this->assertSame($issued['api_key'], $env['api_key']);

        // The demo restaurant is never shown to customers, and has a menu with POS ids.
        $demo = Restaurant::query()->where('slug', 'tastylife-pos-sandbox')->sole();
        $this->assertSame('pending', $demo->status->value);
        $this->assertTrue(MenuItem::query()->where('external_id', 'PLU-1001')->exists());

        $this->withHeader('Authorization', 'Bearer '.$issued['api_key'])->getJson("/api/v1/pos/locations/{$issued['location_id']}")
            ->assertOk()->assertJsonPath('data.environment', 'sandbox');
    }

    #[Test]
    public function the_command_prints_credentials_and_writes_a_postman_environment_outside_git(): void
    {
        $path = sys_get_temp_dir().'/pos-env-'.Str::random(6).'.json';

        $this->artisan('pos:sandbox-issue', ['partner' => 'Kitchen POS', '--postman' => $path])
            ->expectsOutputToContain('Location id')
            ->assertSuccessful();

        $env = json_decode((string) file_get_contents($path), true);
        $this->assertSame('TastyLife POS Sandbox', $env['name']);
        $this->assertStringStartsWith('tlp_', collect($env['values'])->firstWhere('key', 'api_key')['value']);
        @unlink($path);

        $this->artisan('pos:sandbox-issue', ['partner' => 'Kitchen POS', '--postman' => base_path('env.json')])->assertFailed();
        $this->artisan('pos:sandbox-issue', ['partner' => 'Nobody'])->assertFailed();
    }
}
