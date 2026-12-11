<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every model has test data (tracker G-177).
 *
 * Each model under app/Models can be made with Model::factory()->create()
 * against the real schema - foreign keys, checks and all - so a test that
 * needs a payment or a dispute asks for one instead of writing the row by
 * hand. A new model without a factory fails here.
 */
final class EveryModelHasAFactoryTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{class-string<Model>}> */
    public static function models(): iterable
    {
        foreach (glob(dirname(__DIR__, 3).'/app/Models/*.php') ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                yield basename($file, '.php') => [$class];
            }
        }
    }

    /** @param  class-string<Model>  $model */
    #[Test]
    #[DataProvider('models')]
    public function the_model_can_be_made_from_its_factory(string $model): void
    {
        $this->assertContains(HasFactory::class, class_uses_recursive($model), "{$model} needs `use HasFactory;` and a factory in database/factories.");

        $this->seedRoles();
        $made = $model::factory()->create();

        $this->assertTrue($made->exists);
        $this->assertNotNull($model::query()->find($made->getKey()));
    }
}
