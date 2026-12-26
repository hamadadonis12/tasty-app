<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\ModuleTables;

/**
 * Which module may call which (tracker G-84, G-85, G-182, G-183, G-179,
 * G-180, N-09, G-98, G-99; docs/architecture/service-boundaries.md).
 *
 * Reads the `use` statements under app/Application and app/Domain. A module
 * may call its own code, the platform (audit log, domain events, realtime
 * feed, feature flags, monitoring), the modules listed as its dependencies,
 * and any module's Domain value types (statuses, phone numbers: the shared
 * language). Anything else must be in KNOWN_EXCEPTIONS: today's cross-module
 * calls, each with the plan that removes it. A new forbidden import fails
 * here; so does an exception that is no longer needed, so the list only
 * shrinks.
 *
 * The same rule covers app/Http: each controller, resource and middleware
 * belongs to the module it serves (HTTP_MODULE), and may call only what that
 * module may call (HTTP_EXCEPTIONS today).
 *
 * And it covers data: a module's code may not use another module's models
 * or name another module's tables in a query builder (DB::table, join,
 * from) unless it may call that module. Table owners come from the
 * document's "Modules" table. Today's reads are frozen in DATA_EXCEPTIONS,
 * which also only shrinks. Relations reached through a model of one's own
 * ($order->delivery) and raw SQL strings are not seen; the foreign key
 * ratchet in tests/Feature/Architecture covers the schema side.
 */
final class ModuleBoundariesTest extends TestCase
{
    /** Namespaces under App\Application, grouped into the future services. */
    private const MODULES = [
        'Accounts' => 'Identity',
        'Customers' => 'Customers',
        'Restaurants' => 'Catalogue',
        'Menus' => 'Catalogue',
        'Promotions' => 'Catalogue',
        'Orders' => 'Ordering',
        'Payments' => 'Payments',
        'Deliveries' => 'Fulfilment',
        'Dispatch' => 'Fulfilment',
        'Handover' => 'Fulfilment',
        'Earnings' => 'Fulfilment',
        'Drivers' => 'Drivers',
        'Devices' => 'Notifications',
        'Notifications' => 'Notifications',
        'Reporting' => 'Reporting',
        // Growth (referrals, loyalty tiers, discount codes) is customer
        // marketing on top of the loyalty ledger (audit G-127).
        'Growth' => 'Customers',
        'Ratings' => 'Catalogue',
        'Settlements' => 'Payments',
        // The customer wallet: its ledger, top-ups, cards, transfers (docs/ops/wallet.md).
        'Wallet' => 'Payments',
        'Support' => 'Support',
        'Disputes' => 'Support',
        // Delivery fees, minimum orders and tax: how an order is priced (G-115).
        'Pricing' => 'Ordering',
        // Fraud and risk flags, consulted before dispatch (G-118).
        'Risk' => 'Risk',
        // The platform every module may use.
        'Audit' => 'Platform',
        'Events' => 'Platform',
        'Realtime' => 'Platform',
        'Features' => 'Platform',
        'Monitoring' => 'Platform',
        // Reference data and money arithmetic every module reads (G-117, NF-050).
        'Cities' => 'Platform',
        'Money' => 'Platform',
        // Settings an administrator changes at runtime (G-118 thresholds).
        'Settings' => 'Platform',
        // Consent records every module asks before using personal data (close-out A6).
        'Privacy' => 'Platform',
        // Partner apps, keys, the read-only partner API and webhooks (G-126).
        'Partners' => 'Partners',
        // POS connections, the POS API and its events (docs/integrations/pos-api.md).
        'Integrations' => 'Integrations',
        // Drawing delivery zones (enterprise gaps A4).
        'Zones' => 'Catalogue',
    ];

    /** Files whose namespace is not (yet) their module's. */
    private const FILE_MODULE = [
        'Customers/OrderPlacement.php' => 'Ordering',
        'Customers/CartValidator.php' => 'Ordering',
        'Customers/CatalogueCache.php' => 'Catalogue',
        'Customers/ServiceabilityService.php' => 'Catalogue',
        // The locked checkout quote (G-119) is part of placing an order.
        'Customers/QuoteBook.php' => 'Ordering',
        // Who a zone reaches: saved addresses, branches, its fee (A4).
        'Zones/ZoneImpact.php' => 'Reporting',
    ];

