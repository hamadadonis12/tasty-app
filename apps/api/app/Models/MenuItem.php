<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MenuItem extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return [
            'image_variants' => 'array',
            'price_centimes' => 'integer',
            // Codes, translated when shown (audit G-125, NF-063).
            'allergens' => 'array',
            'dietary' => 'array',
        ];
    }

    /** @return BelongsTo<MenuCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id')->withTrashed();
    }

    /** @return HasMany<MenuItemModifierGroup, $this> */
    public function modifierGroups(): HasMany
    {
        return $this->hasMany(MenuItemModifierGroup::class)->orderBy('position');
    }

    /** @return HasMany<MenuItemPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(MenuItemPhoto::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<MenuAvailabilityWindow, $this> */
    public function windows(): HasMany
    {
        return $this->hasMany(MenuAvailabilityWindow::class)->orderBy('weekday')->orderBy('starts_at');
    }

    /** @return HasMany<BranchMenuItem, $this> */
    public function branchSettings(): HasMany
    {
        return $this->hasMany(BranchMenuItem::class);
    }
}
