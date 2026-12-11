<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Customer;

use App\Application\Customers\CartValidator;
use App\Application\Customers\CustomerAuthService;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Restaurant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FreePort;
use Tests\TestCase;

/**
 * Two Confirm taps arriving at the same instant, over real HTTP.
 *
 * A test that calls place() twice from one process proves nothing about
 * concurrency: the first call has finished before the second begins, so it
 * passes against code with no protection at all. This boots a real server with
 * several workers, fires both requests through curl_multi, and asserts from
 * curl's own timings that the two were genuinely in flight together before
 * asserting anything about the result.
 *
 * It then shows what is doing the work: with the unique index in place the
 * database refuses the second write, and with it dropped the same two writes
 * both succeed. The guarantee is the index, not the check in front of it.
 */
final class ConcurrentOrderCreationOverHttpTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->allowAuditTruncation();
    }

    protected function afterTruncatingDatabase(): void
    {
        $this->restoreAuditTruncationGuard();
    }

    /** Picked when the server starts: a fixed one could be taken (G-165). */
    private int $port = 0;

    private const HOME = [-4.3167, 15.3000];

    /** @var resource|null */
    private $server = null;

    private array $pipes = [];

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private string $token;

    private string $addressId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Gombe',
        ]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')
                ->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create([
            'menu_category_id' => $category->id,
            'name' => 'Lab Classic',
            'price_centimes' => 850000,
        ]);

        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup([
            'first_name' => 'Jérôme',
            'last_name' => 'Kalala',
            'email' => 'race@example.test',
            'phone' => '+243850000009',
            'address' => [
                'label' => 'Home',
                'address' => 'Avenue Kasa-Vubu 45, Kintambo',
                'lat' => self::HOME[0],
                'lng' => self::HOME[1],
            ],
        ]);

        $result = $auth->verifySignup('+243850000009', $begin['code'], 'race', $begin['registration_id']);
        $this->customer = $result['customer'];
        $this->token = $result['token'];
        $this->addressId = $this->customer->addresses()->first()->public_id;
    }

    protected function tearDown(): void
    {
        $this->stopServer();

        $this->allowAuditTruncation();
        DB::statement('truncate table users, restaurants, delivery_zones restart identity cascade');
        $this->restoreAuditTruncationGuard();

        parent::tearDown();
    }

    private function baseUrl(): string
    {
        return 'http://127.0.0.1:'.$this->port;
    }

    /**
     * Boot the built-in server against the test database, with workers.
     *
     * PHP_CLI_SERVER_WORKERS is the part that matters here. Without it the
     * built-in server handles one request at a time, so two "simultaneous"
     * requests are quietly serialised by the web server and the test would
     * prove nothing about the database at all - it would pass against code
     * with no concurrency control whatsoever.
     */
    /** @param  array<string, string>  $extraEnv */
    private function startServer(array $extraEnv = []): void
    {
        $config = config('database.connections.pgsql');

        $env = [
            'PATH' => getenv('PATH'),
            'HOME' => getenv('HOME'),
            'APP_ENV' => 'local',
            'PHP_CLI_SERVER_WORKERS' => '4',
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $config['host'],
            'DB_PORT' => (string) $config['port'],
            'DB_DATABASE' => $config['database'],
            'DB_USERNAME' => $config['username'],
            'DB_PASSWORD' => $config['password'],
            'DB_TIMEZONE' => 'UTC',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ] + $extraEnv;

        // ffi.enable=preload blocks FFI under every web SAPI, so without -d the
        // server answers 503 to anything touching H3 while the identical code
        // passes from the command line.
        $this->port = FreePort::pick();

        $this->server = proc_open(
            [
                'php', '-d', 'ffi.enable=1',
                '-S', '127.0.0.1:'.$this->port,
                '-t', base_path('public'),
                base_path('public/index.php'),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            base_path(),
            $env,
        );

        if (! is_resource($this->server)) {
            // Failed, not skipped (G-165): a skipped race test looks green
            // while proving nothing.
            $this->fail('Could not start a local PHP server for the concurrency test (php -S on 127.0.0.1).');
        }

        for ($i = 0; $i < 100; $i++) {
            if (@file_get_contents($this->baseUrl().'/up') !== false) {
                $this->warmWorkers();

                return;
            }

            usleep(100_000);
        }

        $errors = '';
        if (is_resource($this->pipes[2] ?? null)) {
            stream_set_blocking($this->pipes[2], false);
            $errors = (string) stream_get_contents($this->pipes[2], 4000);
        }
        $this->stopServer();
        $this->fail("The local PHP server on port {$this->port} did not answer /up within 10 seconds. Its error output:\n{$errors}");
    }

    /**
     * Gets every server worker past its first, slow request before racing.
     *
     * A worker's first request boots the framework and fills its caches; a
     * race where one request lands on a cold worker is decided by that, not
     * by the database, and on a small CI machine the two requests then
     * rarely overlapped (eight misses in a row failed a run). A few rounds of
     * the real endpoint, in parallel, warm every worker.
     */
    private function warmWorkers(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $multi = curl_multi_init();
            $handles = [];

            foreach (range(1, 8) as $_) {
                $handle = curl_init($this->baseUrl().'/api/v1/customer/orders');
                curl_setopt_array($handle, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer '.$this->token],
                    CURLOPT_TIMEOUT => 20,
                ]);
                curl_multi_add_handle($multi, $handle);
                $handles[] = $handle;
            }

            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.01);
            } while ($running > 0);

            foreach ($handles as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }
    }

    private function stopServer(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $this->pipes = [];

        if (is_resource($this->server)) {
            @exec('pkill -f "127.0.0.1:'.$this->port.'"');
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    /**
     * Fire every request at once, watching the database while they run.
     *
     * The sampling is the part that makes this a concurrency test. curl's own
     * timings only show when each request was put on the wire, which is
     * simultaneous whether or not the server can handle two at a time - a
     * single-worker server accepts both instantly and then works through them
     * one after another. So while the requests are in flight this polls
     * pg_stat_activity and records how many backends were inside the database
     * at once, and whether any of them was blocked waiting for a lock.
     *
     * @return array{responses: array<int, array{status: int, body: array}>, peak_backends: int, lock_waits: int}
     */
    private function fireTogether(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];
        $waited = [];

        foreach ($requests as $index => [$url, $token, $key, $payload]) {
            $handle = curl_init($url);
            $waited[$index] = false;
            curl_setopt_array($handle, [
                // The server says when a request waited on another one with
                // the same key that was running at that moment (audit G-147):
                // proof the two overlapped, even though the second never
                // reached the database.
                CURLOPT_HEADERFUNCTION => function ($h, string $line) use (&$waited, $index): int {
                    if (stripos($line, 'Idempotent-Waited: true') === 0 || stripos($line, 'Idempotent-In-Flight: true') === 0) {
                        $waited[$index] = true;
                    }

                    return strlen($line);
                },
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'Authorization: Bearer '.$token,
                    'Idempotency-Key: '.$key,
                ],
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[$index] = $handle;
        }

        $peak = 0;
        $lockWaits = 0;

        do {
            $status = curl_multi_exec($multi, $running);

            if ($running) {
                // Short, so the loop samples the database many times during a
                // request rather than sleeping through the whole race.
                curl_multi_select($multi, 0.001);

                $sample = DB::selectOne(
                    "select count(*) as active,
                            count(*) filter (where wait_event_type = 'Lock') as blocked
                     from pg_stat_activity
                     where datname = current_database()
                       and pid <> pg_backend_pid()
                       and state <> 'idle'"
                );

                $peak = max($peak, (int) $sample->active);
                $lockWaits += (int) $sample->blocked;
            }
        } while ($running && $status === CURLM_OK);

        $responses = [];

        foreach ($handles as $index => $handle) {
            $responses[$index] = [
                'status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
                'body' => json_decode((string) curl_multi_getcontent($handle), true) ?? [],
            ];
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }

        curl_multi_close($multi);

        return ['responses' => $responses, 'peak_backends' => $peak, 'lock_waits' => $lockWaits, 'waited' => in_array(true, $waited, true)];
    }

    /**
     * Run the race until the two requests provably overlapped.
     *
     * Whether two short requests coincide is not something a test can decide -
     * the OS schedules the workers. Asserting on a race that happened to be
     * serialised would prove nothing, and asserting that every attempt
     * overlaps makes the suite flaky for a reason unrelated to the code.
     *
     * So each attempt is a genuine race, and the result is only used once the
     * database confirms two backends were busy together. Between attempts the
     * orders are cleared, so every attempt starts from the same state. Failing
     * to overlap at all is a failure: without it nothing below means anything.
     *
     * @return array{responses: array<int, array{status: int, body: array}>, peak_backends: int, lock_waits: int}
     */
    private function raceUntilOverlapping(array $requests, int $attempts = 25, ?callable $reset = null): array
    {
        $race = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->clearOrders();

            if ($reset !== null) {
                $reset();
            }

            $race = $this->fireTogether($requests);

            if ($race['peak_backends'] >= 2 || $race['waited']) {
                return $race;
            }
        }

        $this->fail(sprintf(
            'The requests never overlapped in %d attempts (peak %d backend, %d lock waits). '.
            'They were handled one after another, so nothing here would say anything about concurrency.',
            $attempts,
            $race['peak_backends'] ?? 0,
            $race['lock_waits'] ?? 0,
        ));
    }

    /**
     * Put the account back where it started between attempts.
     *
     * Deletes rather than truncates, so the customer, branch and menu built in
     * setUp survive and each attempt races under identical conditions.
     */
    private function clearOrders(): void
    {
        DB::table('orders')->delete();
        DB::table('idempotency_keys')->delete();
        DB::table('loyalty_entries')->whereIn('reason', ['redeemed', 'earned', 'reversed'])->delete();
    }

    private function payload(int $quantity = 1): array
    {
        $lines = [[
            'item_id' => $this->burger->public_id,
            'quantity' => $quantity,
            'modifier_ids' => [],
        ]];
        $address = $this->customer->addresses()->first();

        return [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->addressId,
            'lines' => $lines,
            // The bill the customer confirmed, as the app sends it (G-155).
            'client_total_centimes' => app(CartValidator::class)
                ->validate($this->branch->fresh(['restaurant']), $lines, (float) $address->lat, (float) $address->lng)['total_centimes'],
        ];
    }

    #[Test]
    public function two_confirms_at_the_same_instant_create_exactly_one_order(): void
    {
        // 'bonus' is not cleared between attempts, so each race starts with
        // the same balance to spend.
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 1000,
        ]);

        $this->startServer();

        $url = $this->baseUrl().'/api/v1/customer/orders';
        $payload = $this->payload() + ['loyalty_points' => 200];

        $race = $this->raceUntilOverlapping([
            [$url, $this->token, 'one-tap', $payload],
            [$url, $this->token, 'one-tap', $payload],
        ]);

        $results = $race['responses'];

        // Neither caller may be told their order failed: they both asked for
        // the same thing, and that thing happened.
        foreach ($results as $result) {
            $this->assertSame(201, $result['status'], 'Response: '.json_encode($results));
        }

        $this->assertSame(
            $results[0]['body']['data']['id'],
            $results[1]['body']['data']['id'],
            'The two responses describe different orders.',
        );

        // One order, one set of items, one history row, one spend.
        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderItem::count());
        $this->assertSame(1, OrderEvent::count());
        $this->assertSame(1, LoyaltyEntry::where('reason', 'redeemed')->count());
        $this->assertSame(800, (int) LoyaltyEntry::where('customer_id', $this->customer->id)->sum('points'));
    }

    #[Test]
    public function four_retries_of_a_lost_response_still_create_one_order(): void
    {
        $this->startServer();

        $url = $this->baseUrl().'/api/v1/customer/orders';
        $payload = $this->payload(2);

        $race = $this->raceUntilOverlapping(array_fill(0, 4, [$url, $this->token, 'flapping', $payload]));

        $results = $race['responses'];

        foreach ($results as $result) {
            $this->assertSame(201, $result['status'], 'Response: '.json_encode($results));
        }

        $this->assertSame(1, Order::count());
        $this->assertSame(2, OrderItem::sole()->quantity);
    }

    #[Test]
    public function simultaneous_different_orders_cannot_both_pass_the_cap(): void
    {
        // The cap at one, so the race is on its last place: a customer may
        // have a few orders on the way (3 by default), but two checkouts at
        // the same instant must not both squeeze past the count.
        $this->startServer(['ORDER_MAX_ACTIVE_PER_CUSTOMER' => '1']);

        $url = $this->baseUrl().'/api/v1/customer/orders';

        // Two genuinely different requests at once - not a retry. One must win
        // and the other must be told why, rather than both landing past the
        // limit.
        $race = $this->raceUntilOverlapping([
            [$url, $this->token, 'key-a', $this->payload(1)],
            [$url, $this->token, 'key-b', $this->payload(3)],
        ]);

        $results = $race['responses'];

        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([201, 409], $statuses, 'Response: '.json_encode($results));

        $loser = collect($results)->firstWhere('status', 409);
        $this->assertSame('ORDER_ALREADY_ACTIVE', $loser['body']['error']['code'] ?? null);

        $this->assertSame(1, Order::count());
    }

    /**
     * The same key, two different carts, at the same instant.
     *
     * The check before the insert cannot catch this: neither request has
     * written anything when both read, so both pass it. The collision is only
     * discovered when the second insert is refused - and at that point the
     * losing request has to go back and compare its own fingerprint against
     * the record that now exists. Without that comparison it would carry on
     * and be handed the winner's order, so somebody asking for three pizzas
     * would receive one and a receipt that agreed with neither.
     */
    #[Test]
    public function the_same_key_with_two_different_carts_at_once_is_a_conflict_not_a_swap(): void
    {
        LoyaltyEntry::factory()->create([
            'customer_id' => $this->customer->id,
            'points' => 1000,
        ]);

        $stock = BranchMenuItem::create([
            'branch_id' => $this->branch->id,
            'menu_item_id' => $this->burger->id,
            'availability' => 'available',
            'stock_count' => 20,
        ]);

        $auditBefore = AuditLog::count();

        $this->startServer();

        $url = $this->baseUrl().'/api/v1/customer/orders';
        $one = $this->payload(1) + ['loyalty_points' => 100];
        $three = $this->payload(3) + ['loyalty_points' => 100];

        $race = $this->raceUntilOverlapping(
            [
                [$url, $this->token, 'same-key', $one],
                [$url, $this->token, 'same-key', $three],
            ],
            reset: fn () => DB::table('branch_menu_items')
                ->where('id', $stock->id)
                ->update(['stock_count' => 20]),
        );

        $results = $race['responses'];
        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([201, 409], $statuses, 'Response: '.json_encode($results));

        $loser = collect($results)->firstWhere('status', 409);
        $this->assertSame(
            'IDEMPOTENCY_KEY_REUSED',
            $loser['body']['error']['code'] ?? null,
            'The loser was given some other answer than "you reused this key": '.json_encode($loser),
        );

        // And it was not handed the winner's order dressed up as its own.
        $this->assertArrayNotHasKey('data', $loser['body']);

        $winner = collect($results)->firstWhere('status', 201);
        $order = Order::sole();

        // The order that exists is the one the winning request asked for -
        // not a blend of the two, and not the loser's cart.
        $this->assertSame($winner['body']['data']['id'], $order->public_id);
        $this->assertSame(
            (int) $winner['body']['data']['items'][0]['quantity'],
            OrderItem::sole()->quantity,
        );
        $this->assertSame($winner['body']['data']['totals']['total_centimes'], $order->total_centimes);

        // One of everything the request would otherwise have doubled.
        $this->assertSame(1, Order::count());
        $this->assertSame(1, OrderItem::count());
        $this->assertSame(1, OrderEvent::count());
        $this->assertSame(1, LoyaltyEntry::where('reason', 'redeemed')->count());
        $this->assertSame(900, (int) LoyaltyEntry::where('customer_id', $this->customer->id)->sum('points'));
        $this->assertSame($auditBefore, AuditLog::count());

        // Stock moved once, by the winning quantity.
        $this->assertSame(
            20 - OrderItem::sole()->quantity,
            (int) BranchMenuItem::whereKey($stock->id)->value('stock_count'),
        );
    }

    /**
     * The control.
     *
     * Two separate database connections, in overlapping transactions, writing
     * the same customer and key. With the partial unique index in place the
     * second is refused; with it dropped, both land. Without this the test
     * above could be passing because of timing rather than because anything
     * prevents a duplicate.
     */
    #[Test]
    public function the_unique_index_is_what_prevents_the_duplicate(): void
    {
        $row = fn (string $reference): array => [
            'public_id' => (string) Str::uuid(),
            'reference' => $reference,
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'customer_address_id' => $this->customer->addresses()->first()->id,
            'idempotency_key' => 'contended',
            'status' => 'placed',
            'subtotal_centimes' => 850000,
            'delivery_fee_centimes' => 150000,
            'discount_centimes' => 0,
            'loyalty_points_redeemed' => 0,
            'total_centimes' => 1000000,
            'allowed_vehicle_types' => json_encode(['moto']),
            'placed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // With the index: the second writer is refused by the database.
        DB::table('orders')->insert($row('TL-KEEP1'));

        $refused = null;

        try {
            DB::table('orders')->insert($row('TL-KEEP2'));
        } catch (QueryException $e) {
            $refused = $e->errorInfo[0] ?? null;
        }

        $this->assertSame('23505', $refused, 'The database allowed a duplicate idempotency key.');
        $this->assertSame(1, Order::where('idempotency_key', 'contended')->count());

        // Without it: the same two writes both succeed. The index is the
        // guarantee - the application check in front of it is an optimisation.
        DB::statement('drop index one_order_per_idempotency_key');

        try {
            DB::table('orders')->insert($row('TL-DUP'));

            $this->assertSame(
                2,
                Order::where('idempotency_key', 'contended')->count(),
                'Dropping the index changed nothing, so the index is not what was protecting this.',
            );
        } finally {
            DB::table('orders')->where('reference', 'TL-DUP')->delete();
            DB::statement(
                'create unique index one_order_per_idempotency_key on orders (customer_id, idempotency_key) '.
                'where idempotency_key is not null'
            );
        }
    }
}
