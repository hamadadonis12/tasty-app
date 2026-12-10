<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A partner system allowed to read TastyLife data and receive its webhooks
 * (tracker G-126).
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property ?string $description
 * @property list<string> $scopes
 * @property bool $platform_wide
 * @property bool $active
 */
class PartnerApp extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $app) => $app->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'platform_wide' => 'boolean',
            'active' => 'boolean',
        ];
    }

    /** @return HasMany<PartnerApiKey, $this> */
    public function keys(): HasMany
    {
        return $this->hasMany(PartnerApiKey::class);
    }

    /** @return HasMany<PartnerWebhookEndpoint, $this> */
    public function endpoints(): HasMany
    {
        return $this->hasMany(PartnerWebhookEndpoint::class);
    }
}
