<?php

declare(strict_types=1);

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Domain\Drivers\VehicleType;
use App\Domain\Menus\Availability;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Domain\Restaurants\RestaurantStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Money that cannot overflow, and values the database itself refuses.
 *
 * Money (row 39). Totals and payouts were 32-bit integers of centimes, which
 * tops out at 21,474,836.47 FC - about USD 7,500. A large catering order or a
 * month of a driver's earnings summed in one column could reach that. They are
 * 64-bit now, which is beyond any amount this platform will see.
 *
 * Rules (row 36). Until now every rule lived only in PHP: validation for what
 * arrives over HTTP, enums for what code writes. Anything else - a seeder, a
 * console fix, a future endpoint that forgot its validation - could write a
 * negative price, a weekday of 9, or an order status nothing recognises, and
 * the first anyone would know is a crash in a screen that read it.
 *
 * The allowed status lists are read from the PHP enums when this runs, so the
 * two start identical. Adding a case to one of those enums now needs a
 * migration that widens the matching constraint; SchemaRulesTest fails until
 * it has one, which is the point.
 */
return new class extends Migration
{
    private array $money = [
        'deliveries' => ['payout_centimes'],
        'driver_earnings' => ['amount_centimes'],
        'menu_item_modifiers' => ['price_delta_centimes'],
        'menu_items' => ['price_centimes'],
        'order_item_modifiers' => ['price_delta_centimes'],
        'order_items' => ['line_total_centimes', 'unit_price_centimes'],
        'orders' => ['delivery_fee_centimes', 'discount_centimes', 'subtotal_centimes', 'total_centimes'],
    ];

    public function up(): void
    {
        foreach ($this->money as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("alter table \"{$table}\" alter column \"{$column}\" type bigint");
            }
        }

        foreach ($this->rules() as $name => [$table, $expression]) {
            DB::statement("alter table \"{$table}\" add constraint \"{$name}\" check ({$expression})");
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->rules()) as $name) {
            [$table] = $this->rules()[$name];
            DB::statement("alter table \"{$table}\" drop constraint if exists \"{$name}\"");
        }

        // Not narrowed back to integer: a value above 2^31 written since would
        // make the rollback fail, or worse, be truncated.
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function rules(): array
    {
        return [
            // Amounts. Modifier deltas are deliberately not here: a negative
            // delta is a real option ("no side, -500 FC"). What must never go
            // negative is what somebody pays, and that is checked below.
            'menu_items_price_not_negative' => ['menu_items', 'price_centimes >= 0'],
            'order_items_quantity_positive' => ['order_items', 'quantity > 0'],
            'order_items_amounts_not_negative' => ['order_items', 'unit_price_centimes >= 0 and line_total_centimes >= 0'],
            'orders_amounts_not_negative' => ['orders',
                'subtotal_centimes >= 0 and delivery_fee_centimes >= 0 and discount_centimes >= 0 and total_centimes >= 0'],
            'deliveries_payout_not_negative' => ['deliveries', 'payout_centimes >= 0'],
            'driver_earnings_amount_not_negative' => ['driver_earnings', 'amount_centimes >= 0'],

            // Stock: null means "not counted", which is different from zero.
            'branch_menu_items_stock_not_negative' => ['branch_menu_items',
                '(stock_count is null or stock_count >= 0) and (low_stock_threshold is null or low_stock_threshold >= 0)'],

            // Shape.
            'branch_hours_weekday_in_week' => ['branch_hours', 'weekday between 0 and 6'],
            'modifier_groups_selection_range' => ['menu_item_modifier_groups', 'min_select >= 0 and min_select <= max_select'],

            // Vocabularies.
            'orders_status_known' => ['orders', $this->in('status', OrderStatus::cases())],
            'deliveries_stage_known' => ['deliveries', $this->in('stage', DeliveryStage::cases())],
            'restaurants_status_known' => ['restaurants', $this->in('status', RestaurantStatus::cases())],
            'drivers_kyc_status_known' => ['drivers', $this->in('kyc_status', KycStatus::cases())],
            'drivers_availability_known' => ['drivers', $this->in('availability', ['online', 'offline'])],
            'driver_vehicles_type_known' => ['driver_vehicles', $this->in('type', VehicleType::cases())],
            'promotions_state_known' => ['promotions', $this->in('state', PromotionState::cases())],
            'promotions_placement_known' => ['promotions', $this->in('placement', PromotionPlacement::cases())],
            'branch_menu_items_availability_known' => ['branch_menu_items', $this->in('availability', Availability::cases())],
            'dispatch_offers_status_known' => ['dispatch_offers',
                $this->in('status', ['offered', 'accepted', 'declined', 'expired', 'superseded'])],
            'restaurant_users_role_known' => ['restaurant_users', $this->in('role', ['owner', 'staff'])],
        ];
    }

    private function in(string $column, array $values): string
    {
        $list = implode(', ', array_map(
            fn ($v): string => "'".str_replace("'", "''", $v instanceof BackedEnum ? $v->value : (string) $v)."'",
            $values,
        ));

        return "\"{$column}\" in ({$list})";
    }
};
