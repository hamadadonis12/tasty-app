<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Undoing a schema change never deletes business records (audit NF-049).
 */
final class RollbackSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): object
    {
        return require database_path('migrations/'.$file);
    }

    #[Test]
    public function rolling_back_a_table_that_holds_records_is_refused(): void
    {
        DB::table('feature_overrides')->insert([
            'name' => 'driver_signup', 'state' => 'on', 'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $this->migration('2026_11_10_140000_create_feature_overrides_table.php')->down();
            $this->fail('The rollback should have refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('feature_overrides', $e->getMessage());
        }

        $this->assertTrue(Schema::hasTable('feature_overrides'));
        $this->assertSame(1, DB::table('feature_overrides')->count());
    }

    #[Test]
    public function every_guarded_rollback_names_the_tables_it_protects(): void
    {
        foreach ([
            '2026_11_10_110000_create_payments_tables.php' => ['payments', 'payment_events'],
            '2026_09_29_110000_create_loyalty_tables.php' => ['loyalty_entries'],
            '2026_11_10_100000_create_device_tokens_table.php' => ['device_tokens'],
        ] as $file => $tables) {
            $source = file_get_contents(database_path('migrations/'.$file));

            foreach ($tables as $table) {
                $this->assertMatchesRegularExpression(
                    "/RefuseToDropData::unlessEmpty\\([^)]*'{$table}'/",
                    $source,
                    "{$file} must refuse to drop {$table} while it holds rows.",
                );
            }
        }
    }
}
