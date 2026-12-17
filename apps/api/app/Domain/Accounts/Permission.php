<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

/**
 * Explicit permissions.
 *
 * Authorization is checked against these on the server for every request. The
 * portals also use them to decide what to render, but hiding a button is a
 * courtesy, never a control - each denial has a test that calls the endpoint
 * directly with the wrong role.
 */
enum Permission: string
{
    // --- Restaurant-facing -------------------------------------------------
    case OwnerBranchView = 'owner.branch.view';
    case OwnerOrderView = 'owner.order.view';
    case OwnerOrderStage = 'owner.order.stage';
    case OwnerOrderCancel = 'owner.order.cancel';
    case OwnerMenuManage = 'owner.menu.manage';
    case OwnerInventoryManage = 'owner.inventory.manage';
    case OwnerHoursManage = 'owner.hours.manage';
    case OwnerStaffManage = 'owner.staff.manage';
    case OwnerReportView = 'owner.report.view';
    // Settlement statements, commission and disputes (audit G-110, G-123).
    case OwnerFinanceView = 'owner.finance.view';

    // --- Driver-facing -----------------------------------------------------
    case DriverSelfManage = 'driver.self.manage';

    // --- Fleet partners (docs/fleet/README.md) ----------------------------
    // Run one's own fleet in the fleet portal. What a member may do inside
    // it (money, team) follows their role in the fleet, owner or dispatcher.
    case FleetOperate = 'fleet.operate';

    // --- Customer-facing ---------------------------------------------------
    case CustomerSelfManage = 'customer.self.manage';

    // --- Administrative ----------------------------------------------------
    case AdminDashboardView = 'admin.dashboard.view';
    case AdminRestaurantManage = 'admin.restaurant.manage';
    case AdminRestaurantStatus = 'admin.restaurant.status';
    case AdminOwnerManage = 'admin.owner.manage';
    case AdminAdministratorManage = 'admin.administrator.manage';
    case AdminDriverView = 'admin.driver.view';

    /**
     * Watching drivers move on a map.
     *
     * Its own permission because it is continuous observation of where a
     * person is, which is a different thing from seeing that they are on
     * shift. Operations needs it; most administrators do not.
     */
    case AdminDriverLiveLocation = 'drivers.live_location.view';

    /**
     * Separate from AdminDriverView on purpose: identity documents are the
     * most sensitive data in the system, and seeing the driver roster is not a
     * reason to see someone's papers.
     */
    case AdminDriverKycReview = 'admin.driver.kyc.review';
    case AdminDriverKycDecide = 'admin.driver.kyc.decide';

    // Driver agreements and payout accounts (tracker G-121). Publishing the
    // terms every driver must accept is a legal act; seeing a driver's full
    // mobile money or bank number, and confirming it, is a money one. Both
    // are kept apart from seeing the roster.
    case AdminDriverAgreementManage = 'admin.driver.agreement.manage';
    case AdminDriverPayoutVerify = 'admin.driver.payout.verify';

    case AdminOrderView = 'admin.order.view';
    case AdminDeliveryView = 'admin.delivery.view';
    case AdminDispatchView = 'admin.dispatch.view';
    case AdminDeliveryIntervene = 'admin.delivery.intervene';
    case AdminPromotionManage = 'admin.promotion.manage';
    case AdminAuditView = 'admin.audit.view';
    case AdminReportView = 'admin.report.view';
    case AdminEarningsView = 'admin.earnings.view';
    case AdminFeatureManage = 'admin.feature.manage';

    // Delivery fees and tax rates (audit G-115).
    case AdminPricingManage = 'admin.pricing.manage';

    // Fraud and risk flags and their thresholds (audit G-118).
    case AdminRiskManage = 'admin.risk.manage';
    // Catalogue, growth, money and support (audit G-111, G-117, G-122,
    // G-110, G-123, G-127, G-129).
    case AdminCityManage = 'admin.city.manage';
    case AdminCatalogueManage = 'admin.catalogue.manage';
    case AdminFinanceManage = 'admin.finance.manage';
    case AdminDisputeManage = 'admin.dispute.manage';
    case AdminGrowthManage = 'admin.growth.manage';
    case AdminSupportManage = 'admin.support.manage';

