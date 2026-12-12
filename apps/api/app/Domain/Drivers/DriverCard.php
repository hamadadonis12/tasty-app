<?php

declare(strict_types=1);

namespace App\Domain\Drivers;

/**
 * What a customer may see of the driver carrying their order: the first
 * name, to greet them at the gate, and the vehicle's model and plate, to
 * recognise it in the street (the iPhone Live Activity and the Android
 * order card). Never a surname, a phone number or a document.
 *
 * $avatarKey names a photo the customer may see; null while drivers have no
 * customer-facing photo (their KYC photo is an identity document and is
 * never shown).
 */
final readonly class DriverCard
{
    public function __construct(
        public string $firstName,
        public ?VehicleType $vehicleType = null,
        public ?string $vehicleModel = null,
        public ?string $plate = null,
        public ?string $avatarKey = null,
    ) {}
}
