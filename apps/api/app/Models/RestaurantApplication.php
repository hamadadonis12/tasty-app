<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A restaurant asking to join TastyLife (audit G-120).
 *
 * @property int $id
 * @property string $public_id
 * @property string $restaurant_name
 * @property string $contact_name
 * @property string $email
 * @property string $phone
 * @property string $city
 * @property string $address
 * @property ?string $cuisine
 * @property int $branch_count
 * @property ?string $message
 * @property string $status
 * @property ?string $decision_reason
 * @property ?int $decided_by
 * @property ?Carbon $decided_at
 * @property ?int $restaurant_id
 * @property ?Carbon $created_at
 * @property list<array<string, mixed>>|null $resubmissions
 * @property ?Carbon $resubmitted_at
 */
class RestaurantApplication extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $application) => $application->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'branch_count' => 'integer', 'resubmissions' => 'array', 'resubmitted_at' => 'datetime'];
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
