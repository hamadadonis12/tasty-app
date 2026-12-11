<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing the daily reconciliation could not make agree.
 */
class ReconciliationMismatch extends Model
{
    use HasFactory;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'expected_minor' => 'integer',
            'actual_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ReconciliationReport, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(ReconciliationReport::class, 'reconciliation_report_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
