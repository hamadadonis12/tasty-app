<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How quickly a case of each priority must be answered and resolved (audit G-129).
 */
class SupportSlaTarget extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'response_minutes' => 'integer',
            'resolution_minutes' => 'integer',
        ];
    }
}
