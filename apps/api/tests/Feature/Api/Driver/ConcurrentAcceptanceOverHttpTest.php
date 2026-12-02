<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Driver;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two drivers hitting POST /accept at the same moment, over real HTTP.
 *
 * The domain-level concurrency test proves the database refuses the second
 * write. This proves the whole request path does the right thing with that
 * refusal: that the loser receives a 409 the app can act on rather than a 500,
 * that the winner's response is a usable delivery, and that no second delivery
 * or assignment exists afterwards.
 *
 * It boots a real server and fires both requests through curl_multi, because
 * two sequential calls from one test process would never overlap and would
 * pass against code with no concurrency control at all.
 */
final class ConcurrentAcceptanceOverHttpTest extends TestCase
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

    private const PORT = 8129;

    /** @var resource|null */
    private $server = null;

    private array $pipes = [];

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
        return 'http://127.0.0.1:'.self::PORT;
    }

    /**
     * Boot `artisan serve` against the test database.
     *
     * The database name is passed through the process environment rather than
     * .env: Laravel's dotenv loader does not override variables already set,
     * so the server comes up on tastylife_test while the developer's .env
     * still points at the development database.
     */
    private function startServer(): void
    {
        $config = config('database.connections.pgsql');

        $env = [
            'PATH' => getenv('PATH'),
            'HOME' => getenv('HOME'),
            'APP_ENV' => 'local',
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
        ];

        /*
         * The built-in server directly, rather than `artisan serve`.
         *
         * Two reasons, both load-bearing. ffi.enable="preload" - the common
         * default - blocks FFI under every web SAPI, so without -d the server
         * answers 503 to each dispatch request while the identical code passes
         * from the command line. And `artisan serve` spawns `php -S` as a
         * child that does not inherit -d flags, so the setting has to go on
         * the process that actually serves.
         */
        $this->server = proc_open(
            [
                'php', '-d', 'ffi.enable=1',
                '-S', '127.0.0.1:'.self::PORT,
                '-t', base_path('public'),
                base_path('public/index.php'),
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            base_path(),
            $env,
        );

        if (! is_resource($this->server)) {
            $this->markTestSkipped('Could not start a local server for the concurrency test.');
        }

        // Wait for it to answer rather than guessing at a sleep duration.
        for ($i = 0; $i < 100; $i++) {
            $probe = @file_get_contents($this->baseUrl().'/up');

            if ($probe !== false) {
                return;
            }

            usleep(100_000);
        }

        $this->stopServer();
        $this->markTestSkipped('The local server did not become ready in time.');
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
            $status = proc_get_status($this->server);

            if ($status['running'] ?? false) {
                // artisan serve runs the real server as a child, so the group
                // has to go, not just the wrapper.
                @exec('pkill -f "127.0.0.1:'.self::PORT.'"');
            }

            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    /**
     * Fire both requests at once and return [httpStatus, body] for each.
     *
     * @return array<int, array{status: int, body: array}>
     */
    private function fireTogether(array $requests): array
    {
        $multi = curl_multi_init();
        $handles = [];

        foreach ($requests as $index => [$url, $token]) {
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => '{}',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'Authorization: Bearer '.$token,
                ],
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[$index] = $handle;
        }

        do {
            $status = curl_multi_exec($multi, $running);

            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);

        $results = [];

        foreach ($handles as $index => $handle) {
            $results[$index] = [
                'status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
                'body' => json_decode((string) curl_multi_getcontent($handle), true) ?? [],
            ];
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }

        curl_multi_close($multi);

        return $results;
    }

    #[Test]
    public function two_drivers_accepting_at_once_produce_one_winner_over_http(): void
    {
        $this->seedRoles();

        $branch = Branch::factory()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);

        $first = Driver::factory()->readyInGombe()->create();
        $second = Driver::factory()->readyInGombe()->create();

        $delivery = Delivery::create([
            'order_id' => $order->id,
            'stage' => 'offerPending',
            'branch_h3' => $branch->h3_cell,
            'customer_h3' => $order->address->h3_cell,
            'payout_centimes' => 250000,
        ]);

        $offers = [];
        $tokens = [];

        foreach ([$first, $second] as $rank => $driver) {
            $offers[$rank] = DispatchOffer::create([
                'delivery_id' => $delivery->id,
                'driver_id' => $driver->id,
                'status' => 'offered',
                'rank' => $rank + 1,
                'expires_at' => now()->addSeconds(45),
                'offered_at' => now(),
            ]);
            $tokens[$rank] = $driver->user->createToken('race-'.$rank)->plainTextToken;
        }

        $this->startServer();

        $results = $this->fireTogether([
            [$this->baseUrl()."/api/v1/driver/offers/{$offers[0]->public_id}/accept", $tokens[0]],
            [$this->baseUrl()."/api/v1/driver/offers/{$offers[1]->public_id}/accept", $tokens[1]],
        ]);

        $statuses = array_column($results, 'status');
        sort($statuses);

        // One winner, one refusal. Never two winners, and never a 500 - the
        // loser has to receive something the app can act on.
        $this->assertSame([200, 409], $statuses, 'Expected exactly one acceptance to succeed. Got: '.json_encode($results));

        $loser = collect($results)->firstWhere('status', 409);
        $this->assertSame('OFFER_TAKEN_BY_ANOTHER_DRIVER', $loser['body']['error']['code'] ?? null);

        $winner = collect($results)->firstWhere('status', 200);
        $this->assertSame('assigned', $winner['body']['data']['stage'] ?? null);

        // And the database agrees.
        $this->assertSame(1, DispatchOffer::where('delivery_id', $delivery->id)->where('status', 'accepted')->count());
        $this->assertSame(1, Delivery::where('order_id', $order->id)->whereNotNull('driver_id')->count());
        $this->assertNotNull($delivery->fresh()->driver_id);
    }

    #[Test]
    public function a_driver_retrying_their_own_acceptance_concurrently_gets_one_delivery(): void
    {
        $this->seedRoles();

        $branch = Branch::factory()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $driver = Driver::factory()->readyInGombe()->create();

        $delivery = Delivery::create([
            'order_id' => $order->id,
            'stage' => 'offerPending',
            'branch_h3' => $branch->h3_cell,
            'customer_h3' => $order->address->h3_cell,
            'payout_centimes' => 250000,
        ]);

        $offer = DispatchOffer::create([
            'delivery_id' => $delivery->id,
            'driver_id' => $driver->id,
            'status' => 'offered',
            'rank' => 1,
            'expires_at' => now()->addSeconds(45),
            'offered_at' => now(),
        ]);

        $token = $driver->user->createToken('retry')->plainTextToken;

        $this->startServer();

        // The same driver, twice, at once - a flapping connection rather than
        // a race between people. Neither call may fail, and there must still
        // be exactly one assignment.
        $url = $this->baseUrl()."/api/v1/driver/offers/{$offer->public_id}/accept";
        $results = $this->fireTogether([[$url, $token], [$url, $token]]);

        foreach ($results as $result) {
            $this->assertSame(200, $result['status'], 'A driver must not lose a race against themselves: '.json_encode($results));
        }

        $this->assertSame(1, Delivery::where('order_id', $order->id)->count());
        $this->assertSame(
            1,
            $delivery->fresh()->events()->where('to_stage', 'assigned')->count(),
            'Two concurrent retries wrote two assignment events.'
        );
    }
}
