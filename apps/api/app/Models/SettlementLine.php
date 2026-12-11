<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One order, delivery or adjustment on a statement.
 */
class SettlementLine extends Model
{
    use HasFactory;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
            'gross_minor' => 'integer',
            'commission_minor' => 'integer',
            'adjustment_minor' => 'integer',
            'net_minor' => 'integer',
        ];
    }

    /** @return BelongsTo<SettlementStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(SettlementStatement::class, 'settlement_statement_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Delivery, $this> */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }
}
