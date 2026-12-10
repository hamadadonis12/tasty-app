<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A value administrators change without a deployment.
 *
 * @property int $id
 * @property string $key
 * @property array<string, mixed> $value
 * @property ?int $updated_by
 */
class PlatformSetting extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }
}
