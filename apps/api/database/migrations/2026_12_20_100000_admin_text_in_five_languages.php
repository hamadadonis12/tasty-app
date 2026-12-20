<?php

declare(strict_types=1);

use Database\Seeders\ShippedTextInFiveLanguages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Text an administrator writes for everyone, in the five languages of the
 * apps (English, French, Lingala, Swahili, Tshiluba).
 *
 * It was kept in `*_en` and `*_fr` only, so a Lingala, Swahili or Tshiluba
 * reader got the French. Each such field now has `*_ln`, `*_sw` and `*_lua`
 * beside it, left empty when not written (the reader then gets French, as
 * before: App\Support\Localized). The help articles, cuisines, tags and
 * loyalty tiers TastyLife ships with get their three translations here,
 * only where the column is still empty, so nothing an administrator wrote is
 * replaced.
 */
return new class extends Migration
{
    /** @var array<string, array<string, int|null>> table => [field => string length, or null for text] */
    private const FIELDS = [
        'help_articles' => ['title' => 160, 'body' => null],
        'cuisines' => ['name' => 80],
        'tags' => ['name' => 80],
        'loyalty_tiers' => ['name' => 60],
        'plus_plans' => ['name' => 80, 'description' => null],
        'broadcasts' => ['title' => 80, 'body' => 240],
        'marketing_variants' => ['title' => 80, 'body' => 240],
        'support_canned_replies' => ['body' => null],
    ];

    private const LANGUAGES = ['ln', 'sw', 'lua'];

    public function up(): void
    {
        foreach (self::FIELDS as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($table, $fields): void {
                foreach ($fields as $field => $length) {
                    foreach (self::LANGUAGES as $language) {
                        $column = "{$field}_{$language}";
                        if (Schema::hasColumn($table, $column)) {
                            continue;
                        }
                        $length === null ? $t->text($column)->nullable() : $t->string($column, $length)->nullable();
                    }
                }
            });
        }

        // The text TastyLife ships with (ReferenceDataSeeder also calls this,
        // for a database seeded after this migration).
        ShippedTextInFiveLanguages::apply();
    }

    public function down(): void
    {
        foreach (self::FIELDS as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($fields): void {
                foreach ($fields as $field => $length) {
                    foreach (self::LANGUAGES as $language) {
                        $t->dropColumn("{$field}_{$language}");
                    }
                }
            });
        }
    }
};
