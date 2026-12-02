<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_codes', function (Blueprint $table): void {
            $table->id();

            // E.164, normalised before storage so "+243 90 000 0001" and
            // "+243900000001" are the same row rather than two.
            $table->string('phone', 20)->index();

            // login | signup. A code issued to sign in must not complete a
            // registration, and vice versa.
            $table->string('purpose', 20);

            /*
             * Only a hash. The plaintext exists for the length of one request,
             * long enough to hand to the SMS provider, and is then
             * unrecoverable - so a database dump does not contain a set of
             * working credentials.
             */
            $table->string('code_hash');

            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('locked_at')->nullable();

            // Which pending registration this code belongs to, for signup.
            $table->unsignedBigInteger('pending_registration_id')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index(['phone', 'purpose', 'consumed_at']);
        });

        /*
         * A registration that has been described but not yet proven.
         *
         * Held here rather than as an inactive user, so an unverified signup
         * cannot occupy an email address or a phone number that someone else
         * is entitled to, and so abandoned attempts expire rather than
         * accumulating as dormant accounts.
         */
        Schema::create('pending_registrations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->string('first_name');
            $table->string('last_name');
            $table->string('email');
            $table->string('phone', 20)->index();

            // The first delivery address, kept alongside the registration and
            // written only once the phone is verified.
            $table->jsonb('address')->nullable();

            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->string('first_name')->nullable()->after('name');
            $table->string('last_name')->nullable()->after('first_name');
            $table->string('email')->nullable()->after('last_name');
            $table->timestamp('phone_verified_at')->nullable()->after('phone');
            $table->foreignId('default_address_id')->nullable()->after('phone_verified_at');

            $table->unique('phone');
            $table->unique('email');
        });

        Schema::table('customer_addresses', function (Blueprint $table): void {
            // The structured parts a Kinshasa courier actually needs. Street
            // text alone does not find a flat on the third floor behind a blue
            // gate.
            $table->string('commune')->nullable()->after('address');
            $table->string('neighbourhood')->nullable()->after('commune');
            $table->string('building')->nullable()->after('neighbourhood');
            $table->string('unit')->nullable()->after('building');
            $table->string('floor')->nullable()->after('unit');
            $table->string('landmark')->nullable()->after('floor');
            $table->boolean('is_default')->default(false)->after('landmark');
        });
    }

    public function down(): void
    {
        Schema::table('customer_addresses', function (Blueprint $table): void {
            $table->dropColumn(['commune', 'neighbourhood', 'building', 'unit', 'floor', 'landmark', 'is_default']);
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropUnique(['phone']);
            $table->dropUnique(['email']);
            $table->dropColumn([
                'first_name', 'last_name', 'email', 'phone_verified_at', 'default_address_id',
            ]);
        });

        Schema::dropIfExists('pending_registrations');
        Schema::dropIfExists('otp_codes');
    }
};
