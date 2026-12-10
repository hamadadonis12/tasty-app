<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedText;
use App\Models\Concerns\HasEncryptedPhone;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Customer extends Model
{
    use HasEncryptedPhone, HasFactory;

    protected $guarded = [];

    protected $hidden = ['phone_hash'];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            // Encrypted, looked up through phone_hash (tracker G-71).
            'phone' => EncryptedText::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function defaultAddress(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class, 'default_address_id');
    }

    public function isVerified(): bool
    {
        return $this->phone_verified_at !== null;
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Stored lowercase. Contact details only, never verified and not unique
     * (review L8): customers sign in by phone.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value === null ? null : mb_strtolower(trim($value)),
        );
    }
}
