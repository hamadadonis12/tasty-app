<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Domain\Drivers\DriverCard;
use App\Domain\Drivers\DriverCards;
use App\Domain\Drivers\VehicleType;
use App\Models\Driver;
use App\Models\DriverVehicle;
use App\Models\User;

/**
 * What a customer may see of the driver carrying their order (DriverCards):
 * first name, and the active vehicle's model and plate. Read here, in the
 * module that owns drivers and vehicles, so other modules never read those
 * tables themselves.
 */
final class CustomerFacingDrivers implements DriverCards
{
    public function forCustomer(int $driverId): ?DriverCard
    {
        $driver = Driver::with(['user', 'activeVehicle'])->find($driverId);

        if ($driver === null) {
            return null;
        }

        $user = $driver->getRelationValue('user');
        $name = $user instanceof User ? trim((string) $user->getAttribute('name')) : '';
        $vehicle = $driver->getRelationValue('activeVehicle');
        $vehicle = $vehicle instanceof DriverVehicle ? $vehicle : null;
        $type = $vehicle?->getAttribute('type');

        return new DriverCard(
            firstName: $name === '' ? '' : (string) strtok($name, ' '),
            vehicleType: $type instanceof VehicleType ? $type : null,
            vehicleModel: self::text($vehicle?->getAttribute('model')),
            plate: self::text($vehicle?->getAttribute('plate')),
            // No customer-facing photo of drivers exists yet (DriverCard).
            avatarKey: null,
        );
    }

    private static function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
