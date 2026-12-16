<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedText;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A card a customer saved for top-ups. Only what the card provider gives
 * back after the customer typed the card on the provider's own page: its
 * token reference (encrypted), the brand, the last four digits and the
 * expiry. The card number and security code never reach TastyLife.
 *
 * @property string $provider_token
 * @property Carbon|null $removed_at
 */
final class WalletCard extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['provider_token', 'provider_token_hash'];

    protected static function booted(): void
    {
        self::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'provider_token' => EncryptedText::class,
            'exp_month' => 'integer',
            'exp_year' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        $end = Carbon::create((int) $this->getAttribute('exp_year'), (int) $this->getAttribute('exp_month'), 1)?->endOfMonth();

        return $end === null || $end->isPast();
    }
}
