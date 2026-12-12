<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * One of a restaurant's menus (restaurant ops, item 4).
 *
 * Its sections and dishes are shared by every branch it is given to, so an
 * edit changes it everywhere; a branch keeps its own price and availability
 * in branch_menu_items. Serving times on the menu itself (a breakfast menu)
 * apply to every dish on it that has none of its own or of its section.
 */
class Menu extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(fn (self $m) => $m->public_id ??= (string) Str::uuid());
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    /** @return HasMany<MenuCategory, $this> */
    public function categories(): HasMany
    {
        return $this->hasMany(MenuCategory::class)->orderBy('position');
    }

    /** @return BelongsToMany<Branch, $this> */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_menus')->withPivot('position')->withTimestamps();
    }

    /** @return HasMany<MenuAvailabilityWindow, $this> */
    public function windows(): HasMany
    {
        return $this->hasMany(MenuAvailabilityWindow::class)->orderBy('weekday')->orderBy('starts_at');
    }
}
