<?php

declare(strict_types=1);

namespace App\Domain\Drivers;

enum VehicleType: string
{
    case Moto = 'moto';
    case Bicycle = 'bicycle';
    case Car = 'car';

    /**
     * Rough speed through Kinshasa traffic, used by the demo route estimator.
     * A moto filters through congestion a car sits in, which is why it is the
     * faster vehicle here despite the lower top speed.
     */
    public function averageSpeedKmh(): float
    {
        return match ($this) {
            self::Moto => 18.0,
            self::Bicycle => 11.0,
            self::Car => 14.0,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Moto => __('Motorbike'),
            self::Bicycle => __('Bicycle'),
            self::Car => __('Car'),
        };
    }
}