    /** app/Http files => the module whose work they start or show. */
    private const HTTP_MODULE = [
        'Api/V1/Admin/AccountController.php' => 'Identity',
        // Administrator roles and cities (tracker B1).
        'Api/V1/Admin/TeamController.php' => 'Identity',
        // Promoted banners in the customer app (owner request, ads).
        'Api/V1/Admin/AdBannerController.php' => 'Catalogue',
        // Business figures, customer lookup and list downloads read every module (G-82, G-129).
        'Api/V1/Admin/AnalyticsController.php' => 'Reporting',
        // Remote settings for the apps and the status page (A8).
        'Api/V1/Admin/AppSettingsController.php' => 'Platform',
        // The "Emails sent" log (staging report, finding 1).
        'Api/V1/Admin/EmailLogController.php' => 'Platform',
        'Api/V1/Admin/StatusPageController.php' => 'Platform',
        // The zone drawing tool, and its preview of who a shape reaches (A4).
        'Api/V1/Admin/ZoneController.php' => 'Catalogue',
        'Api/V1/Admin/ZonePreviewController.php' => 'Reporting',
        // Messages to many people (G-127, #51).
        'Api/V1/Admin/BroadcastController.php' => 'Notifications',
        // Customer segments and marketing campaigns (close-out).
        'Api/V1/Admin/MarketingController.php' => 'Notifications',
        'Api/V1/Admin/PushHealthController.php' => 'Notifications',
        // An order's in-app calls, for support (docs/ops/in-app-calls.md).
        'Api/V1/Admin/CallLogController.php' => 'Fulfilment',
        // An order's chat between customer and driver, for support (docs/ops/order-chat.md).
        'Api/V1/Admin/ChatLogController.php' => 'Fulfilment',
        'Api/V1/Admin/AuditController.php' => 'Platform',
        'Api/V1/Admin/CatalogueController.php' => 'Catalogue',
        'Api/V1/Admin/CityController.php' => 'Platform',
        'Api/V1/Admin/CustomerController.php' => 'Reporting',
        // "Show number" for a customer's or driver's phone: support's lookup, like the customer page.
        'Api/V1/Admin/ContactRevealController.php' => 'Reporting',
        // Goodwill points are a loyalty ledger entry (G-129).
        'Api/V1/Admin/CustomerGoodwillController.php' => 'Customers',
        'Api/V1/Admin/DashboardController.php' => 'Reporting',
        'Api/V1/Admin/DashboardSummaryController.php' => 'Reporting',
        'Api/V1/Admin/ShellController.php' => 'Reporting',
        'Api/V1/Admin/OrderOverviewController.php' => 'Reporting',
        'Api/V1/Admin/RefundsController.php' => 'Reporting',
        'Api/V1/Admin/SupportInboxController.php' => 'Reporting',
        'Api/V1/Admin/LiveExtrasController.php' => 'Reporting',
        'Api/V1/Admin/DriversBoardController.php' => 'Reporting',
        'Api/V1/Admin/RestaurantsBoardController.php' => 'Reporting',
        'Api/V1/Admin/RestaurantOverviewController.php' => 'Reporting',
        'Api/V1/Admin/CustomersBoardController.php' => 'Reporting',
        'Api/V1/Admin/FinanceBoardController.php' => 'Reporting',
        'Api/V1/Admin/GrowthBoardController.php' => 'Reporting',
        'Api/V1/Admin/PlatformBoardController.php' => 'Reporting',
        'Api/V1/Admin/RestaurantDetailsController.php' => 'Reporting',
        'Api/V1/Admin/DeliveryController.php' => 'Fulfilment',
        'Api/V1/Admin/DeliveryFailureController.php' => 'Fulfilment',
        'Api/V1/Admin/DemoController.php' => 'Fulfilment',
        'Api/V1/Admin/DisputeController.php' => 'Support',
        // The driver agreement and payout accounts (G-121).
        'Api/V1/Admin/DriverAgreementController.php' => 'Drivers',
        'Api/V1/Admin/DriverController.php' => 'Drivers',
        // Fleet partners (docs/fleet/README.md).
        'Api/V1/Admin/FleetPartnerController.php' => 'Drivers',
        'Api/V1/Admin/FleetCashController.php' => 'Payments',
        'Api/V1/Fleet/FleetAccountController.php' => 'Drivers',
        'Api/V1/Fleet/FleetDriverActionController.php' => 'Drivers',
        'Api/V1/Fleet/FleetShiftController.php' => 'Drivers',
        'Api/V1/Fleet/FleetCashController.php' => 'Payments',
        'Api/V1/Fleet/FleetDeliveryController.php' => 'Fulfilment',
        'Api/V1/Fleet/FleetDriverController.php' => 'Reporting',
        'Api/V1/Fleet/FleetLiveController.php' => 'Reporting',
        'Api/V1/Fleet/FleetMoneyController.php' => 'Reporting',
        'Api/V1/Fleet/FleetInviteController.php' => 'Drivers',
        // The logistics portal redesign: side bar, search, week, statements, support (Dec 2026).
        'Api/V1/Fleet/FleetPortalController.php' => 'Reporting',
        'Api/V1/Driver/DriverShiftController.php' => 'Drivers',
        'Api/V1/Admin/DriverLocationController.php' => 'Drivers',
        'Api/V1/Admin/DriverPayoutController.php' => 'Drivers',
        // The live operations map reads orders and drivers (close-out).
        'Api/V1/Admin/LiveOperationsController.php' => 'Reporting',
        'Api/V1/Admin/ExportController.php' => 'Reporting',
        'Api/V1/Admin/FeatureController.php' => 'Platform',
        'Api/V1/Admin/FinanceController.php' => 'Payments',
        // The customer wallet (docs/ops/wallet.md).
        'Api/V1/Admin/WalletController.php' => 'Payments',
        'Api/V1/Customer/WalletController.php' => 'Payments',
        'Api/V1/Payments/CardWebhookController.php' => 'Payments',
        // The finance overview (close-out).
        'Api/V1/Admin/FinanceOverviewController.php' => 'Payments',
        'Api/V1/Admin/GrowthController.php' => 'Customers',
        // TastyLife Plus and the points rules (docs/ops/tastylife-plus.md).
        'Api/V1/Admin/PlusController.php' => 'Customers',
        'Api/V1/Admin/LoyaltyProgrammeController.php' => 'Customers',
        // Vouchers: discount codes with a budget, funding and batches (close-out).
        'Api/V1/Admin/VoucherController.php' => 'Customers',
        // Who may use the admin console, by network address (docs/ops/admin-vpn.md).
        'Api/V1/Admin/NetworkAccessController.php' => 'Identity',
        'Api/V1/Admin/IntegrationController.php' => 'Integrations',
        // A cancel with its refund, and who pays it (restaurant, delivery company or TastyLife).
        'Api/V1/Admin/OrderCancelController.php' => 'Payments',
        'Api/V1/Admin/OrderController.php' => 'Ordering',
        'Api/V1/Admin/PartnerController.php' => 'Partners',
        'Api/V1/Admin/PricingController.php' => 'Ordering',
        'Api/V1/Admin/OfferReviewController.php' => 'Catalogue',
        'Api/V1/Admin/PromotionController.php' => 'Catalogue',
        'Api/V1/Admin/RestaurantApplicationController.php' => 'Catalogue',
        'Api/V1/Admin/RestaurantController.php' => 'Catalogue',
        // Restaurant papers, contracts and payout accounts (close-out A5).
        'Api/V1/Admin/RestaurantKycController.php' => 'Catalogue',
        // Cover photos and logos (owner request, covers).
        'Api/V1/Admin/RestaurantImageController.php' => 'Catalogue',
        'Api/V1/Admin/RiskController.php' => 'Risk',
        // Trust and safety rules, decisions and blocks on the risk page (B4).
        'Api/V1/Admin/TrustSafetyController.php' => 'Risk',
        'Api/V1/Admin/SupportController.php' => 'Support',
        // Live support chat (close-out); giving a payment back is Payments' own step.
        'Api/V1/Admin/SupportChatController.php' => 'Support',
        'Api/V1/Admin/SupportRefundController.php' => 'Payments',
        'Api/V1/Customer/SupportChatController.php' => 'Support',
        'Api/V1/AdminGate/AdminGateController.php' => 'Identity',
        'Api/V1/Auth/LoginController.php' => 'Identity',
        'Api/V1/Auth/PasswordController.php' => 'Identity',
        // Signed-in devices and "sign out other devices" (B4).
        'Api/V1/Auth/SessionController.php' => 'Identity',
        'Api/V1/Auth/TwoFactorController.php' => 'Identity',
        // In-app calls between an order's customer and its driver.
        'Api/V1/Calls/CallController.php' => 'Fulfilment',
        // Chat between an order's customer and its driver.
        'Api/V1/Chat/ChatController.php' => 'Fulfilment',
        // The restaurant's messages with the driver and the customer.
        'Api/V1/Chat/RestaurantChatController.php' => 'Fulfilment',
        'Api/V1/Concerns/RequiresPermission.php' => 'Identity',
        // Keeping an administrator to their cities, for every module's endpoints (B1).
        'Api/V1/Concerns/LimitsToAdminCities.php' => 'Platform',
        'Api/V1/Customer/AdController.php' => 'Catalogue',
        'Api/V1/Customer/AddressController.php' => 'Customers',
        'Api/V1/Customer/AuthController.php' => 'Customers',
        'Api/V1/Customer/CatalogueController.php' => 'Catalogue',
        'Api/V1/Customer/DealsController.php' => 'Catalogue',
        'Api/V1/Customer/DietaryPreferenceController.php' => 'Customers',
        // "My codes": discount codes are Growth's (plan A2).
        'Api/V1/Customer/DiscountCodeController.php' => 'Customers',
        'Api/V1/Customer/DiscoveryController.php' => 'Catalogue',
        'Api/V1/Customer/EngagementController.php' => 'Customers',
        'Api/V1/Customer/FavouriteController.php' => 'Customers',
        'Api/V1/Customer/HandoverCodeController.php' => 'Fulfilment',
        // The push token of an iPhone Live Activity for an order.
        'Api/V1/Customer/LiveActivityController.php' => 'Notifications',
        'Api/V1/Customer/LoyaltyController.php' => 'Customers',
        'Api/V1/Customer/PlusController.php' => 'Customers',
        // The Offer zone's meal deals: combos near the customer.
        'Api/V1/Customer/MealDealsController.php' => 'Catalogue',
        'Api/V1/Customer/NotificationController.php' => 'Notifications',
        'Api/V1/Customer/OrderController.php' => 'Ordering',
        'Api/V1/Customer/PaymentController.php' => 'Payments',
        'Api/V1/Customer/ReviewController.php' => 'Catalogue',
        'Api/V1/Customer/ResolvesCustomer.php' => 'Customers',
        // "Confirm it is you" with a code to the customer's phone (B4).
        'Api/V1/Customer/StepUpController.php' => 'Customers',
        'Api/V1/Devices/DeviceController.php' => 'Notifications',
        'Api/V1/Driver/DriverAgreementController.php' => 'Drivers',
        'Api/V1/Driver/DriverCashController.php' => 'Fulfilment',
        'Api/V1/Driver/DriverDemandController.php' => 'Fulfilment',
        'Api/V1/Driver/DriverDeliveryController.php' => 'Fulfilment',
        'Api/V1/Driver/DriverDocumentController.php' => 'Drivers',
        'Api/V1/Driver/DriverEarningsController.php' => 'Fulfilment',
        'Api/V1/Driver/DriverOfferController.php' => 'Fulfilment',
        'Api/V1/Driver/DriverPasswordController.php' => 'Drivers',
        'Api/V1/Driver/DriverPayoutController.php' => 'Drivers',
        'Api/V1/Driver/DriverProfileController.php' => 'Drivers',
        'Api/V1/Driver/DriverSignupController.php' => 'Drivers',
        'Api/V1/Owner/BranchController.php' => 'Catalogue',
        'Api/V1/Owner/ComplianceController.php' => 'Catalogue',
        'Api/V1/Owner/FinanceController.php' => 'Payments',
        'Api/V1/Owner/IntegrationController.php' => 'Integrations',
        'Api/V1/Owner/MenuBulkController.php' => 'Catalogue',
        'Api/V1/Owner/MenuController.php' => 'Catalogue',
        'Api/V1/Owner/MenuDetailsController.php' => 'Catalogue',
        'Api/V1/Owner/OfferController.php' => 'Catalogue',
        // A restaurant's menus and which branch sells which (restaurant ops).
        'Api/V1/Owner/MenusController.php' => 'Catalogue',
        'Api/V1/Owner/OnboardingController.php' => 'Catalogue',
        // Pausing, special days and automatic acceptance (restaurant ops).
        'Api/V1/Owner/OperationsController.php' => 'Catalogue',
        'Api/V1/Owner/OrderController.php' => 'Ordering',
        // The redesigned order page's extra facts: fee, timeline, driver, approach.
        'Api/V1/Owner/OrderDetailController.php' => 'Reporting',
        'Api/V1/Owner/ProfileController.php' => 'Catalogue',
        'Api/V1/Owner/ReportController.php' => 'Reporting',
        'Api/V1/Owner/ResolvesOwnerBranch.php' => 'Catalogue',
        'Api/V1/Owner/RestaurantController.php' => 'Catalogue',
        'Api/V1/Owner/ReviewController.php' => 'Catalogue',
        // The restaurant portal's search: orders and dishes (portal redesign).
        'Api/V1/Owner/SearchController.php' => 'Reporting',
        'Api/V1/Owner/RestaurantImageController.php' => 'Catalogue',
        'Api/V1/Owner/StaffController.php' => 'Catalogue',
        'Api/V1/Partner/PartnerMenuController.php' => 'Partners',
        'Api/V1/Partner/PartnerOrderController.php' => 'Partners',
        'Api/V1/Payments/PaymentWebhookController.php' => 'Payments',
        'Api/V1/Pos/PosLocationController.php' => 'Integrations',
        'Api/V1/Pos/PosMenuController.php' => 'Integrations',
        'Api/V1/Pos/PosOrderController.php' => 'Integrations',
        'Api/V1/Pos/ResolvesPosConnection.php' => 'Integrations',
        // A proof-of-delivery photo behind a signed link (feature #41).
        'Api/V1/Public/DeliveryProofPhotoController.php' => 'Fulfilment',
        // A photo sent with a problem on an order (package "After ordering").
        'Api/V1/Public/DisputePhotoController.php' => 'Support',
        'Api/V1/Public/DriverPhotoController.php' => 'Drivers',
        'Api/V1/Public/RestaurantApplicationController.php' => 'Catalogue',
        // Privacy choices for every app (close-out A6).
        'Api/V1/Privacy/ConsentController.php' => 'Platform',
        'Api/V1/Realtime/EventController.php' => 'Platform',
        // Play Integrity / App Attest / DeviceCheck from the apps (B4).
        'Api/V1/Integrity/IntegrityController.php' => 'Risk',
        'Api/V1/Resources/AdminDriverResource.php' => 'Drivers',
        'Api/V1/Resources/BranchResource.php' => 'Catalogue',
        'Api/V1/Resources/CataloguePresenter.php' => 'Catalogue',
        'Api/V1/Resources/CustomerOrderResource.php' => 'Ordering',
        'Api/V1/Resources/CustomerResource.php' => 'Customers',
        'Api/V1/Resources/DeliveryProofPresenter.php' => 'Fulfilment',
        'Api/V1/Resources/DriverDeliveryResource.php' => 'Fulfilment',
        'Api/V1/Resources/DriverResource.php' => 'Drivers',
        'Api/V1/Resources/FinancePresenter.php' => 'Payments',
        'Api/V1/Resources/OfferResource.php' => 'Fulfilment',
        'Api/V1/Resources/OrderMoney.php' => 'Ordering',
        'Api/V1/Resources/OwnerOrderResource.php' => 'Ordering',
        'Api/V1/Resources/RestaurantOfferPresenter.php' => 'Catalogue',
        'Api/V1/Resources/RestaurantResource.php' => 'Catalogue',
        'Api/V1/Support/ApiResponse.php' => 'Platform',
        'Api/V1/Support/CurrentCredential.php' => 'Identity',
        'Api/V1/System/AppVersionController.php' => 'Platform',
        'Api/V1/System/ClientConfigController.php' => 'Platform',
        'Api/V1/System/StatusController.php' => 'Platform',
        'Api/V1/System/HealthController.php' => 'Platform',
        'Api/V1/System/MetricsController.php' => 'Platform',
        'Controllers/Controller.php' => 'Platform',
        'Middleware/AssignRequestId.php' => 'Platform',
        'Middleware/ResolvesFleet.php' => 'Drivers',
        'Middleware/AuthenticatePartner.php' => 'Partners',
        'Middleware/AuthenticatePos.php' => 'Integrations',
        'Middleware/EnforcesPosIdempotency.php' => 'Integrations',
        'Middleware/EnforcesIdempotency.php' => 'Platform',
        'Middleware/EnsureAccountIsActive.php' => 'Identity',
        'Middleware/HideInternalRoutesOnPublicHost.php' => 'Platform',
        'Middleware/MarkDeprecated.php' => 'Platform',
        'Middleware/RecordRequestMetrics.php' => 'Platform',
        'Middleware/RememberPhoneLanguage.php' => 'Notifications',
        'Middleware/RequireAllowedAdminNetwork.php' => 'Identity',
        'Middleware/RequireFeature.php' => 'Platform',
        'Middleware/RequireTwoFactorForAdmins.php' => 'Identity',
        'Middleware/ResolvesDriver.php' => 'Drivers',
        'Middleware/ResolvesOptionalCustomer.php' => 'Customers',
        // The trust and safety checks on sign-in, sign-up, codes and checkout (B4).
        'Middleware/RiskCheckpoint.php' => 'Risk',
        'Middleware/SetLocale.php' => 'Platform',
        'Middleware/UseReadReplica.php' => 'Platform',
    ];

