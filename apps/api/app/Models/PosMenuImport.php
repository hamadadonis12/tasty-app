<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A menu sent by a POS, checked and applied in the background.
 *
 * @property int $id
 * @property string $public_id
 * @property int $pos_connection_id
 * @property string $status queued | running | succeeded | failed
 * @property bool $dry_run
 * @property array<string, mixed> $payload
 * @property ?array<string, mixed> $summary
 * @property ?array<string, mixed> $diff
 * @property ?list<string> $warnings
 * @property ?array<string, mixed> $errors
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?Carbon $created_at
 */
class PosMenuImport extends Model
{
    use HasFactory;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $import) => $import->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'payload' => 'array',
            'summary' => 'array',
            'diff' => 'array',
            'warnings' => 'array',
            'errors' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PosConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(PosConnection::class, 'pos_connection_id');
    }
}
