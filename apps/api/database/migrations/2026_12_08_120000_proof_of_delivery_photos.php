<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Proof of delivery (missing feature #41).
 *
 * The driver can photograph the hand-over. The photo is re-encoded (which
 * drops its EXIF block, GPS position included), encrypted and stored on the
 * private documents disk next to driver documents and failed-delivery
 * evidence. deliveries.proof_photo_path is where it is; it is emptied and the
 * file deleted after the retention period (proof_photo_removed_at says when),
 * see docs/ops/data-retention.md.
 *
 * orders.leave_at_door is the customer's request, at checkout, to have the
 * order left at the door (only for an order already paid). deliveries
 * .left_at_door records that the driver did so, which always needs a photo.
 *
 * cities.proof_photo_required overrides the platform setting for one city:
 * null follows the platform, true or false decides for that city.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table deliveries add column if not exists proof_photo_path varchar(255) null');
        DB::statement('alter table deliveries add column if not exists proof_photo_taken_at timestamp(0) with time zone null');
        DB::statement('alter table deliveries add column if not exists proof_photo_removed_at timestamp(0) with time zone null');
        DB::statement('alter table deliveries add column if not exists left_at_door boolean not null default false');

        DB::statement('alter table orders add column if not exists leave_at_door boolean not null default false');

        DB::statement('alter table cities add column if not exists proof_photo_required boolean null');
    }

    public function down(): void
    {
        if (DB::table('deliveries')->whereNotNull('proof_photo_path')->exists()) {
            throw new RuntimeException('Rolling back would lose the record of proof-of-delivery photos still kept. This migration refuses.');
        }

        DB::statement('alter table cities drop column if exists proof_photo_required');
        DB::statement('alter table orders drop column if exists leave_at_door');
        DB::statement('alter table deliveries drop column if exists left_at_door');
        DB::statement('alter table deliveries drop column if exists proof_photo_removed_at');
        DB::statement('alter table deliveries drop column if exists proof_photo_taken_at');
        DB::statement('alter table deliveries drop column if exists proof_photo_path');
    }
};
