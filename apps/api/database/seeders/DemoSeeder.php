<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchRanker;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Handover\HandoverService;
use App\Application\Menus\AvailabilityService;
use App\Application\Restaurants\RestaurantKyc;
use App\Application\Settlements\Commission;
use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Domain\Drivers\VehicleType;
use App\Domain\Menus\Availability;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Domain\Providers\H3Index;
use App\Domain\Restaurants\RestaurantStatus;
use App\Events\RestaurantContractAccepted;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\City;
use App\Models\Cuisine;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\District;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\DriverLocation;
use App\Models\DriverShift;
use App\Models\DriverVehicle;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\FleetShiftTarget;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\RestaurantContract;
use App\Models\RestaurantContractAcceptance;
use App\Models\RestaurantDocument;
use App\Models\RestaurantPayoutAccount;
use App\Models\RestaurantUser;
use App\Models\Tag;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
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

    /** North of this the demo zones stop: the river, then Brazzaville. */
    private const RIVER_LATITUDE = -4.300;

    /** What each restaurant says about itself (QA TL-029). */
    private const STORY = [
        'burger-lab' => 'Smash burgers, wings and salads, made to order.',
        'shawarmama' => 'Shawarma, grills and sandwiches, Lebanese style.',
        'nice-cream' => 'Ice cream tacos and pistachio desserts.',
        'chocolate-sarayi' => 'Crêpes, waffles, pancakes and French pastries.',
    ];

    /** The dishes' descriptions, by asset key (QA TL-029). */
    private const DESCRIPTIONS = [
        'bl-cheese-burger-ek' => 'Double smash patty, molten cheddar, house sauce',
        'bl-cheese-burger' => 'Classic single patty, cheddar, lettuce, onion',
        'bl-swiss-mushroom-burger' => 'Swiss cheese, sauteed mushrooms, caramelised onion',
        'bl-crispy-chicken-burger' => 'Buttermilk chicken, cheese, garlic mayo, fries',
        'bl-bone-in-wings' => 'Glazed wings, fries, three dips',
        'bl-boneless-wings' => 'Crispy boneless bites, BBQ and sweet chilli',
        'bl-buffalo-chicken-salad' => 'Buffalo chicken, blue cheese, bacon, ranch',
        'sm-plateau-mix-shawarma' => 'Chicken and beef wraps, fries, pickles, garlic sauce',
        'sm-shawarma-boeuf-riz' => 'Beef shawarma, spiced rice, onion salad, sauce',
        'sm-poulet-grille-riz' => 'Half grilled chicken, spiced rice, tomato sauce',
        'sm-sandwich-shawarma-poulet' => 'Chicken shawarma, pickles, garlic sauce, saj bread',
        'sm-sandwich-chimichurri' => 'Steak, rocket, mustard, chimichurri, baguette',
        'sm-tacos-a-la-viande' => 'Grilled beef tacos, cheese sauce, seasoned fries',
        'sm-tartine-halloumi' => 'Grilled halloumi, tomato, pesto, toasted bread',
        'sm-salade-de-saumon' => 'Smoked salmon, apple, walnut, parmesan, leaves',
        'nc-tacos-glaces' => 'Ice cream tacos, pistachio cream, strawberries',
        'nc-speciale-aux-pistaches' => 'Pistachio cream crepe roll, crushed pistachios',
        'cs-crepe-au-chocolat' => 'Folded crepe, milk and white chocolate drizzle',
        'cs-crepe-fettuccine-crunch' => 'Ribboned crepe, praline crumble, ice cream',
        'cs-crepe-roulee-speculoos' => 'Rolled crepe, speculoos spread, biscuit crumb',
        'cs-gaufre-aux-speculoos' => 'Belgian waffle, speculoos crumble, white chocolate',
        'cs-gaufre-speciale' => 'Waffle, banana, chocolate drizzle, ice cream',
        'cs-gaufres-aux-oreos' => 'Waffle, chocolate spread, crushed Oreos',
        'cs-pancake-crunch' => 'Stacked pancakes, chocolate sauce, hazelnut crunch',
        'cs-pain-au-chocolat' => 'All-butter viennoiserie, dark chocolate batons',
        'cs-saint-honore' => 'Caramel choux, vanilla cream, puff pastry',
    ];

    /** Dietary marks on some dishes, so "spicy" or "vegetarian" finds dishes too. */
    private const DIETARY = [
        'bl-bone-in-wings' => ['spicy'],
        'bl-boneless-wings' => ['spicy'],
        'bl-buffalo-chicken-salad' => ['spicy'],
        'sm-plateau-mix-shawarma' => ['halal'],
        'sm-shawarma-boeuf-riz' => ['halal', 'spicy'],
        'sm-sandwich-shawarma-poulet' => ['halal'],
        'sm-tartine-halloumi' => ['vegetarian'],
        'nc-tacos-glaces' => ['vegetarian'],
        'nc-speciale-aux-pistaches' => ['vegetarian'],
        'cs-crepe-au-chocolat' => ['vegetarian'],
        'cs-gaufre-speciale' => ['vegetarian'],
        'cs-pain-au-chocolat' => ['vegetarian'],
    ];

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

        /*
         * Not on the live database, even with APP_ENV overridden (audit
         * G-139): the deploy guide used to tell operators to run it on the
         * production server as a "local" one-off container.
         */
        if (app()->environment('local') && config('app.url') !== null && str_contains((string) config('app.url'), 'https://') && ! (bool) config('demo.seed_on_this_server')) {
            throw new \RuntimeException('DemoSeeder refuses to run against a server with an https:// APP_URL. Use a local or staging database (set DEMO_SEED_ON_THIS_SERVER=true on staging only).');
        }

        $this->call(RolesAndPermissionsSeeder::class);

        $password = (string) config('demo.password');

        if (mb_strlen($password) < 12) {
            throw new \RuntimeException('Set DEMO_PASSWORD (12 characters or more) before seeding demo accounts. There is no default.');
        }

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

        // Live demo restaurants meet the go-live rule like any other
        // (staging report, S9): papers approved, contract accepted, payout
        // account verified - each clearly marked as demo, not real.
        foreach ([[$burgerLab, $owner], [$shawarmama, $rivalOwner], [$niceCream, $admin], [$chocolateSarayi, $admin]] as [$restaurant, $acceptedBy]) {
            $this->demoPapers($restaurant, $acceptedBy, $admin);
        }

        $this->menu($burgerLab, [$gombe, $limete]);
        $this->menu($shawarmama, [$bandal]);
        $this->menu($niceCream, [$niceCreamGombe]);
        $this->menu($chocolateSarayi, [$sarayiNgaliema]);

        // What the customer app browses by (QA TL-024, TL-044, TL-029,
        // TL-046): cuisines, moods, communes, a public phone and delivery
        // zones that stay on the Kinshasa side of the river.
        $this->call(ReferenceDataSeeder::class);
        $this->storefronts([
            'burger-lab' => [$burgerLab, ['burgers', 'chicken', 'salads'], ['comfort', 'quick-bite', 'late-night', 'family-friendly', 'spicy']],
            'shawarmama' => [$shawarmama, ['shawarma', 'lebanese', 'grill', 'salads'], ['halal', 'cheap-eats', 'quick-bite', 'spicy', 'local-favourite']],
            'nice-cream' => [$niceCream, ['desserts', 'cafe'], ['date-night', 'late-night']],
            'chocolate-sarayi' => [$chocolateSarayi, ['crepes', 'desserts', 'cafe', 'breakfast'], ['date-night', 'comfort', 'family-friendly']],
        ]);
        foreach ([
            [$gombe, 'gombe'], [$limete, 'limete'], [$bandal, 'bandalungwa'],
            [$niceCreamGombe, 'gombe'], [$sarayiNgaliema, 'ngaliema'],
        ] as [$branch, $commune]) {
            $this->zoneAndDistrict($branch, $commune);
        }

        $this->availabilityExamples($burgerLab, $gombe);

        $drivers = $this->drivers();
        $this->fleetDemo($admin, $password);
        $this->clearTestData();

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

        $this->history([$gombe, $limete, $bandal, $niceCreamGombe, $sarayiNgaliema]);

        $this->promotion($burgerLab, $gombe, $admin);
        $this->auditExamples($admin, $burgerLab, $drivers['pending']);

        $this->summary($password);
    }

    /**
     * Each restaurant's cuisines and tags (moods), linked by code.
     *
     * @param  array<string, array{0: Restaurant, 1: list<string>, 2: list<string>}>  $storefronts
     */
    private function storefronts(array $storefronts): void
    {
        // Only while empty: once the owner picks their own on the listing
        // page, a redeploy leaves the choice alone.
        foreach ($storefronts as [$restaurant, $cuisines, $tags]) {
            if (! $restaurant->cuisines()->exists()) {
                $restaurant->cuisines()->sync(Cuisine::whereIn('code', $cuisines)->pluck('id')->all());
            }
            if (! $restaurant->tags()->exists()) {
                $restaurant->tags()->sync(Tag::whereIn('code', $tags)->pluck('id')->all());
            }
        }
    }

    /**
     * A branch's commune, a number customers may call, and a delivery zone.
     *
     * The zone is the cells within the old unzoned reach, minus everything
     * north of latitude 4.30 S - the river and Brazzaville on the other bank.
     * An unzoned branch reaches every cell within that distance, which from
     * Gombe takes in central Brazzaville (QA TL-046): there, the app now
     * correctly says nobody delivers yet.
     */
    private function zoneAndDistrict(Branch $branch, string $commune): void
    {
        $h3 = app(H3Index::class);
        $resolution = (int) config('dispatch.h3.resolution');
        $kinshasa = app(CityDirectory::class)->default();

        $zone = DeliveryZone::updateOrCreate(
            ['name' => "{$branch->restaurant->name} {$branch->name}"],
            ['active' => true, 'city_id' => $kinshasa->getKey()],
        );
        $zone->cells()->delete();

        $origin = $h3->latLngToCell((float) $branch->lat, (float) $branch->lng, $resolution);
        $rows = [];
        foreach ($h3->gridDisk($origin, (int) config('orders.unzoned_max_rings')) as $cell) {
            [$lat] = $h3->cellToLatLng($cell);
            if ($lat <= self::RIVER_LATITUDE) {
                $rows[] = ['delivery_zone_id' => $zone->id, 'h3_cell' => $cell, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DeliveryZoneCell::insert($chunk);
        }

        $phone = '+243 82 000 00'.str_pad((string) ($branch->id % 100), 2, '0', STR_PAD_LEFT);
        $branch->forceFill([
            'delivery_zone_id' => $zone->id,
            // The owner's own district and phone, once set, stay on a redeploy.
            'district_id' => $branch->getAttribute('district_id') ?? District::where('code', $commune)->value('id'),
            'public_phone' => $branch->getAttribute('public_phone') ?? $phone,
            // The same number for drivers: staging's driver app dialled
            // +243 820 000 000 while the Info tab showed this one (report D6).
            'contact_phone' => $branch->getAttribute('public_phone') === null || $branch->getAttribute('contact_phone') === '+243820000000' ? $phone : $branch->getAttribute('contact_phone'),
        ])->save();
    }

    private function account(string $email, string $name, Role $role, string $password, ?string $phone = null): User
    {
        $user = User::updateOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => $password, 'phone' => $phone, 'email_verified_at' => now()],
        );

        // The demo administrator may do everything (tracker B1).
        $user->syncRoles($role === Role::TastyLifeAdmin ? [$role->value, AdminRole::SuperAdmin->roleName()] : [$role->value]);

        return $user;
    }

    private function restaurant(string $name, string $slug): Restaurant
    {
        // A re-run keeps what the owner wrote in the portal (Jan 2027: every
        // staging deploy put the demo text back and owners saw their edits
        // "not reflect"). Only a new demo restaurant gets the demo story.
        $restaurant = Restaurant::firstOrNew(['slug' => $slug]);
        $restaurant->fill(['name' => $name, 'status' => RestaurantStatus::Active]);
        if (! $restaurant->exists) {
            $restaurant->fill(['description' => self::STORY[$slug] ?? $name]);
        }
        $restaurant->save();

        return $restaurant;
    }

    /**
     * Demo papers, contract and payout account, so a live demo restaurant
     * follows the go-live rule (staging report, S9). Nothing here is real:
     * every paper says DEMO, the contract is this restaurant's own demo
     * version (the real one for every restaurant is untouched), and the
     * payout account is a bank account named "DEMO - NOT A REAL ACCOUNT".
     */
    private function demoPapers(Restaurant $restaurant, User $acceptedBy, User $admin): void
    {
        foreach (RestaurantKyc::REQUIRED as $type) {
            RestaurantDocument::updateOrCreate(
                ['restaurant_id' => $restaurant->id, 'type' => $type, 'reference' => 'DEMO-'.strtoupper($type)],
                [
                    'file_path' => null,
                    'status' => 'approved',
                    'expires_on' => in_array($type, RestaurantKyc::EXPIRING, true) ? now()->addYears(2)->toDateString() : null,
                    'reviewed_by_user_id' => $admin->id,
                    'reviewed_at' => now(),
                    'review_note' => 'Demo paper, not a real document.',
                ],
            );
        }

        $contract = RestaurantContract::updateOrCreate(
            ['version' => 'demo-'.$restaurant->slug],
            [
                'restaurant_id' => $restaurant->id,
                'title' => 'DEMO contract - not a real agreement',
                'body' => 'Demo data for testing the portals. This is not a contract.',
                'commission_bps' => 1500,
                'payout_terms' => 'Demo only.',
                'language' => 'fr',
                'published_at' => now()->subDay(),
                'published_by_user_id' => $admin->id,
                'created_by_user_id' => $admin->id,
            ],
        );
        RestaurantContractAcceptance::firstOrCreate(
            ['restaurant_id' => $restaurant->id, 'restaurant_contract_id' => $contract->id],
            ['accepted_by_user_id' => $acceptedBy->id, 'accepted_at' => now()->subDay()],
        );
        // What accepting a contract does for real: the commission rule follows
        // the contract. Without it the demo contract said 15% while Payments
        // said "no fee set" and every statement showed 0 FC commission.
        app(Commission::class)->onContractAccepted(
            new RestaurantContractAccepted((int) $restaurant->id, (string) $contract->version, (int) $contract->commission_bps),
        );

        if (! RestaurantPayoutAccount::where('restaurant_id', $restaurant->id)->where('status', 'verified')->exists()) {
            RestaurantPayoutAccount::create([
                'restaurant_id' => $restaurant->id,
                'method' => 'bank',
                'network' => null,
                'details' => ['bank_name' => 'DEMO - NOT A REAL ACCOUNT', 'account_number' => 'DEMO000000', 'holder_name' => $restaurant->name],
                'label' => 'DEMO - NOT A REAL ACCOUNT',
                'status' => 'verified',
                'submitted_by_user_id' => $acceptedBy->id,
                'submitted_at' => now()->subDays(2),
                'verified_at' => now()->subDays(2),
                'verified_by_user_id' => $admin->id,
                'usable_from' => now()->subDay(),
            ]);
        }
    }

    private function branch(Restaurant $restaurant, string $name, string $address, array $point): Branch
    {
        $branch = Branch::firstOrNew(['restaurant_id' => $restaurant->id, 'name' => $name]);
        $branch->fill(['lat' => $point[0], 'lng' => $point[1], 'timezone' => 'Africa/Kinshasa', 'status' => 'active']);
        if (! $branch->exists) {
            // The owner may change these in the portal; a re-run keeps them.
            $branch->fill(['address' => $address, 'preparation_minutes' => 20, 'contact_phone' => '+243820000000']);
        }
        $branch->save();

        // Open every day the first time, so the walkthrough works whenever it
        // is run. Hours the owner has set since are theirs: left as they are.
        if ($branch->hours()->exists()) {
            return $branch->fresh();
        }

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
            $category = MenuCategory::firstOrCreate(
                ['restaurant_id' => $restaurant->id, 'name' => $categoryName],
                ['position' => $position],
            );
            $position++;

            $itemPosition = 0;

            foreach ($items as $itemName => [$price, $assetKey]) {
                // Price, words and order are the owner's once the dish exists:
                // a re-run of the demo seed does not undo their portal edits.
                $item = MenuItem::withTrashed()->firstOrNew(['menu_category_id' => $category->id, 'name' => $itemName]);
                if (! $item->exists) {
                    $item->fill([
                        // Real words, not "Cheese Burger EK — Burger Lab"
                        // (QA TL-029): the same ones the app's catalogue had.
                        'description' => self::DESCRIPTIONS[$assetKey] ?? $itemName,
                        'dietary' => self::DIETARY[$assetKey] ?? [],
                        'price_centimes' => $price,
                        'position' => $itemPosition,
                    ]);
                }
                $item->fill(['asset_key' => $assetKey])->save();
                $itemPosition++;

                foreach ($branches as $branch) {
                    BranchMenuItem::firstOrCreate(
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
    /**
     * A courier company with its own drivers, for the fleet portal
     * (docs/fleet/README.md): an owner login, two drivers (one online in
     * Kalamu, further from the Gombe branch than the walkthrough's first
     * driver, so the walkthrough's offer still goes to them), tonight's
     * shifts and the drivers it wants on the road at dinner time.
     */
    private function fleetDemo(User $admin, string $password): void
    {
        $city = City::query()->where('is_default', true)->firstOrFail();

        // Every driver works for TastyLife: its own logistics team has one
        // company per city, and its portal shows every TastyLife driver.
        $house = FleetPartner::tastyLifeIn((int) $city->id);
        if ($house === null) {
            return;
        }
        $logistics = $this->account('logistics@tastylife.test', 'Merveille Tshibola', Role::FleetManager, $password, '+243810000020');
        FleetMember::updateOrCreate(['user_id' => $logistics->id], ['fleet_partner_id' => $house->id, 'role' => FleetMember::OWNER]);
        $house->forceFill(['contact_name' => 'Merveille Tshibola', 'contact_email' => 'logistics@tastylife.test', 'contact_phone' => '+243810000020'])->save();

        // The demo courier company of earlier releases and the QA test
        // company are closed; their drivers join TastyLife Logistics.
        FleetPartner::query()
            ->where('city_id', $city->id)
            ->where(fn ($q) => $q->where('name', 'Kin Express Logistics (demo)')->orWhere('name', 'like', 'QA Fleet%'))
            ->get()
            ->each(function (FleetPartner $old): void {
                Driver::query()->where('fleet_partner_id', $old->id)->update(['fleet_partner_id' => null, 'managed_by' => 'tastylife']);
                DriverShift::query()->where('fleet_partner_id', $old->id)->where('starts_at', '>', now())->delete();
                $old->forceFill(['status' => 'suspended', 'suspended_at' => now(), 'suspended_reason' => 'Demo company closed: all drivers work for TastyLife Logistics.'])->save();
            });

        $riders = [
            $this->driver('+243900000011', 'Christian Ngoy', KycStatus::Approved, 'online', [-4.3900, 15.3400], VehicleType::Moto, 'KN 5512'),
            $this->driver('+243900000012', 'Nadine Kalala', KycStatus::Approved, 'offline', [-4.3550, 15.3250], VehicleType::Moto, 'KN 6620'),
        ];

        // Approved riders carry approved papers, like the other demo drivers.
        foreach ($riders as $rider) {
            $this->approvedPapers($rider);
        }

        $tz = (string) ($city->getAttribute('timezone') ?? 'Africa/Kinshasa');
        $evening = CarbonImmutable::now($tz)->startOfDay()->setTime(18, 0);
        foreach ($riders as $rider) {
            DriverShift::updateOrCreate(
                ['driver_id' => $rider->id, 'starts_at' => $evening->utc()],
                ['fleet_partner_id' => $house->id, 'ends_at' => $evening->addHours(4)->utc(), 'status' => 'booked', 'created_by' => $logistics->id],
            );
        }

        // Three drivers wanted from 18:00 to 22:00 every day: the board shows one short.
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            foreach (range(0, 23) as $hour) {
                FleetShiftTarget::updateOrCreate(
                    ['fleet_partner_id' => $house->id, 'weekday' => $weekday, 'hour' => $hour],
                    ['drivers_needed' => $hour >= 18 && $hour < 22 ? 3 : 0],
                );
            }
        }
    }

    /**
     * What hand testing left on staging, cleared on every staging release.
     *
     * Test categories and combos named "QA-Claude…", the test voucher, the
     * "Hahaha / Test / Testing 2" banners, the "QA neg fee" delivery rule
     * (it had become the active default), the campaign called "test" and a
     * test reply showing raw <i> tags. Switched off or removed, never orders.
     */
    private function clearTestData(): void
    {
        $steps = [
            // Soft-deleted like the portal does: old (deleted) dishes may still point at it.
            fn () => DB::table('menu_categories')->where('name', 'ilike', 'QA-Claude%')->whereNull('deleted_at')
                ->whereNotExists(fn ($q) => $q->from('menu_items')->whereColumn('menu_items.menu_category_id', 'menu_categories.id')->whereNull('menu_items.deleted_at'))
                ->update(['deleted_at' => now()]),
            fn () => DB::table('menu_combos')->where('name', 'like', 'QA-Claude%')->delete(),
            fn () => DB::table('discount_codes')->where('code', 'QACLAUDE10')->update(['active' => false]),
            fn () => DB::table('ad_banners')->whereIn('title', ['Hahaha', 'Test', 'Testing 2'])->delete(),
            fn () => DB::table('delivery_fee_rules')->where('name', 'QA neg fee')->update(['active' => false]),
            fn () => DB::table('marketing_campaigns')->where('name', 'test')->whereIn('status', ['draft', 'finished', 'cancelled', 'paused'])->delete(),
            fn () => DB::table('order_ratings')->where('reply', 'like', '%QA-Claude%')->update(['reply' => null, 'replied_at' => null, 'replied_by' => null]),
            fn () => DB::table('restaurants')->where('name', 'like', 'QA-Claude%')->update(['status' => 'suspended', 'status_reason' => 'Test data']),
        ];

        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                // One table shaped differently must not stop the demo seed.
                $this->command?->warn('  Test data clean-up skipped a step: '.$e->getMessage());
            }
        }

        // The steps above skip the model events, so refresh the menus and listings.
        app(\App\Application\Customers\CatalogueCache::class)->bump();
    }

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

        // Approved drivers carry approved papers. Without them the admin said
        // "Approved" while the logistics portal said "Papers: Missing" for the
        // same driver. One paper is close to its end date so "renew" shows.
        foreach ([$online, $second, $offline] as $i => $approved) {
            $this->approvedPapers($approved, $i === 0 ? 12 : null);
        }

        return compact('online', 'second', 'offline', 'pending');
    }

    /** The four papers of an approved driver; the licence ends in $licenceDays when given. */
    private function approvedPapers(Driver $driver, ?int $licenceDays = null): void
    {
        foreach (['id_card', 'licence', 'insurance', 'photo'] as $type) {
            DriverDocument::updateOrCreate(
                ['driver_id' => $driver->id, 'type' => $type],
                [
                    'file_path' => "demo/kyc/{$type}-placeholder.jpg",
                    'status' => 'approved',
                    'reviewed_at' => now()->subDays(30),
                    'expires_on' => $type === 'photo' ? null : ($type === 'licence' && $licenceDays !== null ? now()->addDays($licenceDays)->toDateString() : now()->addYears(2)->toDateString()),
                ],
            );
        }
    }

    private function driver(
        string $phone,
        string $name,
        KycStatus $kyc,
        string $availability,
        array $point,
        VehicleType $vehicle,
        ?string $plate,
        ?FleetPartner $fleet = null,
    ): Driver {
        // Found by the phone's fingerprint: the number is encrypted (G-71).
        $user = User::wherePhone($phone)->first() ?? new User(['phone' => $phone]);
        $user->forceFill([
            'name' => $name,
            'email' => Str::slug($name).'@drivers.tastylife.test',
            'password' => (string) config('demo.password'),
            'email_verified_at' => now(),
        ])->save();
        $user->syncRoles([Role::Driver->value]);

        $driver = Driver::updateOrCreate(
            ['user_id' => $user->id],
            [
                'managed_by' => $fleet === null ? 'tastylife' : 'fleet',
                'fleet_partner_id' => $fleet?->id,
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

        $location = DriverLocation::updateOrCreate(['driver_id' => $driver->id], [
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
        $customer = Customer::wherePhone($phone)->first() ?? new Customer(['phone' => $phone]);
        $customer->fill(['name' => $name])->save();

        // By label: the address itself is encrypted (G-71) and cannot be
        // matched in the database.
        return CustomerAddress::updateOrCreate(
            ['customer_id' => $customer->id, 'label' => 'Home'],
            ['address' => $address, 'lat' => $point[0], 'lng' => $point[1], 'instructions' => 'Blue gate, ask for the concierge'],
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
                'delivery_fee_centimes' => 250000,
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
                'name' => $item->name ?? 'Cheese Burger EK',
                'unit_price_centimes' => $item->price_centimes ?? 3375000,
                'quantity' => 1,
                'line_total_centimes' => $item->price_centimes ?? 3375000,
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

        return $this->priceFromLines($order);
    }

    /**
     * The totals come from the lines, as checkout prices an order (QA item
     * 5): TL-DEMO02 listed 62 100 FC of dishes under an 11 500 FC subtotal.
     * Written again on every run, so an older demo database is corrected
     * too, even where the rest of the scenario is already there.
     */
    private function priceFromLines(Order $order): Order
    {
        $subtotal = (int) $order->items()->sum('line_total_centimes');
        $order->forceFill([
            'subtotal_centimes' => $subtotal,
            'total_centimes' => $subtotal + (int) $order->delivery_fee_centimes,
        ])->save();

        return $order->fresh() ?? $order;
    }

    /**
     * A month of past trade, so dashboards and reports have something to show.
     *
     * Without it every chart on a fresh demo is a flat line at zero, and the
     * first question in a demo is "is this real?". The numbers are generated,
     * not real: a fixed random seed makes every reset produce the same month,
     * and each order is priced from the restaurant's own menu, so totals,
     * top items and branch splits agree with each other. More orders at lunch
     * and dinner and at weekends, the bigger Burger Lab Gombe branch busier
     * than the rest, and roughly one in twelve cancelled.
     *
     * Orders and their lines only - no deliveries or payouts are invented for
     * them. References start TL-H, and a second run adds nothing.
     *
     * @param  array<int, Branch>  $branches
     */
    private function history(array $branches): void
    {
        if (Order::where('reference', 'like', 'TL-H%')->exists()) {
            return;
        }

        mt_srand(20261201);

        $people = [
            ['Aimée Lukusa', self::GOMBE, 'Avenue de la Justice 14, Gombe'],
            ['Christian Mbuyi', self::KINTAMBO, 'Avenue Kasa-Vubu 88, Kintambo'],
            ['Grâce Nzuzi', self::NGALIEMA, 'Avenue des Cliniques 31, Ngaliema'],
            ['Patrick Ilunga', self::GOMBE, 'Boulevard du 30 Juin 112, Gombe'],
            ['Sarah Kabongo', self::LIMETE, 'Avenue Kasa-Vubu 402, Limete'],
            ['Jonathan Tshala', self::LIMETE, '7e Rue 19, Limete'],
            ['Ruth Mukendi', self::KINTAMBO, 'Avenue Luambo Makiadi 5, Kintambo'],
            ['Daniel Kasongo', self::NGALIEMA, 'Avenue Pumbu 22, Ngaliema'],
            ['Esther Mwamba', self::GOMBE, 'Avenue du Port 9, Gombe'],
            ['Josué Kalonji', self::LIMETE, 'Boulevard Lumumba 1200, Limete'],
            ['Nadine Mpiana', self::KINTAMBO, 'Avenue Bongolo 3, Kintambo'],
            ['Merdi Lokombe', self::GOMBE, 'Avenue Kalemie 17, Gombe'],
            ['Prisca Banza', self::NGALIEMA, 'Avenue Mont Fleury 40, Ngaliema'],
            ['Fiston Mbala', self::LIMETE, 'Avenue Kingabwa 61, Limete'],
            ['Laetitia Ngoy', self::GOMBE, 'Avenue Wagenia 2, Gombe'],
            ['Héritier Kanku', self::KINTAMBO, 'Avenue Kimbangu 77, Kintambo'],
        ];

        $addresses = [];
        foreach ($people as $index => [$name, $point, $street]) {
            $addresses[] = $this->customer($name, sprintf('+24381%07d', 2000000 + $index), $point, $street);
        }

        // Each with its code, as every real cancellation has one: without it
        // the report said "Not recorded" for most cancelled orders (S17).
        $reasons = [
            ['Customer cancelled before preparation', CancellationReason::CustomerCancelled],
            ['Item out of stock', CancellationReason::ItemUnavailable],
            ['Kitchen too busy', CancellationReason::TooBusy],
            ['Customer unreachable', CancellationReason::DeliveryFailed],
        ];

        // Relative size of each branch: the first is the flagship.
        $weights = [1.0, 0.6, 0.55, 0.4, 0.35];
        $tz = 'Africa/Kinshasa';
        $sequence = 0;

        foreach ($branches as $b => $branch) {
            $menu = MenuItem::whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
                ->get(['id', 'name', 'price_centimes']);

            if ($menu->isEmpty()) {
                continue;
            }

            for ($daysAgo = 30; $daysAgo >= 1; $daysAgo--) {
                $day = now($tz)->subDays($daysAgo)->startOfDay();
                $weekend = $day->isFriday() || $day->isSaturday() || $day->isSunday();
                // A gentle upward trend across the month, as a growing service has.
                $base = (6 + (30 - $daysAgo) * 0.25) * ($weekend ? 1.45 : 1.0) * ($weights[$b] ?? 0.3);
                $count = max(1, (int) round($base + mt_rand(-2, 2)));

                for ($n = 0; $n < $count; $n++) {
                    // Lunch (12-14) and dinner (19-21) peaks, a thinner afternoon.
                    $hour = [11, 12, 12, 13, 13, 14, 15, 17, 18, 19, 19, 20, 20, 21, 22][mt_rand(0, 14)];
                    $placed = $day->copy()->setTime($hour, mt_rand(0, 59), mt_rand(0, 59))->utc();

                    $lines = [];
                    $subtotal = 0;
                    $picks = mt_rand(1, 3);
                    for ($l = 0; $l < $picks; $l++) {
                        // The first few items on a menu sell most, as in life.
                        $item = $menu[min($menu->count() - 1, (int) floor((mt_rand(0, 100) / 100) ** 2 * $menu->count()))];
                        $quantity = mt_rand(1, 10) > 8 ? 2 : 1;
                        $lines[] = [$item, $quantity];
                        $subtotal += $item->price_centimes * $quantity;
                    }

                    $fee = 250000;
                    $cancelled = mt_rand(1, 12) === 1;
                    [$why, $code] = $reasons[mt_rand(0, count($reasons) - 1)];
                    $sequence++;

                    $order = Order::create([
                        'reference' => 'TL-H'.strtoupper(str_pad(base_convert((string) (46656 + $sequence * 7919 % 1600000), 10, 36), 5, '0', STR_PAD_LEFT)),
                        'branch_id' => $branch->id,
                        'customer_id' => $addresses[$sequence % count($addresses)]->customer_id,
                        'customer_address_id' => $addresses[$sequence % count($addresses)]->id,
                        'status' => $cancelled ? OrderStatus::Cancelled : OrderStatus::Delivered,
                        'subtotal_centimes' => $subtotal,
                        'delivery_fee_centimes' => $fee,
                        'total_centimes' => $subtotal + $fee,
                        'allowed_vehicle_types' => ['moto', 'car'],
                        'placed_at' => $placed,
                        'accepted_at' => $placed->copy()->addMinutes(2),
                        'ready_at' => $cancelled ? null : $placed->copy()->addMinutes(mt_rand(14, 26)),
                        'delivered_at' => $cancelled ? null : $placed->copy()->addMinutes(mt_rand(32, 55)),
                        'cancelled_at' => $cancelled ? $placed->copy()->addMinutes(mt_rand(3, 12)) : null,
                        'cancellation_reason' => $cancelled ? $why : null,
                        'cancellation_code' => $cancelled ? $code->value : null,
                    ]);
                    $order->forceFill(['created_at' => $placed, 'updated_at' => $placed])->saveQuietly();

                    foreach ($lines as [$item, $quantity]) {
                        OrderItem::create([
                            'order_id' => $order->id,
                            'menu_item_id' => $item->id,
                            'name' => $item->name,
                            'unit_price_centimes' => $item->price_centimes,
                            'quantity' => $quantity,
                            'line_total_centimes' => $item->price_centimes * $quantity,
                        ]);
                    }
                }
            }
        }
    }

    /** An order waiting for dispatch - the one the walkthrough uses. */
    private function readyOrder(Branch $branch): void
    {
        $address = $this->customer('Jérôme Kalala', '+243850000001', self::KINTAMBO, 'Avenue Kasa-Vubu 45, Kintambo');

        $this->order($branch, $address, OrderStatus::Ready, 'TL-DEMO01');
    }

    /**
     * Demo history is written as if the driver had been at each place.
     *
     * The driver's seeded position is a single point, so the rule that a
     * driver must be near the restaurant or the customer for a step (audit
     * G-150) refused the seeded deliveries and demo:seed stopped half-way.
     * The rule stays on for everything a real driver does.
     *
     * @template T
     *
     * @param  callable(): T  $steps
     * @return T
     */
    private function withoutPlaceCheck(callable $steps): mixed
    {
        $was = config('dispatch.stage_location_check');
        config(['dispatch.stage_location_check' => false]);

        try {
            return $steps();
        } finally {
            config(['dispatch.stage_location_check' => $was]);
        }
    }

    /** One delivery already in flight. */
    private function activeDelivery(Branch $branch, Driver $driver): void
    {
        if (Delivery::whereHas('order', fn ($q) => $q->where('reference', 'TL-DEMO02'))->exists()) {
            $this->priceFromLines(Order::where('reference', 'TL-DEMO02')->firstOrFail());

            return;
        }

        $address = $this->customer('Marie Nkosi', '+243850000002', self::NGALIEMA, 'Avenue des Cliniques 12, Ngaliema');
        $order = $this->order($branch, $address, OrderStatus::PickedUp, 'TL-DEMO02');

        $delivery = $this->assignTo($order, $driver);

        $stages = app(DeliveryStateMachine::class);

        $delivery = $this->withoutPlaceCheck(function () use ($stages, $delivery, $driver): Delivery {
            foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp] as $stage) {
                $delivery = $stages->advance($delivery, $stage, $driver);
            }

            return $delivery;
        });

        // The code exists but is never printed here. The tester retrieves it
        // through the audited admin endpoint, which is the same path a real
        // operator would use.
        app(HandoverService::class)->issue($delivery);
    }

    /** One finished delivery, with exactly one earnings row. */
    private function completedDelivery(Branch $branch, Driver $driver): void
    {
        if (Delivery::whereHas('order', fn ($q) => $q->where('reference', 'TL-DEMO03'))->exists()) {
            $this->priceFromLines(Order::where('reference', 'TL-DEMO03')->firstOrFail());

            return;
        }

        $address = $this->customer('Olivier Mbala', '+243850000003', self::GOMBE, 'Boulevard du 30 Juin 220, Gombe');
        $order = $this->order($branch, $address, OrderStatus::Delivered, 'TL-DEMO03');

        $delivery = $this->assignTo($order, $driver);
        $stages = app(DeliveryStateMachine::class);

        $delivery = $this->withoutPlaceCheck(function () use ($stages, $delivery, $driver): Delivery {
            foreach ([
                DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp,
                DeliveryStage::ToCustomer, DeliveryStage::Arrived,
            ] as $stage) {
                $delivery = $stages->advance($delivery, $stage, $driver);
            }

            return $delivery;
        });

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
        // Once: each staging deploy re-runs the seed, and the audit log
        // filled up with the same two example lines every time.
        if (\App\Models\AuditLog::query()->where('action', 'driver.kyc.pending')->where('subject_id', $pendingDriver->getKey())->exists()) {
            return;
        }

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
        // Never in a log: staging deploy logs get pasted into chats and
        // tickets. The password is the DEMO_PASSWORD setting on the server.
        $password = 'DEMO_PASSWORD';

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
                ['Logistics portal (TastyLife Logistics, all TastyLife drivers)', 'logistics@tastylife.test', $password],
                ['Driver — approved, online (TastyLife Logistics)', '+243900000011', $password],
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
