<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * More than one city, and money that knows its currency (audit G-117, G-40,
 * NF-050, G-122).
 *
 * TastyLife ran as if Kinshasa were the only place on earth and the franc the
 * only money in it. A city now carries its own timezone, currency, support
 * contacts and coverage zones; restaurants, branches and drivers belong to
 * one. Kinshasa is created here as the default city and everything that
 * already exists is placed in it, so nothing behaves differently on the day
 * this ships.
 *
 * Exchange rates are typed in by an administrator - there is no rate feed -
 * and are never edited: a new rate is a new row, so every conversion can be
 * explained later from the rate that was in force at the time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cities', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // A stable handle ("kinshasa"); the name is what people read.
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->char('country_code', 2);
            $table->string('timezone', 64);
            $table->char('currency', 3);
            $table->string('support_phone', 32)->nullable();
            $table->string('support_email', 160)->nullable();
            $table->string('support_whatsapp', 32)->nullable();
            $table->boolean('active')->default(true);
            // Exactly one default: where a point outside every city's zones,
            // and every record created without a city, belongs.
            $table->boolean('is_default')->default(false);
            $table->timestampsTz();
        });

        DB::statement("alter table cities add constraint cities_currency_known check (currency in ('CDF', 'USD'))");
        DB::statement('create unique index cities_one_default on cities (is_default) where is_default');

        $now = now();
        $kinshasa = DB::table('cities')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'code' => 'kinshasa',
            'name' => 'Kinshasa',
            'country_code' => 'CD',
            'timezone' => 'Africa/Kinshasa',
            'currency' => 'CDF',
            // The contacts the customer app already showed.
            'support_phone' => '+243897005500',
            'support_email' => 'support@tastylife.cd',
            'active' => true,
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /*
         * Districts (communes in Kinshasa) as data, per city (audit G-111).
         * The app used to show a branch's name as its district.
         */
        Schema::create('districts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->string('code', 60);
            $table->string('name', 120);
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();

            $table->unique(['city_id', 'code']);
        });

        $communes = [
            'Bandalungwa', 'Barumbu', 'Bumbu', 'Gombe', 'Kalamu', 'Kasa-Vubu', 'Kimbanseke', 'Kinshasa',
            'Kintambo', 'Kisenso', 'Lemba', 'Limete', 'Lingwala', 'Makala', 'Maluku', 'Masina',
            'Matete', 'Mont-Ngafula', 'Ndjili', 'Ngaba', 'Ngaliema', 'Ngiri-Ngiri', 'Nsele', 'Selembao',
        ];
        foreach ($communes as $i => $name) {
            DB::table('districts')->insert([
                'public_id' => (string) Str::uuid(),
                'city_id' => $kinshasa,
                'code' => Str::slug($name),
                'name' => $name,
                'position' => $i,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Coverage zones belong to a city.
        Schema::table('delivery_zones', function (Blueprint $table): void {
            $table->foreignId('city_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::table('restaurants', function (Blueprint $table): void {
            $table->foreignId('city_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::table('branches', function (Blueprint $table): void {
            $table->foreignId('city_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained()->nullOnDelete();
            // The currency the branch sells in. It must be the currency its
            // restaurant's menu is priced in; the two are checked together.
            $table->char('currency', 3)->default('CDF');
        });
        DB::statement("alter table branches add constraint branches_currency_known check (currency in ('CDF', 'USD'))");

        Schema::table('drivers', function (Blueprint $table): void {
            $table->foreignId('city_id')->nullable()->constrained()->restrictOnDelete();
        });

        foreach (['delivery_zones', 'restaurants', 'branches', 'drivers'] as $t) {
            DB::table($t)->update(['city_id' => $kinshasa]);
            DB::statement("alter table \"{$t}\" alter column city_id set not null");
            DB::statement("create index if not exists {$t}_city_id_idx on \"{$t}\" (city_id)");
        }

        DB::statement('update branches set currency = restaurants.currency from restaurants where restaurants.id = branches.restaurant_id');
        DB::statement('create index if not exists branches_district_id_idx on branches (district_id)');

        /*
         * The currency a driver's payout is in. It was labelled with the
         * order's currency while being worked out in francs, so a dollar order
         * would have shown a franc amount as dollars.
         */
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->char('payout_currency', 3)->default('CDF');
        });
        DB::statement("alter table deliveries add constraint deliveries_payout_currency_known check (payout_currency in ('CDF', 'USD'))");

        /*
         * One unit of `base` is worth `rate` units of `quote`, from
         * `effective_at`. Append-only: corrections are new rows.
         */
        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->char('base_currency', 3);
            $table->char('quote_currency', 3);
            $table->decimal('rate', 20, 8);
            $table->timestampTz('effective_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->index(['base_currency', 'quote_currency', 'effective_at']);
            $table->index('created_by');
        });
        DB::statement("alter table exchange_rates add constraint exchange_rates_pair check (base_currency in ('CDF', 'USD') and quote_currency in ('CDF', 'USD') and base_currency <> quote_currency)");
        DB::statement('alter table exchange_rates add constraint exchange_rates_positive check (rate > 0)');
        DB::statement(<<<'SQL'
            create or replace function exchange_rates_append_only() returns trigger language plpgsql as $$
            begin
                raise exception 'exchange rates are history: add a new rate instead of changing one';
            end $$
        SQL);
        DB::statement('create trigger exchange_rates_no_update before update on exchange_rates for each row execute function exchange_rates_append_only()');
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('exchange_rates');

        DB::statement('drop trigger if exists exchange_rates_no_update on exchange_rates');
        DB::statement('drop function if exists exchange_rates_append_only()');
        Schema::dropIfExists('exchange_rates');
        Schema::table('deliveries', fn (Blueprint $t) => $t->dropColumn('payout_currency'));
        Schema::table('drivers', fn (Blueprint $t) => $t->dropConstrainedForeignId('city_id'));
        Schema::table('branches', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('district_id');
            $t->dropConstrainedForeignId('city_id');
            $t->dropColumn('currency');
        });
        Schema::table('restaurants', fn (Blueprint $t) => $t->dropConstrainedForeignId('city_id'));
        Schema::table('delivery_zones', fn (Blueprint $t) => $t->dropConstrainedForeignId('city_id'));
        Schema::dropIfExists('districts');
        Schema::dropIfExists('cities');
    }
};
