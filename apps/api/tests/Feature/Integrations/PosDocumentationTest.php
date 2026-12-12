<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The POS companies' documentation keeps up with the API: every POS
 * endpoint is in the guide (docs/integrations/pos-api.md), in the Postman
 * collection, and in the published OpenAPI document; and no credential is
 * committed in the Postman environment.
 */
final class PosDocumentationTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> method, path after /pos/locations/{location} */
    private function endpoints(): array
    {
        $found = [];
        foreach (Router::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! str_starts_with($route->uri(), 'api/v1/pos/locations/{location}')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $found[] = [$method, substr($route->uri(), strlen('api/v1/pos/locations/{location}')) ?: '/'];
            }
        }

        return $found;
    }

    private function docs(string $file): string
    {
        return (string) file_get_contents(dirname(base_path(), 2).'/docs/integrations/'.$file);
    }

    #[Test]
    public function every_endpoint_is_in_the_guide_the_postman_collection_and_the_openapi_document(): void
    {
        $guide = $this->docs('pos-api.md');
        $collection = json_decode($this->docs('postman/TastyLife-POS-API.postman_collection.json'), true);
        $openapi = json_decode($this->docs('pos-openapi.json'), true);

        $inPostman = [];
        array_walk_recursive($collection, function ($value, $key) use (&$inPostman): void {
            if ($key === 'raw' && is_string($value) && str_contains($value, '/pos/locations/{{location_id}}')) {
                $inPostman[] = strtok(substr($value, strpos($value, '{{location_id}}') + strlen('{{location_id}}')), '?') ?: '/';
            }
        });
        $inPostman = array_map(fn (string $p): string => preg_replace(['/\{\{order_id\}\}/', '/\{\{import_id\}\}/'], ['{order}', '{import}'], $p) ?? $p, $inPostman);

        $this->assertNotEmpty($this->endpoints());

        foreach ($this->endpoints() as [$method, $path]) {
            $this->assertStringContainsString("`{$method} {$path}`", $guide, "{$method} {$path} is not in docs/integrations/pos-api.md");
            $this->assertContains($path === '/' ? '/' : $path, $inPostman, "{$path} is not in the Postman collection");
            $this->assertArrayHasKey(strtolower($method), $openapi['paths']['/pos/locations/{location}'.($path === '/' ? '' : $path)] ?? [], "{$method} {$path} is not in docs/integrations/pos-openapi.json (node scripts/pos-openapi.mjs)");
        }
    }

    #[Test]
    public function the_committed_postman_environment_holds_no_credentials(): void
    {
        $environment = json_decode($this->docs('postman/TastyLife-POS-Sandbox.postman_environment.json'), true);

        foreach ($environment['values'] as $value) {
            $this->assertDoesNotMatchRegularExpression('/tlp_[a-z0-9]{8,}_|whsec_[A-Za-z0-9]{10,}/', (string) $value['value'], "{$value['key']} looks like a real credential");
        }
    }
}
