<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedText;
use App\Models\Concerns\HasEncryptedPhone;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Typed here because the static analyser misses this column, added to an
 * existing table; the database has it as an optional varchar (tracker G-60).
 *
 * @property string|null $email
 */
class Customer extends Model
{
    use HasEncryptedPhone, HasFactory;

    /** The answers to "How did you hear about TastyLife?" at sign-up. */
    public const HEARD_FROM = ['friend', 'facebook_instagram', 'tiktok', 'store', 'street', 'restaurant', 'other'];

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
            // Codes, never sentences (TL-005).
            'dietary_preferences' => 'array',
            'avoid_allergens' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<CustomerAddress, $this> */
    public function defaultAddress(): BelongsTo
    {
        return $this->belongsTo(CustomerAddress::class, 'default_address_id');
    }

    public function isVerified(): bool
    {
        return $this->phone_verified_at !== null;
    }

    /** @return HasMany<CustomerAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    /**
     * The restaurants they marked as favourites (audit G-103), for "Download
     * my data" (staging QA Q2).
     *
     * @return BelongsToMany<Restaurant, $this>
     */
    public function favouriteRestaurants(): BelongsToMany
    {
        return $this->belongsToMany(Restaurant::class, 'customer_favourites')->withTimestamps();
    }

    /** @return HasMany<Order, $this> */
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
