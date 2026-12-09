<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Application\Devices\PushResultHandler;
use App\Application\Events\DomainEvents;
use App\Domain\Providers\PushGateway;
use App\Infrastructure\Push\KafkaPushGateway;
use App\Jobs\SendPushNotification;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\JsonSchema;
use Tests\TestCase;

/**
 * The API's side of the message contracts (audits G-88, G-95).
 *
 * docs/events holds one JSON Schema per message. The API checks what it
 * writes against them here (and every domain event in OutboxTest); the Push
 * Notification Service checks its parser and its results against the same
 * files in apps/push-notifications/test/schema-contract.test.ts. Changing a
 * message on one side without the schema - and so without the other side -
 * fails one of the two.
 */
final class MessageContractTest extends TestCase
{
    use RefreshDatabase;

    private JsonSchema $schemas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemas = JsonSchema::events();
    }

    /** @return array<string, mixed> */
    private function example(string $name): array
    {
        return json_decode((string) file_get_contents(dirname(base_path(), 2)."/docs/events/examples/{$name}.json"), true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * What SendPushNotification hands the gateway, encoded the way
     * KafkaPushGateway puts it on the wire.
     *
     * @param  array<string, string>  $data
     * @return array<string, mixed>
     */
    private function pushMessage(array $data): array
    {
        $user = User::factory()->create();
        DeviceToken::create(['user_id' => $user->id, 'app' => 'driver', 'install_id' => 'i-1', 'platform' => 'huawei', 'token' => 'hms-1', 'push_service' => 'hms', 'locale' => 'ln', 'last_seen_at' => now()]);
        DeviceToken::create(['user_id' => $user->id, 'app' => 'driver', 'install_id' => 'i-2', 'platform' => 'ios', 'token' => 'apns-via-fcm', 'push_service' => 'fcm', 'locale' => 'en', 'last_seen_at' => now()]);

        $wire = null;
        $gateway = new class($wire) implements PushGateway
        {
            public function __construct(public mixed &$wire) {}

            public function publish(string $key, array $notification): void
            {
                $this->wire = KafkaPushGateway::encode($notification);
            }

            public function name(): string
            {
                return 'capture';
            }
        };

        (new SendPushNotification($user->id, 'driver', 'New delivery offer', 'Pick up at :place.', ['place' => 'Burger Lab'], $data))->handle($gateway);

        $this->assertIsString($wire);

        // Checked as it travels: an empty object stays an object.
        return (array) json_decode($wire, false, 64, JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function the_push_notifications_the_api_writes_follow_their_schema(): void
    {
        $message = $this->pushMessage(['delivery_id' => 'd-1', 'type' => 'offer.created']);

        $this->assertSame([], $this->schemas->errors('push.notification.v1.schema.json', $message));
    }

    #[Test]
    public function a_push_with_no_data_still_sends_data_as_an_object(): void
    {
        // An empty PHP array is a JSON list; the service refused it as "Bad
        // data." and sent the notification to the dead-letter topic.
        $wire = KafkaPushGateway::encode([
            'schema' => 1, 'id' => 'x', 'app' => 'driver', 'created_at' => 'a', 'expires_at' => 'b', 'data' => [], 'deliveries' => [],
        ]);

        $this->assertStringContainsString('"data":{}', $wire);
        $this->assertSame([], $this->schemas->errors('push.notification.v1.schema.json', json_decode($this->schemasReady($wire))));
    }

    /** The empty case above, completed into a whole valid message. */
    private function schemasReady(string $wire): string
    {
        $m = json_decode($wire);
        $m->id = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
        $m->created_at = '2026-12-03T10:00:00Z';
        $m->expires_at = '2026-12-03T11:00:00Z';
        $m->deliveries = [(object) ['device_id' => 1, 'service' => 'fcm', 'platform' => 'android', 'token' => 't', 'title' => 'a', 'body' => 'b']];

        return (string) json_encode($m);
    }

    #[Test]
    public function the_push_results_the_service_writes_are_understood(): void
    {
        $result = $this->example('push.result.v1');
        $this->assertSame([], $this->schemas->errors('push.result.v1.schema.json', $result));

        $user = User::factory()->create();
        $device = DeviceToken::create(['user_id' => $user->id, 'app' => 'customer', 'install_id' => 'i-9', 'platform' => 'android', 'token' => $result['token'], 'push_service' => 'fcm', 'locale' => 'fr', 'last_seen_at' => now()]);

        app(PushResultHandler::class)->handle(['device_id' => $device->id] + $result);
        // The same send reached another phone, so the sender works and the
        // token is dead (NF-154: with nothing delivered it would be kept).
        $reached = DeviceToken::create(['user_id' => $user->id, 'app' => 'customer', 'install_id' => 'i-10', 'platform' => 'android', 'token' => 'fcm-token-42', 'push_service' => 'fcm', 'locale' => 'fr', 'last_seen_at' => now()]);
        app(PushResultHandler::class)->handle(['device_id' => $reached->id, 'token' => 'fcm-token-42', 'status' => 'delivered'] + $result);

        // Marked, then forgotten when its window is judged (PR #50 review 2).
        $this->assertNotNull($device->fresh()->getAttribute('unregistered_at'));
        $this->travel((int) config('push.results.window_seconds') + 1)->seconds();
        app(PushResultHandler::class)->settle();

        $this->assertNull($device->fresh()->getAttribute('token'));
    }

    #[Test]
    public function the_examples_follow_their_schemas(): void
    {
        $this->assertSame([], $this->schemas->errors('push.notification.v1.schema.json', $this->example('push.notification.v1')));
        $this->assertSame([], $this->schemas->errors('push.result.v1.schema.json', $this->example('push.result.v1')));
    }

    #[Test]
    public function every_schema_is_listed_in_the_readme_and_every_event_has_one(): void
    {
        $readme = (string) file_get_contents(dirname(base_path(), 2).'/docs/events/README.md');
        $names = $this->schemas->names();

        foreach ($names as $name) {
            $this->assertStringContainsString($name, $readme, "{$name} is not described in docs/events/README.md.");
            $schema = $this->schemas->load($name);
            $this->assertSame('https://schemas.tastylife.cd/events/'.$name, $schema['$id']);
        }

        $eventSchemas = array_values(array_filter($names, fn (string $n): bool => ! str_starts_with($n, 'push.') && ! str_starts_with($n, 'envelope.')));
        $expected = array_map(fn (string $type): string => "{$type}.v".DomainEvents::TYPES[$type][1].'.schema.json', array_keys(DomainEvents::TYPES));
        sort($expected);
        $this->assertSame($expected, $eventSchemas, 'Every domain event needs exactly one schema, and every schema an event.');
    }

    #[Test]
    public function the_checker_itself_catches_what_it_should(): void
    {
        $valid = $this->example('push.result.v1');

        $this->assertNotSame([], $this->schemas->errors('push.result.v1.schema.json', array_diff_key($valid, ['token' => 1])));
        $this->assertNotSame([], $this->schemas->errors('push.result.v1.schema.json', ['status' => 'maybe'] + $valid));
        $this->assertNotSame([], $this->schemas->errors('push.result.v1.schema.json', $valid + ['surprise' => true]));
        $this->assertNotSame([], $this->schemas->errors('push.result.v1.schema.json', ['device_id' => '41'] + $valid));
        $this->assertNotSame([], $this->schemas->errors('push.result.v1.schema.json', ['at' => 'yesterday'] + $valid));
        $this->assertNotSame([], $this->schemas->errors('push.result.v1.schema.json', ['schema' => 2] + $valid));

        $dir = sys_get_temp_dir().'/schema-'.uniqid();
        mkdir($dir);
        file_put_contents("{$dir}/odd.schema.json", '{"type": "object", "unevaluatedProperties": false}');

        try {
            $this->expectException(RuntimeException::class);
            (new JsonSchema($dir))->errors('odd.schema.json', ['a' => 1]);
        } finally {
            unlink("{$dir}/odd.schema.json");
            rmdir($dir);
        }
    }
}
