<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * One record per phone install, kept from sign-up on.
 *
 * Every sign-up and sign-in now records which system the phone runs (iOS,
 * Android, or Huawei without Google services), its model and versions, and
 * its push token when it has one. The token can be missing - a phone only
 * gets one once Firebase or Huawei Push Kit is set up - so it is optional and
 * the install id is what identifies the phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('token', 4096)->nullable()->change();
            $table->string('install_id', 64)->nullable();
            // fcm (Google and Apple through Firebase), hms (Huawei Push Kit).
            $table->string('push_service', 8)->nullable();
            $table->string('model', 80)->nullable();
            $table->string('os_version', 40)->nullable();
            $table->string('app_version', 20)->nullable();
            $table->boolean('registered_at_signup')->default(false);

            $table->unique(['app', 'install_id']);
        });

        DB::statement('alter table device_tokens drop constraint if exists device_tokens_platform_check');
        DB::statement("alter table device_tokens add constraint device_tokens_platform_check check (platform in ('ios', 'android', 'huawei', 'web'))");
        DB::statement("alter table device_tokens add constraint device_tokens_push_service_check check (push_service is null or push_service in ('fcm', 'hms'))");
        DB::statement('alter table device_tokens add constraint device_tokens_identified check (token is not null or install_id is not null)');
    }

    public function down(): void
    {
        DB::statement('alter table device_tokens drop constraint if exists device_tokens_identified');
        DB::statement('alter table device_tokens drop constraint if exists device_tokens_push_service_check');
        DB::statement('alter table device_tokens drop constraint if exists device_tokens_platform_check');
        DB::statement("alter table device_tokens add constraint device_tokens_platform_check check (platform in ('ios', 'android', 'web'))");

        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropUnique(['app', 'install_id']);
            $table->dropColumn(['install_id', 'push_service', 'model', 'os_version', 'app_version', 'registered_at_signup']);
        });
    }
};