    /**
     * The acting login (`users`) may be read by every module: every request
     * carries one and, since NF-056, every history row names it. A service
     * that leaves gets its id from the token and asks Identity for the rest.
     */
    private const READ_BY_ALL = ['users'];

    /** Module => the modules it may call directly. */
    private const ALLOWED = [
        'Identity' => [],
        // Approving a restaurant application invites its owner (G-120).
        'Catalogue' => ['Identity'],
        // Risk: promotion limits per phone on codes and referrals (B4).
        'Customers' => ['Identity', 'Risk'],
        'Ordering' => ['Customers', 'Catalogue', 'Risk'],
        // Risk: promotion limits per mobile-money number (B4), and blocks
        // on wallet transfers. Identity: the code that confirms a wallet
        // transfer. Customers: finding a transfer's recipient by phone, and
        // their short name (docs/ops/wallet.md).
        'Payments' => ['Ordering', 'Risk', 'Identity', 'Customers'],
        'Fulfilment' => ['Drivers', 'Catalogue', 'Risk'],
        'Drivers' => ['Identity'],
        'Notifications' => [],
        'Support' => [],
        // Asked by placement, handover, cancellation, promotions and
        // payments; calls no module.
        'Risk' => [],
        // Integrations: whether a restaurant's till is connected, on its admin page.
        'Reporting' => ['Identity', 'Customers', 'Catalogue', 'Ordering', 'Payments', 'Fulfilment', 'Drivers', 'Notifications', 'Support', 'Risk', 'Integrations'],
        // Reads orders and menus for its partners, read-only (G-126).
        'Partners' => ['Identity', 'Catalogue', 'Ordering'],
        // A POS acts on its branch's orders, store and menu through those
        // modules' own code, and reaches it through partner keys and
        // webhooks; the courier facts it is sent come from Fulfilment and
        // Drivers, read-only (docs/integrations/pos-api.md).
        'Integrations' => ['Identity', 'Catalogue', 'Ordering', 'Partners', 'Fulfilment', 'Drivers'],
        'Platform' => [],
    ];

