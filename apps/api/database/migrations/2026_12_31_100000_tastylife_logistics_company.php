<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * TastyLife's own logistics team runs the logistics portal like a delivery
 * company: one "TastyLife Logistics" company per city, whose portal shows
 * every TastyLife driver of that city (docs/fleet/README.md). Its drivers
 * stay TastyLife's (managed_by tastylife, no fleet_partner_id), so their
 * pay and cash are unchanged. Its team is added from the admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fleet_partners', function (Blueprint $table): void {
            $table->boolean('is_tastylife')->default(false);
        });
        DB::statement('create unique index fleet_partners_one_tastylife_per_city on fleet_partners (city_id) where is_tastylife');

        foreach (DB::table('cities')->pluck('id') as $cityId) {
            $named = DB::table('fleet_partners')->where('city_id', $cityId)->whereRaw('lower(name) = ?', ['tastylife logistics'])->value('id');
            if ($named !== null) {
                DB::table('fleet_partners')->where('id', $named)->update(['is_tastylife' => true]);

                continue;
            }
            DB::table('fleet_partners')->insert([
                'public_id' => (string) Str::uuid(),
                'name' => 'TastyLife Logistics',
                'city_id' => $cityId,
                'status' => 'active',
                'require_shift' => false,
                'is_tastylife' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::statement('drop index if exists fleet_partners_one_tastylife_per_city');
        Schema::table('fleet_partners', function (Blueprint $table): void {
            $table->dropColumn('is_tastylife');
        });
    }
};
