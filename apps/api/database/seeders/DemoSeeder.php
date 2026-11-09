<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchRanker;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Handover\HandoverService;
use App\Application\Menus\AvailabilityService;
use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Domain\Drivers\VehicleType;
use App\Domain\Menus\Availability;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Domain\Providers\H3Index;
use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\DriverLocation;
use App\Models\DriverVehicle;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The demo dataset.
 *
 * Idempotent: every account and restaurant is matched on a natural key and
 * updated rather than duplicated, so re-running it on an existing database
 * refreshes the demo instead of building a second copy of it.
 *
 * Geography matters here. Dispatch expands H3 rings from the pickup branch and
 * stops at max_ring (4), and Gombe to Limete is eleven rings - roughly 8 km. A
 * driver parked in Limete is therefore correctly invisible to a Gombe order.
 * The drivers below sit at rings 0, 1 and 2 of the Gombe branch so the
 * walkthrough has something to dispatch, and their positions are chosen for
 * that reason rather than scattered at random.
 */
final class DemoSeeder extends Seeder
{
    /** Kinshasa coordinates used throughout the demo. */
    private const GOMBE = [-4.3167, 15.3000];

    private const LIMETE = [-4.3667, 15.3667];

    private const KINTAMBO = [-4.3300, 15.2900];      // ring 1 from Gombe

    private const NGALIEMA = [-4.3400, 15.2800];      // ring 2 from Gombe

    public function run(): void
    {
        /*
         * The guard lives here as well as in `demo:seed`.
         *
         * `php artisan db:seed --class=DemoSeeder` calls this directly and
         * never passes through the command - and it is the form the README
         * documents. Without this, it would create accounts with a shared,
         * published password on whatever database it was pointed at.
         */
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('DemoSeeder only runs in local or testing environments. It creates accounts with a shared, documented password.');
        }

        $this->call(RolesAndPermissionsSeeder::class);

        $password = (string) config('demo.password');

        $admin = $this->account('admin@tastylife.test', 'Aline Tshibangu', Role::TastyLifeAdmin, $password);
        $owner = $this->account('owner@burgerlab.test', 'Didier Kabasele', Role::RestaurantOwner, $password, '+243810000001');
        $staff = $this->account('kitchen@burgerlab.test', 'Grace Ilunga', Role::RestaurantStaff, $password);

        /*
         * A second owner, on a restaurant the first one does not hold.
         *
         * Without this the owner portal's scoping is untestable by hand: with
         * only one owner in the database, "you can see your own restaurant"
         * and "you can see every restaurant" look exactly the same. Signing in
         * as this account shows Shawar'Mama and nothing else, and asking the
         * API for a Burger Lab branch as this user is refused.
         */
        $rivalOwner = $this->account('owner@shawarmama.test', 'Celine Mapenzi', Role::RestaurantOwner, $password, '+243810000002');

        $burgerLab = $this->restaurant('Burger Lab', 'burger-lab');
        $shawarmama = $this->restaurant("Shawar'Mama", 'shawarmama');
        $niceCream = $this->restaurant("N'ice Cream", 'nice-cream');
        $chocolateSarayi = $this->restaurant('Chocolate Sarayi', 'chocolate-sarayi');

        $gombe = $this->branch($burgerLab, 'Gombe', 'Boulevard du 30 Juin, Gombe', self::GOMBE);
        $limete = $this->branch($burgerLab, 'Limete', 'Avenue Kasa-Vubu, Limete', self::LIMETE);
        $bandal = $this->branch($shawarmama, 'Bandal', 'Avenue Kasa-Vubu, Bandalungwa', self::KINTAMBO);
        $niceCreamGombe = $this->branch($niceCream, 'Gombe', 'Avenue Colonel Lukusa, Gombe', self::GOMBE);
        $sarayiNgaliema = $this->branch($chocolateSarayi, 'Ngaliema', 'Avenue des Cliniques, Ngaliema', self::NGALIEMA);

        RestaurantUser::updateOrCreate(
            ['restaurant_id' => $burgerLab->id, 'user_id' => $owner->id],
            ['role' => 'owner'],
        );

        $staffMembership = RestaurantUser::updateOrCreate(
            ['restaurant_id' => $burgerLab->id, 'user_id' => $staff->id],
            ['role' => 'staff'],
        );
        // Deliberately narrowed, so the portal's branch scoping is visible in
        // the demo rather than only in the tests.
        $staffMembership->branches()->sync([$gombe->id]);