    /**
     * Today's cross-module calls, "file => imported class". Each one's plan
     * is in docs/architecture/service-boundaries.md under the same name.
     * Empty since tracker G-181: the last eleven became module events
     * (App\Providers\ModuleListeners), ports or a move to the right module.
     */
    private const KNOWN_EXCEPTIONS = [
    ];

    /**
     * Today's calls from app/Http into Application code of a module that the
     * controller's module may not call, "file => called class". They go with
     * the Application exceptions above, or the endpoint moves to its owner.
     */
    private const HTTP_EXCEPTIONS = [
        // Platform -> Catalogue: changing a city clears the cached restaurant lists.
        'Api/V1/Admin/CityController.php => App\Application\Customers\CatalogueCache',
        // Ordering -> Fulfilment: an administrator dispatches or re-dispatches an order by hand.
        'Api/V1/Admin/OrderController.php => App\Application\Dispatch\DispatchService',
        // Identity, Customers, Drivers -> Notifications: signing in registers the phone for pushes.
        'Api/V1/Auth/LoginController.php => App\Application\Devices\DeviceRegistry',
        'Api/V1/Customer/AuthController.php => App\Application\Devices\DeviceRegistry',
        'Api/V1/Driver/DriverSignupController.php => App\Application\Devices\DeviceRegistry',
        // Customers -> Support, Catalogue: one controller for what follows an order (rate, ask for help, dispute).
        'Api/V1/Customer/EngagementController.php => App\Application\Disputes\AutoResolution',
        'Api/V1/Customer/EngagementController.php => App\Application\Disputes\DisputePhotos',
        'Api/V1/Customer/EngagementController.php => App\Application\Disputes\Disputes',
        'Api/V1/Customer/EngagementController.php => App\Application\Ratings\OrderRatings',
        'Api/V1/Customer/EngagementController.php => App\Application\Support\SupportCases',
        // Fulfilment -> Support: a driver asks for help with a delivery.
        'Api/V1/Driver/DriverDeliveryController.php => App\Application\Support\SupportCases',
        // Catalogue -> Reporting: the owner's branch list shows today's figures.
        'Api/V1/Owner/BranchController.php => App\Application\Reporting\BranchDashboard',
        // Payments -> Support: an owner opens a dispute from the finance screen.
        'Api/V1/Owner/FinanceController.php => App\Application\Disputes\Disputes',
        // Ordering -> Fulfilment: the customer's order says why its delivery failed.
        // Ordering -> Fulfilment: the chat button's unread badge on the tracking answer.
        'Api/V1/Resources/CustomerOrderResource.php => App\Application\Deliveries\DeliveryChat',
        'Api/V1/Resources/CustomerOrderResource.php => App\Application\Deliveries\FailedDeliveries',
    ];

