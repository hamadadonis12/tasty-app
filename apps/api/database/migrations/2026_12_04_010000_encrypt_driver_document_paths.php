<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where each driver's identity document is stored, encrypted with the app's
 * key (audit G-71). The files themselves were already encrypted; the path
 * names the driver, so a database dump alone no longer says whose papers
 * sit where.
 *
 * Expand-only and backward compatible in data terms: the column widens to
 * text (ciphertext is longer than 255 characters) and existing paths are
 * encrypted in place. The model reads it through an "encrypted" cast.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_documents', function ($table): void {
            $table->text('file_path')->change();
        });

        DB::table('driver_documents')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                $path = (string) $row->file_path;

                if (self::isEncrypted($path)) {
                    continue;
                }

                DB::table('driver_documents')->where('id', $row->id)
                    ->update(['file_path' => Crypt::encryptString($path)]);
            }
        });
    }

    public function down(): void
    {
        DB::table('driver_documents')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                $path = (string) $row->file_path;

                if (self::isEncrypted($path)) {
                    DB::table('driver_documents')->where('id', $row->id)
                        ->update(['file_path' => Crypt::decryptString($path)]);
                }
            }
        });

        Schema::table('driver_documents', function ($table): void {
            $table->string('file_path')->change();
        });
    }

    private static function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
};
