<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nothing routine may erase an order, a delivery or an earning.
 *
 * Orders cascaded from branches and customers, deliveries cascaded from
 * orders, and earnings cascaded from deliveries and drivers. So deleting one
 * branch - a closure, a data-entry correction, a tidy-up - silently destroyed
 * every order it ever took, every delivery that carried one, the events
 * proving what happened and the money owed to the drivers who did the work.
 * Deleting a restaurant did the same through its branches. There was no error
 * and no trace: the rows simply stopped existing.
 *
 * These parents are now restricted, so the attempt fails loudly instead. A
 * branch that is closing is decommissioned through its status, which is what
 * `status` and the closure endpoints are for, and a customer who wants to
 * leave should have their personal details anonymised while the order and
 * financial records that outlive the account are kept - a flow this does not
 * implement, but no longer stands in the way of.
 *
 * What still cascades, deliberately: an order's own items, modifiers and
 * events, and a delivery's own events and dispatch rows. Those are parts of
 * the record rather than records in their own right, and the record they
 * belong to can no longer be deleted out from under them.
 */
return new class extends Migration
{
    /**
     * @var array<int, array{0: string, 1: string, 2: string, 3: string}>
     *                                                                    child table, column, parent table, previous rule
     */
    private array $links = [
        ['orders', 'branch_id', 'branches', 'cascade'],
        ['orders', 'customer_id', 'customers', 'cascade'],
        ['deliveries', 'order_id', 'orders', 'cascade'],
        ['driver_earnings', 'delivery_id', 'deliveries', 'cascade'],
        ['driver_earnings', 'driver_id', 'drivers', 'cascade'],
        ['loyalty_entries', 'customer_id', 'customers', 'cascade'],
    ];

    public function up(): void
    {
        foreach ($this->links as [$table, $column, $parent]) {
            $this->relink($table, $column, $parent, 'restrict');
        }
    }

    public function down(): void
    {
        foreach ($this->links as [$table, $column, $parent, $previous]) {
            $this->relink($table, $column, $parent, $previous);
        }
    }

    /**
     * Replace the constraint by name, whatever it is currently called.
     *
     * Laravel's default naming is predictable, but a constraint created with
     * an explicit index name is not - so the name is read from the catalogue
     * rather than assumed.
     */
    private function relink(string $table, string $column, string $parent, string $rule): void
    {
        $name = DB::scalar(
            "select tc.constraint_name
             from information_schema.table_constraints tc
             join information_schema.key_column_usage kcu on tc.constraint_name = kcu.constraint_name
             where tc.constraint_type = 'FOREIGN KEY'
               and tc.table_name = ?
               and kcu.column_name = ?",
            [$table, $column],
        );

        if ($name === null) {
            return;
        }

        DB::statement("alter table {$table} drop constraint \"{$name}\"");
        DB::statement(
            "alter table {$table} add constraint \"{$name}\" foreign key ({$column}) ".
            "references {$parent} (id) on delete ".($rule === 'restrict' ? 'restrict' : 'cascade')
        );
    }
};
