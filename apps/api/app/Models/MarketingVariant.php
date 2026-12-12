<?php

declare(strict_types=1);

namespace App\Models;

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
        return str_starts_with((string) $locale, 'en')
            ? [(string) $this->getAttribute('title_en'), (string) $this->getAttribute('body_en')]
            : [(string) $this->getAttribute('title_fr'), (string) $this->getAttribute('body_fr')];
    }
}
