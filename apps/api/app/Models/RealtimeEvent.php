<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class RealtimeEvent extends Model
{
    use HasFactory;
    use MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }

    /**
     * Three days.
     *
     * Events are notifications that something changed, never the state
     * itself, and a client that has been away longer than this refetches
     * everything on reconnect anyway. Kept forever, this was the fastest
     * growing table in the schema: one row per audience per change.
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(3));
    }
}
