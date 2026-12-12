<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Application\Cities\CityDirectory;
use App\Models\Branch;
use App\Models\Menu;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * When a dish is served - breakfast only, lunch on weekdays (audit G-125).
 *
 * A dish with serving windows of its own follows them. Otherwise it follows
 * its category's, and otherwise its menu's - a breakfast menu served 07:00
 * to 11:00 (restaurant ops, item 4). With none, it is served whenever the
 * branch is open, so every menu that existed before this behaves as it did.
 *
 * Windows are in the branch's own local time, Monday = 0 as in branch_hours.
 */
final class MenuSchedule
{
    /**
     * The windows that govern this dish: its own, or its category's.
     *
     * @return Collection<int, MenuAvailabilityWindow>
     */
    public function windowsFor(MenuItem $item): Collection
    {
        $own = $item->relationLoaded('windows') ? $item->getRelationValue('windows') : $item->windows()->get();

        if ($own->isNotEmpty()) {
            return $own;
        }

        $category = $item->getRelationValue('category');

        if (! $category instanceof MenuCategory) {
            return collect();
        }

        $ofCategory = $category->relationLoaded('windows') ? $category->getRelationValue('windows') : $category->windows()->get();

        if ($ofCategory->isNotEmpty()) {
            return $ofCategory;
        }

        return $this->windowsOfMenu($category);
    }

    /**
     * A menu's own serving times (a breakfast menu).
     *
     * @return Collection<int, MenuAvailabilityWindow>
     */
    private function windowsOfMenu(MenuCategory $category): Collection
    {
        $menuId = $category->getAttribute('menu_id');

        if ($menuId === null) {
            return collect();
        }

        if ($category->relationLoaded('menu')) {
            $menu = $category->getRelationValue('menu');

            return $menu instanceof Menu
                ? ($menu->relationLoaded('windows') ? $menu->getRelationValue('windows') : $menu->windows()->get())
                : collect();
        }

        return MenuAvailabilityWindow::where('menu_id', $menuId)->orderBy('weekday')->orderBy('starts_at')->get();
    }

    public function isServedNow(MenuItem $item, Branch $branch, ?CarbonImmutable $at = null): bool
    {
        $windows = $this->windowsFor($item);

        if ($windows->isEmpty()) {
            return true;
        }

        $local = ($at ?? CarbonImmutable::now('UTC'))->setTimezone($this->timezone($branch));
        $weekday = $local->dayOfWeekIso - 1;
        $time = $local->format('H:i:s');

        foreach ($windows as $window) {
            if ((int) $window->getAttribute('weekday') === $weekday
                && $time >= $this->time($window->getAttribute('starts_at'))
                && $time < $this->time($window->getAttribute('ends_at'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * When a dish that is not served now is next served, within a week, or
     * null when it is served now or has no serving times (customer app audit
     * P0 item 3: "Available from 07:00" rather than "Sold out").
     */
    public function nextServedAt(MenuItem $item, Branch $branch, ?CarbonImmutable $at = null): ?CarbonImmutable
    {
        $windows = $this->windowsFor($item);
        $at ??= CarbonImmutable::now('UTC');

        if ($windows->isEmpty() || $this->isServedNow($item, $branch, $at)) {
            return null;
        }

        $local = $at->setTimezone($this->timezone($branch));
        $best = null;

        for ($offset = 0; $offset <= 7; $offset++) {
            $day = $local->startOfDay()->addDays($offset);
            $weekday = $day->dayOfWeekIso - 1;

            foreach ($windows as $window) {
                if ((int) $window->getAttribute('weekday') !== $weekday) {
                    continue;
                }

                [$h, $m] = array_map('intval', explode(':', $this->time($window->getAttribute('starts_at'))));
                $start = $day->setTime($h, $m);

                if ($start->gt($local) && ($best === null || $start->lt($best))) {
                    $best = $start;
                }
            }

            if ($best !== null) {
                return $best->utc();
            }
        }

        return null;
    }

    /**
     * The windows as the apps show them.
     *
     * @param  Collection<int, MenuAvailabilityWindow>  $windows
     * @return list<array{weekday: int, starts_at: string, ends_at: string}>
     */
    public static function present(Collection $windows): array
    {
        return $windows->map(fn (MenuAvailabilityWindow $w): array => [
            'weekday' => (int) $w->getAttribute('weekday'),
            'starts_at' => substr((string) $w->getAttribute('starts_at'), 0, 5),
            'ends_at' => substr((string) $w->getAttribute('ends_at'), 0, 5),
        ])->values()->all();
    }

    private function timezone(Branch $branch): string
    {
        return (string) ($branch->getAttribute('timezone') ?: app(CityDirectory::class)->timezone((int) $branch->getAttribute('city_id')));
    }

    private function time(mixed $value): string
    {
        $s = (string) $value;

        return strlen($s) === 5 ? $s.':00' : substr($s, 0, 8);
    }
}