        RestaurantUser::updateOrCreate(
            ['restaurant_id' => $shawarmama->id, 'user_id' => $rivalOwner->id],
            ['role' => 'owner'],
        );

        $this->menu($burgerLab, [$gombe, $limete]);
        $this->menu($shawarmama, [$bandal]);
        $this->menu($niceCream, [$niceCreamGombe]);
        $this->menu($chocolateSarayi, [$sarayiNgaliema]);

        $this->availabilityExamples($burgerLab, $gombe);

        $drivers = $this->drivers();

        $this->readyOrder($gombe);

        /*
         * Who ends up busy matters for the walkthrough.
         *
         * The first driver in the documented account list is the one a tester
         * signs in as, so they must be free and closest to the Gombe branch -
         * otherwise the walkthrough's "go online and receive an offer" step
         * correctly produces nothing and reads as a bug. The in-flight
         * delivery therefore belongs to the second driver.
         */
        $this->activeDelivery($gombe, $drivers['second']);
        $this->completedDelivery($gombe, $drivers['online']);

        $this->promotion($burgerLab, $gombe, $admin);
        $this->auditExamples($admin, $burgerLab, $drivers['pending']);

        $this->summary($password);
    }

    private function account(string $email, string $name, Role $role, string $password, ?string $phone = null): User
    {
        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => $password, 'phone' => $phone, 'email_verified_at' => now()],
        );

        $user->syncRoles([$role->value]);

        return $user;
    }

    private function restaurant(string $name, string $slug): Restaurant
    {
        return Restaurant::updateOrCreate(
            ['slug' => $slug],
            ['name' => $name, 'status' => RestaurantStatus::Active, 'description' => "{$name} — Kinshasa"],
        );
    }

    private function branch(Restaurant $restaurant, string $name, string $address, array $point): Branch
    {
        $branch = Branch::updateOrCreate(
            ['restaurant_id' => $restaurant->id, 'name' => $name],
            [
                'address' => $address,
                'lat' => $point[0],
                'lng' => $point[1],
                'timezone' => 'Africa/Kinshasa',
                'status' => 'active',
                'preparation_minutes' => 20,
                'contact_phone' => '+243820000000',
            ],
        );

        // Open every day, so the walkthrough works whenever it is run.
        $branch->hours()->delete();

        foreach (range(0, 6) as $weekday) {
            BranchHour::create([
                'branch_id' => $branch->id,
                'weekday' => $weekday,
                'opens_at' => '08:00:00',
                'closes_at' => '23:00:00',
            ]);
        }

        return $branch->fresh();
    }

    /**
     * The catalogue the Customer app ships artwork for.
     *
     * Names and prices match the app's four storefronts item for item, and
     * that is the point: the app renders bundled photography matched to these
     * records, so a demo shows real menu rows with real prices rather than a
     * local list that happens to look similar. A name here that the app does
     * not know renders without its picture, which is how the two drifting
     * apart becomes visible immediately.
     *
     * Prices are the app's dollar figures converted at 2 700 CDF, in centimes.
     * They are placeholders until the restaurants supply real pricing - the
     * same caveat the app's catalogue carries.
     *
     * Each item is [price in centimes, asset key]. The asset key is the handle
     * the app hangs its bundled photograph on - a stable identifier rather
     * than the display name, which gets edited and translated.
     *
     * @return array<string, array<string, array<string, array{0: int, 1: string}>>>
     */
    private function catalogue(): array
    {
        return [
            'burger-lab' => [
                'Burgers' => [
                    'Cheese Burger EK' => [3375000, 'bl-cheese-burger-ek'],
                    'Cheese Burger' => [2565000, 'bl-cheese-burger'],
                    'Swiss Mushroom Burger' => [3645000, 'bl-swiss-mushroom-burger'],
                    'Crispy Chicken Burger' => [3105000, 'bl-crispy-chicken-burger'],
                ],
                'Wings' => [
                    'Bone-in Wings' => [2835000, 'bl-bone-in-wings'],
                    'Boneless Wings' => [2430000, 'bl-boneless-wings'],
                ],
                'Salads' => [
                    'Buffalo Chicken Salad' => [2700000, 'bl-buffalo-chicken-salad'],
                ],
            ],
            'shawarmama' => [
                'Platters' => [
                    'Plateau mix shawarma' => [5940000, 'sm-plateau-mix-shawarma'],
                    'Shawarma de bœuf sur son lit de riz' => [4320000, 'sm-shawarma-boeuf-riz'],
                    'Poulet grillé avec du riz' => [4050000, 'sm-poulet-grille-riz'],
                ],
                'Sandwiches' => [
                    'Sandwich shawarma poulet' => [2025000, 'sm-sandwich-shawarma-poulet'],
                    'Sandwich au chimichurri' => [3240000, 'sm-sandwich-chimichurri'],
                    'Tacos à la viande' => [2970000, 'sm-tacos-a-la-viande'],
                    'Tartine halloumi' => [2295000, 'sm-tartine-halloumi'],
                ],
                'Salads' => [
                    'Salade de saumon' => [3375000, 'sm-salade-de-saumon'],
                ],
            ],
            'nice-cream' => [
                'Desserts' => [
                    'Tacos glacés' => [2160000, 'nc-tacos-glaces'],
                    'Spéciale aux pistaches' => [2025000, 'nc-speciale-aux-pistaches'],
                ],
            ],
            'chocolate-sarayi' => [
                'Crepes' => [
                    'Crêpe au chocolat' => [2025000, 'cs-crepe-au-chocolat'],
                    'Crêpe fettuccine crunch' => [2835000, 'cs-crepe-fettuccine-crunch'],
                    'Crêpe roulée aux spéculoos' => [2430000, 'cs-crepe-roulee-speculoos'],
                ],
                'Waffles' => [
                    'Gaufre aux spéculoos' => [2295000, 'cs-gaufre-aux-speculoos'],
                    'Gaufre spéciale' => [2565000, 'cs-gaufre-speciale'],
                    'Gaufres aux Oreos' => [2430000, 'cs-gaufres-aux-oreos'],
                ],
                'Pancakes' => [
                    'Pancake Crunch' => [2565000, 'cs-pancake-crunch'],
                ],
                'Bakery' => [
                    'Pain au chocolat' => [945000, 'cs-pain-au-chocolat'],
                    'Saint honoré' => [1755000, 'cs-saint-honore'],
                ],
            ],
        ];
    }

    /**
     * Seed one restaurant's menu and make it orderable at each of its
     * branches.
     *
     * @param  array<int, Branch>  $branches
     */
    private function menu(Restaurant $restaurant, array $branches): void
    {
        $categories = $this->catalogue()[$restaurant->slug] ?? [];
        $position = 0;

        foreach ($categories as $categoryName => $items) {
            $category = MenuCategory::updateOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => $categoryName],
                ['position' => $position++],
            );

            $itemPosition = 0;

            foreach ($items as $itemName => [$price, $assetKey]) {
                $item = MenuItem::updateOrCreate(
                    ['menu_category_id' => $category->id, 'name' => $itemName],
                    [
                        'description' => "{$itemName} — {$restaurant->name}",
                        'price_centimes' => $price,
                        'asset_key' => $assetKey,
                        'position' => $itemPosition++,
                    ],
                );

                foreach ($branches as $branch) {
                    BranchMenuItem::updateOrCreate(
                        ['branch_id' => $branch->id, 'menu_item_id' => $item->id],
                        ['availability' => Availability::Available, 'out_of_stock_until' => null],
                    );
                }
            }
        }

        if ($restaurant->slug === 'burger-lab') {
            $this->burgerModifiers($restaurant);
        }
    }

    /**
     * The options on Burger Lab's flagship burger.
     *
     * One required single choice and one capped multiple choice, because the
     * rules the backend enforces - a required group left empty, too many from
     * one group, the same option twice - are only demonstrable against a menu
     * that actually has them.
     */
    private function burgerModifiers(Restaurant $restaurant): void
    {
        $burger = MenuItem::whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurant->id))
            ->where('name', 'Cheese Burger EK')
            ->first();

        if ($burger === null) {
            return;
        }

        $cooked = MenuItemModifierGroup::updateOrCreate(
            ['menu_item_id' => $burger->id, 'name' => 'How would you like it cooked?'],
            ['required' => true, 'min_select' => 1, 'max_select' => 1, 'position' => 0],
        );

        foreach (['Medium rare', 'Medium', 'Well done'] as $index => $name) {
            MenuItemModifier::updateOrCreate(
                ['menu_item_modifier_group_id' => $cooked->id, 'name' => $name],
                ['price_delta_centimes' => 0, 'position' => $index],
            );
        }

        $extras = MenuItemModifierGroup::updateOrCreate(
            ['menu_item_id' => $burger->id, 'name' => 'Add extras'],
            ['required' => false, 'min_select' => 0, 'max_select' => 3, 'position' => 1],
        );

        $options = [
            'Extra cheese' => 405000,
            'Bacon' => 675000,
            'Fried egg' => 405000,
            'Jalapenos' => 270000,
        ];

        $index = 0;

        foreach ($options as $name => $delta) {
            MenuItemModifier::updateOrCreate(
                ['menu_item_modifier_group_id' => $extras->id, 'name' => $name],
                ['price_delta_centimes' => $delta, 'position' => $index++],
            );
        }
    }

    /**
     * One item in each availability state at the Gombe branch.
     *
     * So the Owner portal and the customer menu both have something real to
     * show without a tester having to create it first.
     */
    private function availabilityExamples(Restaurant $restaurant, Branch $gombe): void
    {
        $byName = fn (string $name): ?MenuItem => MenuItem::whereHas(
            'category',
            fn ($q) => $q->where('restaurant_id', $restaurant->id),
        )->where('name', $name)->first();

        $availability = app(AvailabilityService::class);

        if (($soldOut = $byName('Crispy Chicken Burger')) !== null) {
            $availability->set($gombe, $soldOut, Availability::OutOfStockUntilOpen);
        }

        if (($hidden = $byName('Boneless Wings')) !== null) {
            $availability->set($gombe, $hidden, Availability::Hidden);
        }

        // And a low-stock item, so the dashboard alert is populated.
        if (($lowStock = $byName('Swiss Mushroom Burger')) !== null) {
            $availability->setStock($gombe, $lowStock, 2, 5);
        }
    }

    /**
     * Three Tasty-managed drivers in three different H3 cells.
     *
     * @return array<string, Driver>
     */
    private function drivers(): array
    {
        $online = $this->driver(
            '+243900000001', 'Patrick Mulumba', KycStatus::Approved, 'online',
            self::GOMBE, VehicleType::Moto, 'KN 4821',
        );

        // Ring 2 from Gombe: eligible, and ranked below the closer driver, so
        // the ordering is visible rather than incidental.
        $second = $this->driver(
            '+243900000002', 'Sylvie Mbuyi', KycStatus::Approved, 'online',
            self::NGALIEMA, VehicleType::Moto, 'KN 7734',
        );

        /*
         * Approved but off shift.
         *
         * Also the second pair of hands for the walkthrough's "no other driver
         * can accept it" step: the tester brings this driver online and finds
         * the offer is not theirs to take.
         */
        $offline = $this->driver(
            '+243900000003', 'Joseph Kanku', KycStatus::Approved, 'offline',
            self::KINTAMBO, VehicleType::Car, 'KN 1190',
        );

        // Awaiting review, with a document for the Admin KYC screen.
        $pending = $this->driver(
            '+243900000004', 'Esther Nsimba', KycStatus::Pending, 'offline',
            self::LIMETE, VehicleType::Bicycle, null,
        );

        DriverDocument::updateOrCreate(
            ['driver_id' => $pending->id, 'type' => 'id_card'],
            ['file_path' => 'demo/kyc/id-card-placeholder.jpg', 'status' => 'pending'],
        );

        return compact('online', 'second', 'offline', 'pending');
    }

    private function driver(
        string $phone,
        string $name,
        KycStatus $kyc,
        string $availability,
        array $point,
        VehicleType $vehicle,
        ?string $plate,
    ): Driver {
        $user = User::updateOrCreate(
            ['phone' => $phone],
            [
                'name' => $name,
                'email' => Str::slug($name).'@drivers.tastylife.test',
                'password' => (string) config('demo.password'),
                'email_verified_at' => now(),
            ],
        );
        $user->syncRoles([Role::Driver->value]);

        $driver = Driver::updateOrCreate(
            ['user_id' => $user->id],
            [
                'managed_by' => 'tastylife',
                'kyc_status' => $kyc,
                'kyc_decided_at' => $kyc === KycStatus::Approved ? now()->subDays(30) : null,
                'availability' => $availability,
                'last_online_at' => $availability === 'online' ? now() : null,
                'idle_since' => $availability === 'online' ? now()->subMinutes(12) : null,
            ],
        );

        DriverVehicle::updateOrCreate(
            ['driver_id' => $driver->id, 'type' => $vehicle],
            ['plate' => $plate, 'active' => true],
        );

        $location = DriverLocation::create([
            'driver_id' => $driver->id,
            'lat' => $point[0],
            'lng' => $point[1],
            'h3_cell' => app(H3Index::class)->latLngToCell($point[0], $point[1], (int) config('dispatch.h3.resolution')),
            'accuracy_m' => 8,
            // Fresh, so an online driver is dispatchable the moment the demo
            // starts rather than after the app has reported a position.
            'recorded_at' => now(),
        ]);

        $driver->forceFill(['current_location_id' => $location->id])->save();

        return $driver->fresh();
    }

    private function customer(string $name, string $phone, array $point, string $address): CustomerAddress
    {
        $customer = Customer::updateOrCreate(['phone' => $phone], ['name' => $name]);

        return CustomerAddress::updateOrCreate(
            ['customer_id' => $customer->id, 'address' => $address],
            ['label' => 'Home', 'lat' => $point[0], 'lng' => $point[1], 'instructions' => 'Blue gate, ask for the concierge'],
        );
    }

    private function order(Branch $branch, CustomerAddress $address, OrderStatus $status, string $reference): Order
    {
        $order = Order::updateOrCreate(
            ['reference' => $reference],
            [
                'branch_id' => $branch->id,
                'customer_id' => $address->customer_id,
                'customer_address_id' => $address->id,
                'status' => $status,
                'subtotal_centimes' => 1150000,
                'delivery_fee_centimes' => 250000,
                'total_centimes' => 1400000,
                'allowed_vehicle_types' => ['moto', 'car'],
                'placed_at' => now()->subMinutes(25),
                'accepted_at' => now()->subMinutes(22),
                'ready_at' => in_array($status, [OrderStatus::Ready, OrderStatus::Dispatched, OrderStatus::PickedUp, OrderStatus::Delivered], true)
                    ? now()->subMinutes(5) : null,
                'delivered_at' => $status === OrderStatus::Delivered ? now()->subMinutes(2) : null,
            ],
        );

        if ($order->items()->count() === 0) {
            $item = MenuItem::whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
                ->where('name', 'Cheese Burger EK')->first();

            OrderItem::create([
                'order_id' => $order->id,
                'menu_item_id' => $item?->id,
                'name' => $item?->name ?? 'Cheese Burger EK',
                'unit_price_centimes' => $item?->price_centimes ?? 3375000,
                'quantity' => 1,
                'line_total_centimes' => $item?->price_centimes ?? 3375000,
                'notes' => 'No pickles',
            ]);

            OrderItem::create([
                'order_id' => $order->id,
                'name' => 'Bone-in Wings',
                'unit_price_centimes' => 2835000,
                'quantity' => 1,
                'line_total_centimes' => 2835000,
            ]);
        }

        return $order->fresh();
    }

    /** An order waiting for dispatch - the one the walkthrough uses. */
    private function readyOrder(Branch $branch): void
    {
        $address = $this->customer('Jérôme Kalala', '+243850000001', self::KINTAMBO, 'Avenue Kasa-Vubu 45, Kintambo');

        $this->order($branch, $address, OrderStatus::Ready, 'TL-DEMO01');
    }

    /** One delivery already in flight. */
    private function activeDelivery(Branch $branch, Driver $driver): void
    {
        if (Delivery::whereHas('order', fn ($q) => $q->where('reference', 'TL-DEMO02'))->exists()) {
            return;
        }

        $address = $this->customer('Marie Nkosi', '+243850000002', self::NGALIEMA, 'Avenue des Cliniques 12, Ngaliema');
        $order = $this->order($branch, $address, OrderStatus::PickedUp, 'TL-DEMO02');

        $delivery = $this->assignTo($order, $driver);

        $stages = app(DeliveryStateMachine::class);

        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp] as $stage) {
            $delivery = $stages->advance($delivery, $stage, $driver);
        }

        // The code exists but is never printed here. The tester retrieves it
        // through the audited admin endpoint, which is the same path a real
        // operator would use.
        app(HandoverService::class)->issue($delivery);
    }

    /** One finished delivery, with exactly one earnings row. */
    private function completedDelivery(Branch $branch, Driver $driver): void
    {
        if (Delivery::whereHas('order', fn ($q) => $q->where('reference', 'TL-DEMO03'))->exists()) {
            return;
        }

        $address = $this->customer('Olivier Mbala', '+243850000003', self::GOMBE, 'Boulevard du 30 Juin 220, Gombe');
        $order = $this->order($branch, $address, OrderStatus::Delivered, 'TL-DEMO03');

        $delivery = $this->assignTo($order, $driver);
        $stages = app(DeliveryStateMachine::class);

        foreach ([
            DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer, DeliveryStage::Arrived,
        ] as $stage) {
            $delivery = $stages->advance($delivery, $stage, $driver);
        }

        // Completed through the real handover path, so the earnings row is
        // created by the same code the walkthrough exercises rather than
        // inserted directly.
        $code = app(HandoverService::class)->issue($delivery);
        app(HandoverService::class)->verify($delivery, $driver, $code);
    }

    /**
     * Put a specific driver on a specific order.
     *
     * Dispatch ranks by proximity, so it will not always choose the driver a
     * scripted scenario needs - the first attempt at this seeded no in-flight
     * delivery at all, because the intended driver was correctly out-ranked by
     * a closer one and the code returned quietly.
     *
     * So the offer is redirected through the real dispatch path rather than
     * inserted: the automatic offer is superseded, and a fresh one is made to
     * the intended driver using the same ranker and the same acceptance
     * service the walkthrough exercises. It throws rather than returning
     * silently, because a demo that seeds nothing and says nothing is worse
     * than one that fails.
     */
    private function assignTo(Order $order, Driver $driver): Delivery
    {
        $delivery = app(DispatchService::class)->dispatch($order);

        $delivery->offers()
            ->where('driver_id', '!=', $driver->id)
            ->where('status', 'offered')
            ->update(['status' => 'superseded', 'responded_at' => now(), 'updated_at' => now()]);

        if (! $delivery->offers()->where('driver_id', $driver->id)->where('status', 'offered')->exists()) {
            $ranked = app(DispatchRanker::class)
                ->rank(collect([$driver]), $order, $order->branch);

            app(DispatchService::class)->offerTo($delivery, $ranked);
        }

        $offer = $delivery->offers()->where('driver_id', $driver->id)->where('status', 'offered')->first();

        if ($offer === null) {
            throw new \RuntimeException(sprintf(
                'Could not offer order %s to %s. The driver is probably ineligible: '
                .'check KYC, availability, location freshness and the dispatch ring.',
                $order->reference,
                $driver->user->name,
            ));
        }

        return app(OfferAcceptance::class)->accept($offer, $driver);
    }

    private function promotion(Restaurant $restaurant, Branch $branch, User $admin): void
    {
        Promotion::updateOrCreate(
            ['restaurant_id' => $restaurant->id, 'placement' => PromotionPlacement::ExploreFeatured],
            [
                'branch_id' => null,
                'type' => 'manual',
                'priority' => 50,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addDays(14),
                'state' => PromotionState::Active,
                'created_by' => $admin->id,
                'updated_by' => $admin->id,
            ],
        );
    }

    private function auditExamples(User $admin, Restaurant $restaurant, Driver $pendingDriver): void
    {
        $audit = app(AuditLogger::class);

        $audit->record(
            action: 'restaurant.status.active',
            subject: $restaurant,
            actor: $admin,
            reason: 'Onboarding review completed',
            before: ['status' => 'pending'],
            after: ['status' => 'active'],
        );

        $audit->record(
            action: 'driver.kyc.pending',
            subject: $pendingDriver,
            actor: $admin,
            reason: 'Documents received, awaiting review',
        );
    }

    private function summary(string $password): void
    {
        $this->command?->newLine();
        $this->command?->info('Demo data seeded.');
        $this->command?->table(
            ['Role', 'Sign in with', 'Password'],
            [
                ['TastyLife administrator', 'admin@tastylife.test', $password],
                ['Burger Lab owner', 'owner@burgerlab.test', $password],
                ['Burger Lab kitchen (Gombe only)', 'kitchen@burgerlab.test', $password],
                ["Shawar'Mama owner (cannot see Burger Lab)", 'owner@shawarmama.test', $password],
                ['Driver — approved, online', '+243900000001', $password],
                ['Driver — approved, online', '+243900000002', $password],
                ['Driver — approved, offline', '+243900000003', $password],
                ['Driver — awaiting KYC', '+243900000004', $password],
            ],
        );
        $this->command?->newLine();
        $this->command?->line('  Order awaiting dispatch:  TL-DEMO01');
        $this->command?->line('  Delivery in flight:       TL-DEMO02');
        $this->command?->line('  Completed delivery:       TL-DEMO03');
        $this->command?->newLine();
        $this->command?->line('  The customer handover code is not printed. Retrieve it as the administrator:');
        $this->command?->line('    GET /api/v1/admin/demo/handover-code/{delivery}');
        $this->command?->newLine();
    }
}
