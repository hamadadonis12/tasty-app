<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Domain\Menus\Availability;
use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookEndpoint;
use App\Models\PosConnection;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sandbox credentials for a POS company (docs/integrations/pos-api.md,
 * "Quick start"): a test location, an API key and a webhook signing secret
 * in one step, from the admin console ("Create sandbox credentials") or
 * `php artisan pos:sandbox-issue`.
 *
 * Without a branch, the location is on the demo restaurant "TastyLife POS
 * Sandbox": pending, so customers never see it, with a small menu whose
 * dishes carry POS ids. Sandbox locations never touch real orders: orders
 * come from "Simulate order", menu pushes are dry runs, store changes are
 * answered and not applied.
 */
final class PosSandbox
{
    public const DEMO_SLUG = 'tastylife-pos-sandbox';

    public function __construct(private readonly PosConnections $connections) {}

    /**
     * @return array{connection: PosConnection, location_id: string, api_key: string, webhook_secret: ?string, webhook_url: ?string, base_url: string}
     */
    public function issue(PartnerApp $provider, User $by, ?Branch $branch = null, ?string $webhookUrl = null): array
    {
        $branch ??= $this->demoBranch();

        $connection = PosConnection::query()->where('branch_id', $branch->id)->where('environment', PosConnection::SANDBOX)->whereNull('removed_at')->first();

        if ($connection !== null && $connection->partner_app_id !== $provider->id) {
            // Another provider's sandbox on this branch: a fresh demo branch for this one.
            $branch = $this->demoBranch(Str::lower(Str::random(6)));
            $connection = null;
        }

        $connection ??= $this->connections->create($provider, $branch, PosConnection::SANDBOX, $by);
        $key = $this->connections->issueKey($connection, 'Sandbox', $by);
        $secret = null;

        if ($webhookUrl !== null && $webhookUrl !== '') {
            $made = $this->connections->setWebhook($connection, $webhookUrl, PosPayloads::EVENT_TYPES, $by);
            $secret = $made['secret'] ?? $this->connections->rotateSecret($connection, $by)['secret'];
        } elseif ($connection->partner_webhook_endpoint_id !== null) {
            $secret = $this->connections->rotateSecret($connection, $by)['secret'];
        } else {
            // No address yet: a secret now, so the POS can write its check;
            // the endpoint stays off until an address is saved.
            $secret = 'whsec_'.Str::random(40);
            $endpoint = PartnerWebhookEndpoint::create([
                'partner_app_id' => $provider->id,
                'pos_connection_id' => $connection->id,
                'url' => 'https://set-your-webhook-address.invalid/tastylife',
                'event_types' => PosPayloads::EVENT_TYPES,
                'secret' => $secret,
                'active' => false,
            ]);
            $connection->forceFill(['partner_webhook_endpoint_id' => $endpoint->id])->save();
        }

        return [
            'connection' => $connection,
            'location_id' => $connection->public_id,
            'api_key' => $key['key'],
            'webhook_secret' => $secret,
            'webhook_url' => $webhookUrl,
            'base_url' => rtrim((string) config('app.url'), '/').'/api/v1',
        ];
    }

    /**
     * A Postman environment for the credentials
     * (docs/integrations/postman/TastyLife-POS-Sandbox.postman_environment.json).
     *
     * @param  array{location_id: string, api_key: string, webhook_secret: ?string, base_url: string}  $issued
     * @return array<string, mixed>
     */
    public static function postmanEnvironment(array $issued): array
    {
        $value = fn (string $key, ?string $v, bool $secret = false): array => ['key' => $key, 'value' => (string) $v, 'type' => $secret ? 'secret' : 'default', 'enabled' => true];

        return [
            'id' => (string) Str::uuid(),
            'name' => 'TastyLife POS Sandbox',
            'values' => [
                $value('base_url', $issued['base_url']),
                $value('location_id', $issued['location_id']),
                $value('api_key', $issued['api_key'], true),
                $value('webhook_secret', $issued['webhook_secret'], true),
                $value('webhook_test_url', 'https://your-pos.example.com/tastylife/webhooks'),
                $value('order_id', ''),
                $value('import_id', ''),
            ],
            '_postman_variable_scope' => 'environment',
        ];
    }

    /** The demo restaurant's branch, made with its menu the first time. */
    public function demoBranch(string $suffix = ''): Branch
    {
        return DB::transaction(function () use ($suffix): Branch {
            $slug = self::DEMO_SLUG.($suffix === '' ? '' : '-'.$suffix);
            $restaurant = Restaurant::query()->where('slug', $slug)->first();

            if ($restaurant === null) {
                $restaurant = Restaurant::create([
                    'name' => 'TastyLife POS Sandbox'.($suffix === '' ? '' : ' '.$suffix),
                    'slug' => $slug,
                    'description' => 'Test restaurant for POS integrations. Never shown to customers.',
                    // Pending: not listed, not orderable.
                    'status' => RestaurantStatus::Pending,
                ]);
            }

            $branch = Branch::query()->where('restaurant_id', $restaurant->id)->first() ?? Branch::create([
                'restaurant_id' => $restaurant->id,
                'name' => 'Sandbox kitchen',
                'address' => 'Boulevard du 30 Juin, Gombe, Kinshasa',
                'lat' => -4.3167,
                'lng' => 15.3000,
                'status' => 'active',
                'preparation_minutes' => 20,
            ]);

            if (! MenuCategory::query()->where('restaurant_id', $restaurant->id)->exists()) {
                $this->demoMenu($restaurant, $branch);
            }

            return $branch;
        });
    }

    private function demoMenu(Restaurant $restaurant, Branch $branch): void
    {
        $burgers = MenuCategory::create(['restaurant_id' => $restaurant->id, 'name' => 'Burgers', 'position' => 0, 'external_id' => 'CAT-BURGERS']);
        $drinks = MenuCategory::create(['restaurant_id' => $restaurant->id, 'name' => 'Drinks', 'position' => 1, 'external_id' => 'CAT-DRINKS']);

        $dishes = [
            [$burgers, 'PLU-1001', 'Classic burger', 'Beef, cheddar, tomato, house sauce', 850000],
            [$burgers, 'PLU-1002', 'Chicken burger', 'Crispy chicken, lettuce, mayonnaise', 800000],
            [$drinks, 'PLU-2001', 'Ginger juice', 'Fresh ginger, lemon, 33 cl', 250000],
        ];

        foreach ($dishes as $i => [$category, $plu, $name, $description, $price]) {
            $item = MenuItem::create(['menu_category_id' => $category->id, 'name' => $name, 'description' => $description,
                'price_centimes' => $price, 'position' => $i, 'external_id' => $plu]);
            BranchMenuItem::create(['branch_id' => $branch->id, 'menu_item_id' => $item->id, 'availability' => Availability::Available]);

            if ($category->id === $burgers->id) {
                $group = MenuItemModifierGroup::create(['menu_item_id' => $item->id, 'name' => 'Extras', 'min_select' => 0, 'max_select' => 2,
                    'required' => false, 'position' => 0, 'external_id' => 'GRP-EXTRAS']);
                MenuItemModifier::create(['menu_item_modifier_group_id' => $group->id, 'name' => 'Cheese', 'price_delta_centimes' => 50000, 'position' => 0, 'external_id' => 'OPT-CHEESE']);
                MenuItemModifier::create(['menu_item_modifier_group_id' => $group->id, 'name' => 'Bacon', 'price_delta_centimes' => 100000, 'position' => 1, 'external_id' => 'OPT-BACON']);
            }
        }
    }
}