    // Support tools (tracker G-129, G-127/#51). Each is a bigger step than
    // looking: giving a customer points, taking whole lists away as files,
    // and writing to thousands of phones at once.
    case AdminCustomerCredit = 'admin.customer.credit';
    case AdminDataExport = 'admin.data.export';
    case AdminBroadcastSend = 'admin.broadcast.send';
    // Customers' phone numbers and emails in downloaded lists (NF-169). A
    // download leaves them out unless it asks for them and the reader holds
    // this; administrators given single permissions do not get it with
    // admin.data.export.
    case AdminCustomerContactExport = 'admin.customer.contact.export';
    // A customer's or driver's full phone number on the console's pages.
    // They are shown masked; "Show number" needs this and is audited.
    case AdminContactReveal = 'admin.contact.reveal';
    // Partner apps, API keys and webhooks (tracker G-126).
    case AdminPartnerManage = 'admin.partner.manage';
    // Which network addresses may use the admin console, and deciding on
    // "Request access" (docs/ops/admin-vpn.md).
    case AdminNetworkManage = 'admin.network.manage';
    // Promoted banners on the customer app: the home carousel and the
    // "Picked for you" row (owner request, like HungerStation).
    case AdminAdManage = 'admin.ads.manage';
    // Customer segments and marketing campaigns (close-out). Launching one
    // also needs AdminBroadcastSend.
    case AdminMarketingManage = 'admin.marketing.manage';
    // Give a customer's payment back from a support chat (close-out), up to
    // the support limit; above it the finance permission is needed too.
    case AdminSupportRefund = 'admin.support.refund';
    // The public status page: posting an incident and marking a part of
    // the service as having trouble (staging report, finding 3). The
    // people watching operations live need it during an outage; it used to
    // need the platform-switches permission, which only Super admin holds.
    case AdminStatusPageManage = 'admin.status_page.manage';
    // Courier companies (fleet partners): create them, their portal logins,
    // which drivers work for them, and the cash they hand in.
    case AdminFleetManage = 'admin.fleet.manage';

    /**
     * Whether only TastyLife staff may hold it (tracker B1). Everything that
     * is not a restaurant's, a driver's or a customer's own permission.
     */
    public function isAdministrative(): bool
    {
        return ! str_starts_with($this->value, 'owner.')
            && $this !== self::FleetOperate
            && $this !== self::DriverSelfManage
            && $this !== self::CustomerSelfManage;
    }

    /** @return list<self> every permission an administrator's role can hold */
    public static function administrative(): array
    {
        return array_values(array_filter(self::cases(), fn (self $p): bool => $p->isAdministrative()));
    }

    /**
     * The part of the console it belongs to, so the role editor can group the
     * checklist (tracker B1). The console words each area itself.
     */
    public function area(): string
    {
        return match ($this) {
            self::AdminDashboardView, self::AdminOrderView, self::AdminDeliveryView, self::AdminDispatchView,
            self::AdminDeliveryIntervene => 'operations',
            self::AdminDriverView, self::AdminDriverLiveLocation, self::AdminDriverKycReview, self::AdminDriverKycDecide,
            self::AdminDriverAgreementManage, self::AdminDriverPayoutVerify, self::AdminFleetManage => 'drivers',
            self::AdminRestaurantManage, self::AdminRestaurantStatus, self::AdminOwnerManage,
            self::AdminCatalogueManage => 'restaurants',
            self::AdminSupportManage, self::AdminSupportRefund, self::AdminCustomerCredit, self::AdminDisputeManage,
            self::AdminContactReveal => 'support',
            self::AdminFinanceManage, self::AdminEarningsView, self::AdminPricingManage, self::AdminReportView,
            self::AdminDataExport, self::AdminCustomerContactExport => 'money',
            self::AdminPromotionManage, self::AdminGrowthManage, self::AdminAdManage, self::AdminMarketingManage,
            self::AdminBroadcastSend => 'marketing',
            self::AdminCityManage, self::AdminFeatureManage, self::AdminPartnerManage, self::AdminRiskManage,
            self::AdminStatusPageManage => 'platform',
            self::AdminAdministratorManage, self::AdminNetworkManage, self::AdminAuditView => 'security',
            default => 'own',
        };
    }

