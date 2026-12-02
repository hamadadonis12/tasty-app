<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispatchAttemptRejection extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(DispatchAttempt::class, 'dispatch_attempt_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
