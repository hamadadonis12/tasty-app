<?php

declare(strict_types=1);

namespace App\Models;

use App\Application\Menus\BranchMenus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MenuCategory extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (self $m): void {
            $m->public_id ??= (string) Str::uuid();

            // A section created without a menu goes on the restaurant's
            // first one, so callers that predate menus keep working
            // (restaurant ops, item 4).
            if ($m->getAttribute('menu_id') === null) {
                $m->setAttribute('menu_id', app(BranchMenus::class)->defaultMenu((int) $m->getAttribute('restaurant_id'))->id);
            }
        });
    }

    /** @return BelongsTo<Menu, $this> */
    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class)->withTrashed();
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    /** @return HasMany<MenuAvailabilityWindow, $this> */
    public function windows(): HasMany
    {
        return $this->hasMany(MenuAvailabilityWindow::class)->orderBy('weekday')->orderBy('starts_at');
    }

    /** @return HasMany<MenuItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class)->orderBy('position');
    }
}