    /**
     * Today's reads of another module's data, "file => App\Models\Class" or
     * "file => table name". Grouped "reader -> owner". Each goes when its
     * reader asks the owner's code (or reads an event-fed copy) instead.
     */
    private const DATA_EXCEPTIONS = [
        // Catalogue -> Customers
        'Application/Ratings/OrderRatings.php => App\Models\Customer',
        // Catalogue -> Drivers
        'Application/Ratings/OrderRatings.php => App\Models\Driver',
        // Catalogue -> Fulfilment
        'Application/Ratings/OrderRatings.php => App\Models\Delivery',
        // Catalogue -> Ordering
        'Application/Ratings/OrderRatings.php => App\Models\Order',
        // Catalogue -> Support
        'Http/Api/V1/Customer/CatalogueController.php => App\Models\HelpArticle',
        // Customers -> Catalogue
        'Application/Growth/DiscountCodes.php => App\Models\Branch',
        'Http/Api/V1/Admin/GrowthController.php => App\Models\Restaurant',
        'Http/Api/V1/Admin/VoucherController.php => App\Models\Restaurant',
        'Http/Api/V1/Customer/EngagementController.php => App\Models\OrderRating',
        'Http/Api/V1/Customer/FavouriteController.php => App\Models\Restaurant',
        'Http/Api/V1/Customer/FavouriteController.php => table restaurants',
        // Customers -> Notifications
        'Application/Customers/AccountDeletion.php => App\Models\DeviceToken',
        // Customers -> Ordering
        'Application/Customers/AccountDeletion.php => App\Models\Order',
        'Application/Customers/LoyaltyLedger.php => App\Models\Order',
        'Application/Growth/DiscountCodes.php => App\Models\Order',
        'Application/Growth/Referrals.php => App\Models\Order',
        'Http/Api/V1/Customer/EngagementController.php => App\Models\Order',
        // Customers -> Support
        'Http/Api/V1/Customer/EngagementController.php => App\Models\Dispute',
        // Drivers -> Notifications
        'Http/Api/V1/Resources/AdminDriverResource.php => App\Models\DeviceToken',
        // Fulfilment -> Ordering
        'Application/Deliveries/DeliveryStateMachine.php => App\Models\Order',
        'Application/Deliveries/FailedDeliveries.php => App\Models\Order',
        'Application/Dispatch/DispatchRanker.php => App\Models\Order',
        'Application/Dispatch/DispatchService.php => App\Models\Order',
        'Application/Dispatch/DriverEligibility.php => App\Models\Order',
        'Application/Handover/HandoverService.php => App\Models\Order',
        'Http/Api/V1/Admin/DemoController.php => App\Models\Order',
        'Http/Api/V1/Customer/HandoverCodeController.php => App\Models\Order',
        'Http/Api/V1/Resources/DriverDeliveryResource.php => App\Models\Order',
        // Identity -> Drivers
        'Http/Api/V1/Admin/AccountController.php => table drivers',
        'Http/Api/V1/Auth/LoginController.php => App\Models\Driver',
        // Notifications -> Drivers
        'Application/Notifications/PushNotifier.php => App\Models\Driver',
        'Http/Api/V1/Devices/DeviceController.php => App\Models\Driver',
        // Notifications -> Fulfilment
        'Application/Notifications/LiveActivities.php => App\Models\Delivery',
        'Application/Notifications/PushNotifier.php => App\Models\Delivery',
        // Notifications -> Ordering
        'Application/Notifications/LiveActivities.php => App\Models\Order',
        'Application/Notifications/PushNotifier.php => App\Models\Order',
        'Http/Api/V1/Customer/LiveActivityController.php => App\Models\Order',
        // Ordering -> Fulfilment
        'Http/Api/V1/Admin/OrderController.php => App\Models\Delivery',
        'Http/Api/V1/Admin/OrderController.php => App\Models\DeliveryFailure',
        'Http/Api/V1/Resources/CustomerOrderResource.php => App\Models\Delivery',
        'Http/Api/V1/Resources/CustomerOrderResource.php => App\Models\DeliveryFailure',
        'Http/Api/V1/Resources/OwnerOrderResource.php => App\Models\Delivery',
        // Payments -> Catalogue
        'Application/Settlements/Commission.php => App\Models\Restaurant',
        'Application/Settlements/Commission.php => table restaurants',
        'Application/Settlements/Reconciliation.php => table branches',
        'Application/Settlements/SettlementGenerator.php => table branches',
        'Application/Settlements/SettlementGenerator.php => table restaurants',
        // The same city filter as the statement it feeds (close-out: vouchers).
        'Application/Settlements/VoucherFunding.php => table branches',
        'Application/Settlements/VoucherFunding.php => table restaurants',
        'Http/Api/V1/Admin/FinanceController.php => App\Models\Restaurant',
        'Http/Api/V1/Owner/FinanceController.php => App\Models\Branch',
        'Http/Api/V1/Owner/FinanceController.php => App\Models\Restaurant',
        // Payments -> Drivers
        'Application/Settlements/SettlementGenerator.php => table drivers',
        'Http/Api/V1/Admin/FinanceController.php => App\Models\Driver',
        // Payments -> Fulfilment
        'Application/Settlements/SettlementGenerator.php => App\Models\DriverEarning',
        // Payments -> Support
        'Http/Api/V1/Owner/FinanceController.php => App\Models\Dispute',
        'Http/Api/V1/Resources/FinancePresenter.php => App\Models\Dispute',
        'Http/Api/V1/Resources/FinancePresenter.php => App\Models\DisputeEvent',
        'Http/Api/V1/Resources/FinancePresenter.php => App\Models\DisputePhoto',
        // Platform -> Catalogue
        'Application/Cities/CityDirectory.php => App\Models\DeliveryZone',
        'Application/Events/DomainEvents.php => App\Models\Branch',
        'Application/Events/DomainEvents.php => App\Models\Restaurant',
        'Application/Events/DomainEvents.php => table menu_items',
        'Application/Realtime/EventBus.php => App\Models\Branch',
        'Application/Realtime/RealtimeAudiences.php => App\Models\RestaurantUser',
        'Http/Api/V1/Admin/CityController.php => App\Models\DeliveryZone',
        'Http/Api/V1/Admin/CityController.php => App\Models\Restaurant',
        // Platform -> Customers
        'Application/Events/DomainEvents.php => App\Models\Customer',
        'Application/Realtime/RealtimeAudiences.php => App\Models\Customer',
        // Platform -> Drivers
        'Application/Events/DomainEvents.php => App\Models\Driver',
        'Application/Realtime/EventBus.php => App\Models\Driver',
        'Application/Realtime/RealtimeAudiences.php => App\Models\Driver',
        'Http/Api/V1/Admin/CityController.php => App\Models\Driver',
        // Platform -> Fulfilment
        'Application/Events/DomainEvents.php => App\Models\Delivery',
        'Application/Realtime/EventBus.php => App\Models\Delivery',
        // Platform -> Ordering
        'Application/Events/DomainEvents.php => App\Models\Order',
        'Application/Events/DomainEvents.php => App\Models\OrderItem',
        'Application/Monitoring/HealthSignals.php => App\Models\Order',
        'Application/Realtime/EventBus.php => App\Models\Order',
        // Platform -> Payments
        'Application/Events/DomainEvents.php => App\Models\Payment',
        // Risk -> Customers
        'Application/Risk/RiskRules.php => App\Models\Customer',
        // Risk -> Drivers
        'Application/Risk/RiskRules.php => App\Models\Driver',
        // Risk -> Fulfilment
        'Application/Risk/RiskRules.php => App\Models\HandoverAttempt',
        // Risk -> Notifications
        'Application/Risk/RiskRules.php => table device_accounts',
        // Risk -> Ordering
        'Application/Risk/RiskRules.php => App\Models\Order',
        'Http/Api/V1/Admin/RiskController.php => App\Models\Order',
        // Support -> Catalogue
        'Application/Disputes/Disputes.php => App\Models\Branch',
        'Application/Support/SupportCases.php => App\Models\Branch',
        // Support -> Fulfilment
        'Application/Support/SupportCases.php => App\Models\Delivery',
        // Support -> Risk: an open flag stops an automatic resolution.
        'Application/Disputes/AutoResolution.php => App\Models\RiskFlag',
        // Support -> Ordering
        'Application/Disputes/AutoResolution.php => App\Models\Order',
        'Application/Disputes/Disputes.php => App\Models\Order',
        'Application/Support/SupportCases.php => App\Models\Order',
        // Support -> Payments
        'Application/Disputes/AutoResolution.php => App\Models\Payment',
        'Application/Disputes/Disputes.php => App\Models\Payment',
        'Application/Disputes/Disputes.php => App\Models\SettlementAdjustment',
    ];

