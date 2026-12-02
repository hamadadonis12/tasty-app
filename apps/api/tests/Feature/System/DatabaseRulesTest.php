<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\Branch;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The database itself refuses values the code never writes (audit G-36), so
 * a bug or a hand-typed query cannot store them.
 */
final class DatabaseRulesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_branch_cannot_be_placed_off_the_planet(): void
    {
        $branch = Branch::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('branches')->where('id', $branch->id)->update(['lat' => 123.0]);
    }

    #[Test]
    public function the_report_indexes_exist(): void
    {
        $names = collect(DB::select("select indexname from pg_indexes where tablename = 'orders'"))->pluck('indexname');

        // Audit G-42: the owner order list and reports filter on these.
        $this->assertContains('orders_branch_placed_at_index', $names);
        $this->assertContains('orders_branch_cancelled_at_index', $names);
    }
}
