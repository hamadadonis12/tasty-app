<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An alert from Alertmanager that touches a public component of the status
 * page (enterprise gaps A8; docs/ops/status-page.md).
 *
 * @property int $id
 * @property string $fingerprint
 * @property string $alertname
 * @property string $component
 * @property ?string $severity
 * @property string $state
 * @property ?string $summary
 * @property ?Carbon $starts_at
 * @property ?Carbon $ends_at
 */
class StatusAlert extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }
}
