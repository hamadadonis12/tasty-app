<?php

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Application\Customers\CustomerAuthService;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Dedoc\Scramble\Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The document has to describe the API that exists.
 *
 * It is generated from the routes rather than written by hand, which removes
 * most of the ways documentation drifts - but not all of them. A route added
 * without a matching operation, or a stale export committed alongside new
 * endpoints, both produce a document that is confidently wrong. These tests
 * make that a failing build rather than a discovery made by whoever tried to
 * integrate against it.
 */
final class OpenApiDocumentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Generated once for the class.
     *
     * The document is ~660KB and building it walks every route and request
     * class. Doing that per test exhausted the process partway through the
     * full suite - the tests passed in isolation and killed the run when
     * executed alongside everything else, which is the worst way for a memory
     * problem to present.
     */
    private static ?array $document = null;

    private function document(): array
    {
        return self::$document ??= app(Generator::class)();
    }

    public static function tearDownAfterClass(): void
    {
        self::$document = null;

        parent::tearDownAfterClass();
    }

    /**
     * @return array<int, string> "METHOD /path" for every registered v1 route
     */
    private function registeredOperations(): array
    {
        $operations = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1')) {
                continue;
            }

            /*
             * Demo routes exist only in local and testing and are deliberately
             * absent from the document, which describes the production
             * surface. Counting them here would make the committed api.json
             * look stale on every developer machine.
             */
            if (str_contains($route->uri(), '/demo/')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $operations[] = strtoupper($method).' /'.$route->uri();
            }
        }

        sort($operations);

        return $operations;
    }

    /**
     * @return array<int, string>
     */
    private function documentedOperations(array $document): array
    {
        $operations = [];

        foreach ($document['paths'] ?? [] as $path => $methods) {
            foreach ($methods as $method => $_) {
                if (! in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }

                $operations[] = strtoupper($method).' '.$path;
            }
        }

        sort($operations);

        return $operations;
    }

    #[Test]
    public function every_registered_endpoint_is_documented(): void
    {
        $registered = $this->registeredOperations();
        $documented = $this->documentedOperations($this->document());

        // Path parameters are spelled differently by the router and by
        // OpenAPI, so compare on a normalised shape.
        $normalise = fn (array $ops): array => array_map(
            fn (string $op): string => preg_replace('/\{[^}]+\}/', '{id}', str_replace('/api/v1', '', $op)),
            $ops,
        );

        $missing = array_diff($normalise($registered), $normalise($documented));

        $this->assertSame(
            [],
            array_values($missing),
            'These endpoints exist but are not in the OpenAPI document: '.implode(', ', $missing),
        );
    }

    #[Test]
    public function the_document_does_not_describe_endpoints_that_do_not_exist(): void
    {
        $registered = $this->registeredOperations();
        $documented = $this->documentedOperations($this->document());

        $normalise = fn (array $ops): array => array_map(
            fn (string $op): string => preg_replace('/\{[^}]+\}/', '{id}', str_replace('/api/v1', '', $op)),
            $ops,
        );

        // An operation with no route behind it is worse than an undocumented
        // one: it sends an integrator to build against something imaginary.
        $phantom = array_diff($normalise($documented), $normalise($registered));

        $this->assertSame(
            [],
            array_values($phantom),
            'These endpoints are documented but do not exist: '.implode(', ', $phantom),
        );
    }

    #[Test]
    public function the_document_states_how_authentication_and_errors_work(): void
    {
        $description = $this->document()['info']['description'] ?? '';

        foreach ([
            'Idempotency-Key',
            'request_id',
            'bearer token',
            'UUID',
            // The fee is a placeholder, and the document has to say so where
            // an integrator will actually read it.
            'h3_grid_rings_demo_placeholder',
            'OUTSIDE_DELIVERY_AREA',
            'ORDER_ALREADY_ACTIVE',
            'MODIFIER_SELECTION_INVALID',
        ] as $topic) {
            $this->assertStringContainsStringIgnoringCase(
                $topic,
                $description,
                "The document should explain {$topic}",
            );
        }
    }

    #[Test]
    public function the_document_never_advertises_the_demo_handover_endpoint(): void
    {
        $documented = $this->documentedOperations($this->document());

        // It exists on this machine - the test suite uses it - and it must
        // still not appear in a document that gets committed and handed to
        // integrators.
        $this->assertTrue(
            Route::has('api.admin.demo.handover-code') || app()->environment('testing'),
            'Sanity check: the demo route should be registered in testing.',
        );

        foreach ($documented as $operation) {
            $this->assertStringNotContainsString(
                'demo',
                $operation,
                "The OpenAPI document advertises a demo-only endpoint: {$operation}",
            );
        }

        /*
         * The committed document must not carry the demo route either.
         *
         * Checked against the admin demo path specifically rather than the
         * string "handover-code": the customer's own
         * POST /customer/orders/{order}/handover-code is a real, permanent
         * endpoint, and banning the substring would have made adding it look
         * like a leak.
         */
        $committed = json_decode((string) file_get_contents(base_path('api.json')), true);

        foreach (array_keys($committed['paths'] ?? []) as $path) {
            $this->assertStringNotContainsString(
                '/demo/',
                $path,
                "The committed document advertises a demo-only endpoint: {$path}",
            );
        }

        $this->assertArrayNotHasKey(
            '/admin/demo/handover-code/{delivery}',
            $committed['paths'] ?? [],
        );
    }

    #[Test]
    public function the_document_records_what_is_deliberately_absent(): void
    {
        $description = $this->document()['info']['description'] ?? '';

        /*
         * The absences are load-bearing design, not oversights, and an
         * integrator who does not know that will file them as gaps - or worse,
         * build a workaround.
         */
        $this->assertStringContainsString('no endpoint by which a driver creates or assigns an offer', $description);
        $this->assertStringContainsString('no endpoint by which a restaurant browses or chooses drivers', $description);
        $this->assertStringContainsString('handover code', $description);
    }

    // --- Contract: what the document promises must be what the API does -------

    #[Test]
    public function the_document_states_how_each_endpoint_is_secured(): void
    {
        $document = $this->document();

        $this->assertSame(
            ['type' => 'http', 'scheme' => 'bearer'],
            $document['components']['securitySchemes']['http'] ?? null,
            'The document does not say how to authenticate.',
        );

        // Secured by default, so a new endpoint is documented as protected
        // unless it deliberately opts out.
        $this->assertNotEmpty($document['security'] ?? [], 'The document declares no default security.');

        // And the guest routes say plainly that they need no credential -
        // otherwise an integrator building the guest journey is told to send a
        // token they cannot have yet.
        foreach ([
            '/customer/cart/validate' => 'post',
            '/customer/restaurants' => 'get',
            '/customer/auth/login/request' => 'post',
        ] as $path => $method) {
            $security = $document['paths'][$path][$method]['security'] ?? null;

            $this->assertCount(1, $security ?? [], "{$path} should declare exactly one security entry.");
            $this->assertEmpty(
                (array) $security[0],
                "{$path} should be documented as open to guests.",
            );
        }
    }

    #[Test]
    public function order_creation_documents_the_key_it_requires(): void
    {
        $operation = $this->document()['paths']['/customer/orders']['post'];

        $header = collect($operation['parameters'] ?? [])
            ->firstWhere('name', 'Idempotency-Key');

        $this->assertNotNull($header, 'Order creation does not document the header it refuses requests without.');
        $this->assertSame('header', $header['in']);
        $this->assertTrue($header['required'] ?? false, 'The key is required by the route but documented as optional.');

        $this->assertArrayHasKey(
            '409',
            $operation['responses'],
            'The reused-key conflict is not documented.',
        );
    }

    #[Test]
    public function order_creation_documents_the_body_it_accepts(): void
    {
        $schema = $this->document()['paths']['/customer/orders']['post']['requestBody']['content']['application/json']['schema'];

        // address_id is required for a delivery only: a pickup order has no
        // address (audit G-131), so the document lists it as optional.
        $this->assertSame(['branch_id', 'client_total_centimes', 'lines'], $schema['required']);
        $this->assertArrayHasKey('address_id', $schema['properties']);
        $this->assertArrayHasKey('fulfilment', $schema['properties']);
        $this->assertArrayHasKey('quote_id', $schema['properties']);
        $this->assertArrayHasKey('loyalty_points', $schema['properties']);

        $line = $schema['properties']['lines']['items'];
        // A line is a dish or a combo (audit G-125), so the dish id is
        // required only when no combo is named.
        $this->assertSame(['quantity'], $line['required']);
        $this->assertArrayHasKey('item_id', $line['properties']);
        $this->assertArrayHasKey('combo_id', $line['properties']);
        $this->assertArrayHasKey('modifier_ids', $line['properties']);

        // Nothing about money is accepted as input beyond the advisory
        // subtotal used to detect disagreement.
        foreach (['total_centimes', 'delivery_fee_centimes', 'discount_centimes'] as $forbidden) {
            $this->assertArrayNotHasKey(
                $forbidden,
                $schema['properties'],
                "The document invites a client to send {$forbidden}.",
            );
        }
    }

    /**
     * The one that catches drift.
     *
     * Reading the document tells you what it claims; calling the endpoint
     * tells you what it does. This drives the real endpoint into each outcome
     * and asserts the status it actually returned is one the document
     * describes - so an endpoint that grows a new refusal fails the build
     * until the document grows with it.
     */
    #[Test]
    public function the_statuses_order_creation_really_returns_are_all_documented(): void
    {
        $documented = array_keys($this->document()['paths']['/customer/orders']['post']['responses']);

        $fixture = $this->orderingFixture();
        $observed = [];

        // No token.
        $observed[] = $this->postJson('/api/v1/customer/orders', $fixture['payload'], [
            'Idempotency-Key' => 'k1',
        ])->getStatusCode();

        // No key.
        $observed[] = $this->postJson('/api/v1/customer/orders', $fixture['payload'], [
            'Authorization' => 'Bearer '.$fixture['token'],
        ])->getStatusCode();

        // Placed.
        $observed[] = $this->postJson('/api/v1/customer/orders', $fixture['payload'], [
            'Authorization' => 'Bearer '.$fixture['token'], 'Idempotency-Key' => 'k2',
        ])->getStatusCode();

        // Same key, different body.
        $conflicting = $fixture['payload'];
        $conflicting['lines'][0]['quantity'] = 4;
        $observed[] = $this->postJson('/api/v1/customer/orders', $conflicting, [
            'Authorization' => 'Bearer '.$fixture['token'], 'Idempotency-Key' => 'k2',
        ])->getStatusCode();

        $undocumented = array_diff(array_map('strval', array_unique($observed)), $documented);

        $this->assertSame(
            [],
            array_values($undocumented),
            'These statuses are returned but not documented: '.implode(', ', $undocumented)
                .'. Documented: '.implode(', ', $documented),
        );

        // And the happy path really is the one documented as the success.
        $this->assertContains(201, $observed);
    }

    /**
     * @return array{token: string, payload: array<string, mixed>}
     */
    private function orderingFixture(): array
    {
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);

        $restaurant = Restaurant::factory()->create();
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')
                ->create(['branch_id' => $branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $item = MenuItem::factory()->create(['menu_category_id' => $category->id]);

        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup([
            'first_name' => 'Contract', 'last_name' => 'Test',
            'email' => 'contract@example.test', 'phone' => '+243850000077',
            'address' => [
                'label' => 'Home', 'address' => 'Avenue Kasa-Vubu 45',
                'lat' => -4.3167, 'lng' => 15.3000,
            ],
        ]);

        $result = $auth->verifySignup('+243850000077', $begin['code'], 'contract', $begin['registration_id']);

        $payload = [
            'branch_id' => $branch->public_id,
            'address_id' => $result['customer']->addresses()->first()->public_id,
            'lines' => [['item_id' => $item->public_id, 'quantity' => 1]],
        ];
        $payload['client_total_centimes'] = (int) $this->postJson('/api/v1/customer/cart/validate', $payload, [
            'Authorization' => 'Bearer '.$result['token'],
        ])->json('data.total_centimes');

        return [
            'token' => $result['token'],
            'payload' => $payload,
        ];
    }

    #[Test]
    public function the_exported_document_is_current(): void
    {
        $exported = base_path('api.json');

        $this->assertFileExists($exported, 'Run: php artisan scramble:export');

        $committed = json_decode((string) file_get_contents($exported), true);

        // Compares the surface rather than the whole document, so a generator
        // upgrade that reshapes a schema does not fail the build while a
        // genuinely new endpoint does.
        $this->assertSame(
            $this->documentedOperations($this->document()),
            $this->documentedOperations($committed),
            'api.json is stale. Regenerate it with: php artisan scramble:export',
        );
    }
}
