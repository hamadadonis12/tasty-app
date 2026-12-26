<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\FleetDriverNoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** The delivery company's own note about one of its drivers. Never shown to the driver. */
class FleetDriverNote extends Model
{
    /** @use HasFactory<FleetDriverNoteFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->setAttribute('public_id', $m->getAttribute('public_id') ?? (string) Str::uuid()));
    }
}