    /** Domain code depends on nothing but other Domain code. */
    private const DOMAIN_EXCEPTIONS = [
        // The gateway contract names the model it charges for.
        'Payments/PaymentGateway.php => App\Models\Payment',
    ];

    /** @return array<string, string> relative file => its source */
    private static function sources(string $layer): array
    {
        $root = dirname(__DIR__, 3)."/app/{$layer}";
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $found[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
        }

        ksort($found);

        return $found;
    }

    /** @return array<string, list<string>> relative file => imported App classes */
    private static function imports(string $layer): array
    {
        $found = [];

        foreach (self::sources($layer) as $relative => $source) {
            preg_match_all('/^use (App\\\\[A-Za-z0-9_\\\\]+)(?: as \w+)?;/m', $source, $m);
            $found[$relative] = $m[1];
        }

        return $found;
    }

    private static function moduleOf(string $relative, string $layer = 'Application'): string
    {
        if ($layer === 'Http') {
            return self::HTTP_MODULE[$relative] ?? 'unknown:Http/'.$relative;
        }

        return self::FILE_MODULE[$relative] ?? self::MODULES[explode('/', $relative)[0]] ?? 'unknown:'.explode('/', $relative)[0];
    }

    /** @return list<string> the cross-module imports from one layer that are not allowed */
    private static function violations(string $layer = 'Application'): array
    {
        $found = [];
        $byClass = [];
        foreach (self::imports('Application') as $relative => $imports) {
            $byClass['App\\Application\\'.str_replace(['/', '.php'], ['\\', ''], $relative)] = $relative;
        }

        foreach (self::imports($layer) as $relative => $imports) {
            $from = self::moduleOf($relative, $layer);

            foreach ($imports as $class) {
                if (! str_starts_with($class, 'App\\Application\\')) {
                    continue;
                }

                $target = $byClass[$class] ?? null;
                $to = $target === null ? 'unknown' : self::moduleOf($target);

                if ($to === $from || $to === 'Platform' || in_array($to, self::ALLOWED[$from] ?? [], true)) {
                    continue;
                }

                $found[] = "{$relative} => {$class}";
            }
        }

        return $found;
    }