    public function describe(): string
    {
        return match ($this) {
            self::OwnerBranchView => __('View assigned restaurants and branches'),
            self::OwnerOrderView => 'View orders for an assigned branch',
            self::OwnerOrderStage => 'Move kitchen-owned order stages',
            self::OwnerOrderCancel => __('Cancel an order'),
            self::OwnerMenuManage => 'Create and edit menu categories and products',
            self::OwnerInventoryManage => 'Manage availability, stock and thresholds',
            self::OwnerHoursManage => 'Manage opening hours and temporary closures',
            self::OwnerStaffManage => 'Manage restaurant staff and their permissions',
            self::OwnerReportView => __('View branch and aggregate reports'),
            self::OwnerFinanceView => __('View settlement statements and disputes'),
            self::DriverSelfManage => 'Manage own availability, delivery and earnings',
            self::FleetOperate => __('Run their own fleet of drivers in the fleet portal'),
            self::CustomerSelfManage => 'Manage own profile, addresses, orders and rewards',
            self::AdminDashboardView => __('View operational dashboards'),
            self::AdminRestaurantManage => __('Create and edit restaurants and branches'),
            self::AdminRestaurantStatus => __('Approve, suspend or close restaurants and branches'),
            self::AdminOwnerManage => __('Manage restaurant owner accounts'),
            self::AdminAdministratorManage => __('Manage administrator accounts and permissions'),
            self::AdminDriverView => __('View the driver roster and status'),
            self::AdminDriverLiveLocation => __('Watch driver positions on the operations map'),
            self::AdminDriverKycReview => __('View driver identity documents'),
            self::AdminDriverKycDecide => __('Approve, reject or suspend drivers'),
            self::AdminDriverAgreementManage => __('Publish the driver agreement'),
            self::AdminDriverPayoutVerify => __('See and verify where drivers are paid'),
            self::AdminOrderView => __('View customers and orders'),
            self::AdminDeliveryView => __('View deliveries and their history'),
            self::AdminDispatchView => __('View dispatch offers and attempts'),
            self::AdminDeliveryIntervene => __('Cancel or reassign a delivery'),
            self::AdminPromotionManage => __('Manage manual Explore promotions'),
            self::AdminAuditView => __('View audit and security logs'),
            self::AdminReportView => __('View operational and financial reporting'),
            self::AdminEarningsView => __('View the driver earnings ledger'),
            self::AdminFeatureManage => __('Switch features on or off for everyone'),
            self::AdminPricingManage => __('Set delivery fees and tax rates'),
            self::AdminRiskManage => __('Review risk flags and set their thresholds'),
            self::AdminCityManage => __('Manage cities, districts and exchange rates'),
            self::AdminCatalogueManage => __('Manage cuisines and tags and moderate ratings'),
            self::AdminFinanceManage => __('Manage commission, settlements and reconciliation'),
            self::AdminDisputeManage => __('Investigate and resolve disputes'),
            self::AdminGrowthManage => __('Manage discount codes, referrals and loyalty tiers'),
            self::AdminSupportManage => __('Manage support cases, teams and help articles'),
            self::AdminCustomerCredit => __('Give customers goodwill points'),
            self::AdminDataExport => __('Download lists as spreadsheet files'),
            self::AdminBroadcastSend => __('Send messages to many customers or drivers'),
            self::AdminCustomerContactExport => __('Include customers\' phone numbers and emails in downloaded lists'),
            self::AdminContactReveal => __('See a customer\'s or driver\'s full phone number'),
            self::AdminPartnerManage => __('Manage partner apps, API keys and webhooks'),
            self::AdminNetworkManage => __('Decide which network addresses may use the admin console'),
            self::AdminAdManage => __('Manage promoted banners in the customer app'),
            self::AdminMarketingManage => __('Build customer segments and marketing campaigns'),
            self::AdminSupportRefund => __('Give a customer\'s payment back from a support chat'),
            self::AdminStatusPageManage => __('Post incidents on the public status page'),
            self::AdminFleetManage => __('Manage courier companies (fleet partners) and their drivers'),
        };
    }
}
