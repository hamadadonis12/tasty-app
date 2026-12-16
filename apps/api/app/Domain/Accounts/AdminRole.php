<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

/**
 * The ready-made administrator roles (tracker B1).
 *
 * Before this, every administrator held every permission. Now an
 * administrator account holds one or more roles, and a role is a named set of
 * permissions. These eight come with the platform and their sets are kept
 * here, in code: RolesAndPermissionsSeeder writes them to the database, and
 * the console shows them but cannot edit them. A team that needs a different
 * mix makes its own role in the console (App\Application\Accounts\AdminRoles).
 *
 * Super admin always holds every administrative permission, including any
 * added later. Every other permission must either be in one of the other
 * roles or be listed in SUPER_ADMIN_ONLY - a test makes that choice explicit
 * for each new permission.
 */
enum AdminRole: string
{
    case SuperAdmin = 'super_admin';
    case OperationsDispatcher = 'operations_dispatcher';
    case SupportAgent = 'support_agent';
    case Finance = 'finance';
    case Marketing = 'marketing';
    case CityManager = 'city_manager';
    case RestaurantOnboarding = 'restaurant_onboarding';
    case Auditor = 'auditor';

    /**
     * Permissions only Super admin holds among the ready-made roles: the
     * ones that change who can do what, the legal texts, the whole platform's
     * switches, and lists of customers' contact details. A custom role may
     * still include them.
     */
    public const SUPER_ADMIN_ONLY = [
        Permission::AdminAdministratorManage,
        Permission::AdminNetworkManage,
        Permission::AdminFeatureManage,
        Permission::AdminPartnerManage,
        Permission::AdminCityManage,
        Permission::AdminDriverAgreementManage,
        Permission::AdminCustomerContactExport,
    ];

    /** The name the roles have in the permission tables: "admin:support_agent". */
    public function roleName(): string
    {
        return self::PREFIX.$this->value;
    }

    public const PREFIX = 'admin:';

    /** @param  string|null  $locale  null for the request's language */
    public function label(?string $locale = null): string
    {
        return match ($this) {
            self::SuperAdmin => __('Super admin', [], $locale),
            self::OperationsDispatcher => __('Operations dispatcher', [], $locale),
            self::SupportAgent => __('Support agent', [], $locale),
            self::Finance => __('Finance', [], $locale),
            self::Marketing => __('Marketing', [], $locale),
            self::CityManager => __('City manager', [], $locale),
            self::RestaurantOnboarding => __('Restaurant onboarding', [], $locale),
            self::Auditor => __('Read-only auditor', [], $locale),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SuperAdmin => __('Everything, including the team, network access and platform switches.'),
            self::OperationsDispatcher => __('Watches orders and drivers live and steps in when a delivery goes wrong.'),
            self::SupportAgent => __('Answers customers: orders, support cases and chats, goodwill points, and refunds up to the support limit. Phone numbers stay masked.'),
            self::Finance => __('Settlements, commission, payouts, fees and tax, fraud flags, reports and downloads.'),
            self::Marketing => __('Promotions, discount codes, banners, campaigns and messages to many people.'),
            self::CityManager => __('Runs the city day to day: orders, drivers, restaurants and support. Usually limited to the cities they manage.'),
            self::RestaurantOnboarding => __('Signs up restaurants: applications, papers, owners, cuisines and tags.'),
            self::Auditor => __('Can look at orders, deliveries, drivers, reports and the audit log, and change nothing.'),
        };
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::SuperAdmin => Permission::administrative(),

            self::OperationsDispatcher => [
                Permission::AdminDashboardView,
                Permission::AdminOrderView,
                Permission::AdminDeliveryView,
                Permission::AdminDispatchView,
                Permission::AdminDeliveryIntervene,
                Permission::AdminDriverView,
                Permission::AdminDriverLiveLocation,
                // A dispatcher rings the driver or the customer when a
                // delivery is stuck. Each "Show number" is audited.
                Permission::AdminContactReveal,
                // ...and tells customers on the status page when something
                // is wrong (staging report, finding 3).
                Permission::AdminStatusPageManage,
            ],

            // No contact reveal: support talks to customers through the
            // chat and sees numbers masked. Refunds are capped at the support
            // limit, because finance's permission is what lifts the cap.
            self::SupportAgent => [
                Permission::AdminDashboardView,
                Permission::AdminOrderView,
                Permission::AdminDeliveryView,
                Permission::AdminDriverView,
                Permission::AdminSupportManage,
                Permission::AdminSupportRefund,
                Permission::AdminCustomerCredit,
                Permission::AdminDisputeManage,
            ],

            self::Finance => [
                Permission::AdminDashboardView,
                Permission::AdminOrderView,
                Permission::AdminFinanceManage,
                Permission::AdminEarningsView,
                Permission::AdminReportView,
                Permission::AdminPricingManage,
                Permission::AdminDriverPayoutVerify,
                Permission::AdminDisputeManage,
                Permission::AdminDataExport,
                // Fraud flags and holds, and their thresholds.
                Permission::AdminRiskManage,
            ],

            self::Marketing => [
                Permission::AdminDashboardView,
                Permission::AdminReportView,
                Permission::AdminPromotionManage,
                Permission::AdminGrowthManage,
                Permission::AdminAdManage,
                Permission::AdminMarketingManage,
                Permission::AdminBroadcastSend,
            ],

            self::CityManager => [
                Permission::AdminDashboardView,
                Permission::AdminOrderView,
                Permission::AdminDeliveryView,
                Permission::AdminDispatchView,
                Permission::AdminDeliveryIntervene,
                Permission::AdminDriverView,
                Permission::AdminDriverLiveLocation,
                Permission::AdminDriverKycReview,
                Permission::AdminDriverKycDecide,
                Permission::AdminRestaurantManage,
                Permission::AdminRestaurantStatus,
                Permission::AdminSupportManage,
                Permission::AdminReportView,
                Permission::AdminEarningsView,
                Permission::AdminContactReveal,
                // Courier companies working in the city (docs/fleet/README.md).
                Permission::AdminFleetManage,
            ],

            self::RestaurantOnboarding => [
                Permission::AdminDashboardView,
                Permission::AdminRestaurantManage,
                Permission::AdminRestaurantStatus,
                Permission::AdminOwnerManage,
                Permission::AdminCatalogueManage,
            ],

            self::Auditor => [
                Permission::AdminDashboardView,
                Permission::AdminOrderView,
                Permission::AdminDeliveryView,
                Permission::AdminDispatchView,
                Permission::AdminDriverView,
                Permission::AdminEarningsView,
                Permission::AdminReportView,
                Permission::AdminAuditView,
            ],
        };
    }

    /** The ready-made role a permission-table role name stands for, if any. */
    public static function fromRoleName(string $name): ?self
    {
        return str_starts_with($name, self::PREFIX) ? self::tryFrom(substr($name, strlen(self::PREFIX))) : null;
    }
}