    /** @return array<string, string> model class => its table */
    private static function modelTables(): array
    {
        $tables = [];
        foreach (glob(dirname(__DIR__, 3).'/app/Models/*.php') ?: [] as $file) {
            $model = basename($file, '.php');
            $source = (string) file_get_contents($file);

            if (str_contains($source, ' extends Builder')) {
                continue; // a query builder (TokenQuery), not a table
            }

            $tables[$model] = preg_match('/protected \$table = \'([a-z0-9_]+)\'/', $source, $m) === 1
                ? $m[1]
                : Str::snake(Str::pluralStudly($model));
        }

        return $tables;
    }

    /**
     * @return list<string> reads of another module's models or tables that
     *                      the reader's module may not call
     */
    private static function dataViolations(): array
    {
        $owners = ModuleTables::owners();
        $tables = self::modelTables();
        $found = [];

        foreach (['Application', 'Http'] as $layer) {
            foreach (self::sources($layer) as $relative => $source) {
                $from = self::moduleOf($relative, $layer);
                $reads = [];

                preg_match_all('/App\\\\Models\\\\(\w+)/', $source, $models);
                foreach (array_unique($models[1]) as $model) {
                    $reads["App\\Models\\{$model}"] = $tables[$model] ?? '';
                }

                preg_match_all("/(?:DB::table|->(?:join|leftJoin|rightJoin|from))\\(\\s*'([a-z0-9_]+)/", $source, $queried);
                foreach (array_unique($queried[1]) as $table) {
                    $reads["table {$table}"] = $table;
                }

                foreach ($reads as $what => $table) {
                    $to = $owners[$table] ?? 'unknown';

                    if (in_array($table, self::READ_BY_ALL, true) || $to === $from || $to === 'Platform' || in_array($to, self::ALLOWED[$from] ?? [], true)) {
                        continue;
                    }

                    $found[] = "{$layer}/{$relative} => {$what}";
                }
            }
        }

        return $found;
    }

    #[Test]
    public function every_application_namespace_belongs_to_a_module(): void
    {
        foreach (array_keys(self::imports('Application')) as $relative) {
            $this->assertStringStartsNotWith('unknown', self::moduleOf($relative), "{$relative}: add its namespace to MODULES.");
        }
    }

    #[Test]
    public function every_http_file_serves_a_module(): void
    {
        $missing = array_values(array_diff(array_keys(self::sources('Http')), array_keys(self::HTTP_MODULE)));

        $this->assertSame([], $missing, "Add these files to HTTP_MODULE, under the module whose work they start or show:\n".implode("\n", $missing));
        $this->assertSame([], array_values(array_diff(array_values(self::HTTP_MODULE), array_keys(self::ALLOWED))), 'HTTP_MODULE names a module ALLOWED does not.');
    }

    #[Test]
    public function every_model_table_has_an_owner(): void
    {
        $owners = ModuleTables::owners();
        $orphans = array_keys(array_diff_key(array_flip(self::modelTables()), $owners));

        $this->assertSame([], $orphans, 'Give these tables an owner in the "Modules" table of service-boundaries.md.');
    }

    #[Test]
    public function no_module_calls_one_it_may_not(): void
    {
        $new = array_values(array_diff(self::violations(), self::KNOWN_EXCEPTIONS));

        $this->assertSame([], $new, "New cross-module calls. Publish or consume a domain event instead, or - if the call is right - change ALLOWED and docs/architecture/service-boundaries.md together:\n".implode("\n", $new));
    }

