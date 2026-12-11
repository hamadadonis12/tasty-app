<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class MenuItemModifier extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['price_delta_centimes' => 'integer'];
    }

    /** @return BelongsTo<MenuItemModifierGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(MenuItemModifierGroup::class, 'menu_item_modifier_group_id');
    }
}
