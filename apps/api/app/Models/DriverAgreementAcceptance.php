<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A driver accepting one version of the agreement (tracker G-121): when,
 * from which address and on which phone.
 */
class DriverAgreementAcceptance extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<DriverAgreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(DriverAgreement::class, 'driver_agreement_id');
    }
}