    #[Test]
    public function every_known_exception_still_exists(): void
    {
        $gone = array_values(array_diff(self::KNOWN_EXCEPTIONS, self::violations()));

        $this->assertSame([], $gone, "These calls are gone: remove them from KNOWN_EXCEPTIONS and the boundaries document.\n".implode("\n", $gone));
    }

    #[Test]
    public function no_endpoint_calls_a_module_its_own_may_not(): void
    {
        $new = array_values(array_diff(self::violations('Http'), self::HTTP_EXCEPTIONS));
        $gone = array_values(array_diff(self::HTTP_EXCEPTIONS, self::violations('Http')));

        $this->assertSame([], $new, "New calls from app/Http into a module the endpoint's module may not call. Call the owner's module from its own endpoint, or change HTTP_MODULE if the file serves another module:\n".implode("\n", $new));
        $this->assertSame([], $gone, "These calls are gone: remove them from HTTP_EXCEPTIONS.\n".implode("\n", $gone));
    }

    #[Test]
    public function no_module_reads_data_it_may_not(): void
    {
        $new = array_values(array_diff(self::dataViolations(), self::DATA_EXCEPTIONS));

        $this->assertSame([], $new, "New reads of another module's models or tables. Ask the owning module's code, or use the data the event carries:\n".implode("\n", $new));
    }

    #[Test]
    public function every_known_data_read_still_exists(): void
    {
        $gone = array_values(array_diff(self::DATA_EXCEPTIONS, self::dataViolations()));

        $this->assertSame([], $gone, "These reads are gone: remove them from DATA_EXCEPTIONS.\n".implode("\n", $gone));
    }

    #[Test]
    public function domain_code_depends_only_on_domain_code(): void
    {
        $found = [];
        foreach (self::imports('Domain') as $relative => $imports) {
            foreach ($imports as $class) {
                if (! str_starts_with($class, 'App\\Domain\\')) {
                    $found[] = "{$relative} => {$class}";
                }
            }
        }

        $this->assertSame(self::DOMAIN_EXCEPTIONS, $found);
    }

    #[Test]
    public function application_code_never_reaches_into_http(): void
    {
        $found = [];
        foreach (self::imports('Application') as $relative => $imports) {
            foreach ($imports as $class) {
                if (str_starts_with($class, 'App\\Http\\')) {
                    $found[] = "{$relative} => {$class}";
                }
            }
        }

        $this->assertSame([], $found);
    }

    #[Test]
    public function the_document_lists_every_exception(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 5).'/docs/architecture/service-boundaries.md');

        // None left since G-181: the document says so, and a new one has to
        // be written up there before it can be listed here.
        if (self::KNOWN_EXCEPTIONS === []) {
            $this->assertStringContainsString('No direct cross-module calls remain', $doc);
        }

        foreach (self::KNOWN_EXCEPTIONS as $exception) {
            [$file, $class] = explode(' => ', $exception);
            $this->assertStringContainsString(basename($file, '.php').' → '.substr((string) strrchr($class, '\\'), 1), $doc, "Document {$exception} in service-boundaries.md.");
        }
    }

    #[Test]
    public function a_new_forbidden_call_is_caught(): void
    {
        // The check itself: the menus calling the order state machine.
        $probe = dirname(__DIR__, 3).'/app/Application/Menus/BoundaryProbe'.getmypid().'.php';
        file_put_contents($probe, "<?php\nnamespace App\\Application\\Menus;\nuse App\\Application\\Orders\\OrderStateMachine;\n");

        try {
            $this->assertContains('Menus/'.basename($probe).' => App\\Application\\Orders\\OrderStateMachine', self::violations());
        } finally {
            unlink($probe);
        }
    }

    #[Test]
    public function a_new_read_of_another_modules_data_is_caught(): void
    {
        // The menus reading orders, once as a model and once as a table.
        $probe = dirname(__DIR__, 3).'/app/Application/Menus/DataProbe'.getmypid().'.php';
        file_put_contents($probe, "<?php\nnamespace App\\Application\\Menus;\nuse App\\Models\\Order;\nuse Illuminate\\Support\\Facades\\DB;\nDB::table('order_items')->join('payments', 'a', 'b');\n");

        try {
            $found = self::dataViolations();
            $this->assertContains('Application/Menus/'.basename($probe).' => App\\Models\\Order', $found);
            $this->assertContains('Application/Menus/'.basename($probe).' => table order_items', $found);
            $this->assertContains('Application/Menus/'.basename($probe).' => table payments', $found);
        } finally {
            unlink($probe);
        }
    }

    /**
     * Only the Drivers module writes whether a driver is online and where
     * they stand in the waiting queue (tracker G-97): dispatch, deliveries
     * and handover ask Drivers\DriverAvailability. Writes by key, in a
     * forceFill, update or create, are what this looks for.
     */
    #[Test]
    public function only_the_drivers_module_writes_driver_availability(): void
    {
        $found = [];

        foreach (self::sources('Application') as $relative => $source) {
            if (self::moduleOf($relative) === 'Drivers') {
                continue;
            }

            if (preg_match("/['\"](?:idle_since|availability)['\"]\\s*=>\\s*(?:now\\(\\)|null|'online'|'offline')/", $source) === 1) {
                $found[] = $relative;
            }
        }

        $this->assertSame([], $found, 'These write drivers.idle_since or drivers.availability; ask Drivers\DriverAvailability instead.');
    }

    /**
     * The modules' listeners live in the module that reacts (G-181), so the
     * call rules above cover them too: a listener may only call what its
     * own module may call.
     */
    #[Test]
    public function module_listeners_belong_to_the_module_that_reacts(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Providers/ModuleListeners.php');
        preg_match_all('/^use App\\\\Application\\\\([A-Za-z]+)\\\\/m', $source, $m);

        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $namespace) {
            $this->assertArrayHasKey($namespace, self::MODULES, "ModuleListeners names a listener outside the modules: {$namespace}.");
        }
    }
}
