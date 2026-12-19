<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Localized;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One A/B variant of a campaign's text. Owned by the Notifications module.
 */
final class MarketingVariant extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['split_percent' => 'integer'];
    }

    /**
     * The title and body in a reader's language: English, or French for
     * everyone else (the same rule as broadcasts).
     *
     * @return array{0: string, 1: string}
     */
    public function textFor(?string $locale): array
    {
        // English, Lingala, Swahili or Tshiluba when written (each falls
        // back to French), French for everyone else.
        $locale = (string) $locale;
        $language = str_starts_with($locale, 'en') ? 'en' : (in_array(strtolower(substr($locale, 0, 3) === 'lua' ? 'lua' : substr($locale, 0, 2)), Localized::MORE, true) ? $locale : 'fr');

        return [Localized::text($this, 'title', $language), Localized::text($this, 'body', $language)];
    }
}
