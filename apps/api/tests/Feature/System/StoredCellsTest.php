<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Console\Commands\CheckDispatchReadiness;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stored map cells match the configured resolution (audit G-178).
 */
final class StoredCellsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_resolution_is_read_from_the_cell(): void
    {
        $this->assertSame(8, CheckDispatchReadiness::resolutionOf('88838e32c9fffff'));
        $this->assertSame(9, CheckDispatchReadiness::resolutionOf('89838e32c9bffff'));
    }

    #[Test]
    public function a_cell_at_the_wrong_resolution_is_reported_and_can_be_recomputed(): void
    {
        $branch = Branch::factory()->create();
        DB::table('branches')->where('id', $branch->id)->update(['h3_cell' => '89838e32c9bffff']);

        $this->artisan('dispatch:check')->expectsOutputToContain('Stored cells are not at resolution')->assertFailed();

        $this->artisan('h3:recompute')->assertSuccessful();
        $this->assertSame(8, CheckDispatchReadiness::resolutionOf((string) DB::table('branches')->where('id', $branch->id)->value('h3_cell')));
    }
}
