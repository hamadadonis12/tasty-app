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
