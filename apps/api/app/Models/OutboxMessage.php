<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A domain event waiting for, or done with, its trip to Kafka (audit G-87).
 * Written only by DomainEvents, moved on only by OutboxRelay.
 *
 * @property array<string, mixed> $payload
 * @property array<string, string> $headers
 */
final class OutboxMessage extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    public const PENDING = 'pending';

    public const PUBLISHED = 'published';

    public const DEAD = 'dead';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'headers' => 'array',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'published_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
