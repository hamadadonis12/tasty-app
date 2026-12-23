<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

/**
 * The account types. Nothing else may hold a role.
 */
enum Role: string
{
    case TastyLifeAdmin = 'tastylife_admin';
    case RestaurantOwner = 'restaurant_owner';
    case RestaurantStaff = 'restaurant_staff';
    case Driver = 'driver';

    /**
     * A person who orders food.
     *
     * Separate from the staff roles because everything about them is
     * different: they authenticate by SMS rather than a password, they own
     * addresses and orders rather than being scoped to a restaurant, and they
     * have no access to any operational surface at all.
     */
    case Customer = 'customer';

    /**
     * Someone who runs a courier company's drivers in the fleet portal
     * (docs/fleet/README.md). Which company, and whether they see its money,
     * is their fleet membership (owner or dispatcher).
     */
    case FleetManager = 'fleet_manager';

    public function label(): string
    {
        return match ($this) {
            self::TastyLifeAdmin => __('TastyLife administrator'),
            self::RestaurantOwner => __('Restaurant owner'),
            self::RestaurantStaff => __('Restaurant staff'),
            self::Driver => __('Driver'),
            self::Customer => __('Customer'),
            self::FleetManager => __('Delivery company manager'),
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
            /*
             * None on the account type itself (tracker B1). An administrator's
             * permissions come from the roles they are given (AdminRole and
             * the console's own roles); "tastylife_admin" only says the
             * account is staff. Before this every administrator held
             * everything; the migration that made roles gave each existing
             * one Super admin, so nobody lost access.
             */
            self::TastyLifeAdmin => [],

            self::RestaurantOwner => [
                Permission::OwnerBranchView,
                Permission::OwnerOrderView,
                Permission::OwnerOrderStage,
                Permission::OwnerOrderCancel,
                Permission::OwnerMenuManage,
                Permission::OwnerInventoryManage,
                Permission::OwnerHoursManage,
                Permission::OwnerStaffManage,
                Permission::OwnerReportView,
                Permission::OwnerFinanceView,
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

            self::Customer => [
                Permission::CustomerSelfManage,
            ],

            self::FleetManager => [
                Permission::FleetOperate,
            ],
        };
    }
}
