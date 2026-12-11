<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedAddressJson;
use App\Casts\EncryptedText;
use App\Models\Concerns\HasEncryptedPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PendingRegistration extends Model
{
    use HasEncryptedPhone;
    use HasFactory;
    use MassPrunable;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            // Encrypted (tracker G-71).
            'phone' => EncryptedText::class,
            'address' => EncryptedAddressJson::class,
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function isLive(): bool
    {
        return $this->completed_at === null && $this->expires_at->isFuture();
    }

    /**
     * Two days.
     *
     * Abandoned signups hold a name, an email, a phone number and sometimes a
     * home address for somebody who never became a customer.
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(2));
    }
}
