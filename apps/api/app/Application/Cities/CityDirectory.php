<?php

declare(strict_types=1);

namespace App\Application\Cities;

use App\Models\City;
use App\Models\DeliveryZone;
use Illuminate\Support\Str;

/**
 * Which city something belongs to (audit G-117).
 *
 * A point belongs to the city whose active coverage zone contains its cell.
 * A point in no zone belongs to the default city, which is what every point
 * was before cities existed - so with Kinshasa alone, discovery, dispatch and
 * reports answer exactly as they did.
 */
final class CityDirectory
{
    private ?int $defaultId = null;

    /**
     * The default city.
     *
     * Kinshasa is created by its migration. It is recreated here if the row
     * is ever missing (a database emptied by a test, a restore without
     * reference data) rather than letting every new restaurant fail.
     */
    public function default(): City
    {
        $city = City::where('is_default', true)->first();

        if ($city === null) {
            $city = City::firstOrCreate(['code' => 'kinshasa'], [
                'public_id' => (string) Str::uuid(),
                'name' => 'Kinshasa',
                'country_code' => 'CD',
                'timezone' => 'Africa/Kinshasa',
                'currency' => 'CDF',
                'support_phone' => '+243897005500',
                'support_email' => 'support@tastylife.cd',
                'active' => true,
                'is_default' => true,
            ]);
        }

        $this->defaultId = (int) $city->getKey();

        return $city;
    }

    public function defaultId(): int
    {
        if ($this->defaultId !== null && City::whereKey($this->defaultId)->exists()) {
            return $this->defaultId;
        }

        return (int) $this->default()->getKey();
    }

    /**
     * The active city a person typed ("Kinshasa", " lubumbashi "), matched
     * on its name or its code, or null when it is not one TastyLife runs in.
     */
    public function named(?string $typed): ?City
    {
        $name = mb_strtolower(trim((string) $typed));

        if ($name === '') {
            return null;
        }

        return City::query()
            ->where('active', true)
            ->where(fn ($q) => $q->whereRaw('lower(name) = ?', [$name])->orWhere('code', Str::slug($name)))
            ->orderBy('id')
            ->first();
    }

    /** The city with this id, or the default city when there is none. */
    public function find(?int $cityId): City
    {
        $city = $cityId === null ? null : City::find($cityId);

        return $city instanceof City ? $city : $this->default();
    }

    /**
     * The clock a city keeps: where its days start for reports, dashboards
     * and earnings. The default city's when the city is not known.
     */
    public function timezone(?int $cityId): string
    {
        return (string) $this->find($cityId)->getAttribute('timezone');
    }

    /** The currency a city prices in, or the default city's. */
    public function currency(?int $cityId): string
    {
        return (string) $this->find($cityId)->getAttribute('currency');
    }

    /** The city whose coverage holds this H3 cell, or the default city. */
    public function forCell(string $cell): City
    {
        $zone = DeliveryZone::query()
            ->where('active', true)
            ->whereHas('cells', fn ($q) => $q->where('h3_cell', $cell))
            ->whereHas('city', fn ($q) => $q->where('active', true))
            ->orderBy('id')
            ->first();

        if ($zone !== null) {
            $city = City::find($zone->getAttribute('city_id'));

            if ($city instanceof City) {
                return $city;
            }
        }

        return $this->default();
    }
}
