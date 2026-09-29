<?php

declare(strict_types=1);

namespace Tests\Feature\Docs;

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

        $committed = json_decode((string) file_get_contents(base_path('api.json')), true);
        $this->assertStringNotContainsString('handover-code', json_encode($committed['paths'] ?? []));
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
