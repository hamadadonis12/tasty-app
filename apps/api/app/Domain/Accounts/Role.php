<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

/**
 * The four account types. Nothing else may hold a role.
 */
enum Role: string
{
    case TastyLifeAdmin = 'tastylife_admin';
    case RestaurantOwner = 'restaurant_owner';
    case RestaurantStaff = 'restaurant_staff';
    case Driver = 'driver';

    public function label(): string
    {
        return match ($this) {
            self::TastyLifeAdmin => 'TastyLife administrator',
            self::RestaurantOwner => 'Restaurant owner',
            self::RestaurantStaff => 'Restaurant staff',
            self::Driver => 'Driver',
        };
    }

    /**
     * Portal users authenticate with a session cookie; drivers carry a bearer
     * token on a phone. The distinction decides which guard applies.
     */
    public function usesWebSession(): bool
    {
        return $this !== self::Driver;
    }

    /** @return array<int, Permission> */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::TastyLifeAdmin => Permission::cases(),

            self::RestaurantOwner => [
                Permission::OwnerBranchView,
                Permission::OwnerOrderView,
                Permission::OwnerOrderStage,
                Permission::OwnerMenuManage,
                Permission::OwnerInventoryManage,
                Permission::OwnerHoursManage,
                Permission::OwnerStaffManage,
                Permission::OwnerReportView,
            ],

            // Staff run the kitchen. They do not hire, fire or reprice.
            self::RestaurantStaff => [
                Permission::OwnerBranchView,
                Permission::OwnerOrderView,
                Permission::OwnerOrderStage,
                Permission::OwnerInventoryManage,
            ],

            self::Driver => [
                Permission::DriverSelfManage,
            ],
        };
    }
}
