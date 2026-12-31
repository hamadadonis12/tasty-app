<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\AccountController as AdminAccountController;
use App\Http\Api\V1\Admin\AuditController as AdminAuditController;
use App\Http\Api\V1\Admin\DashboardController as AdminDashboardController;
use App\Http\Api\V1\Admin\DashboardSummaryController as AdminDashboardSummaryController;
use App\Http\Api\V1\Admin\DeliveryController as AdminDeliveryController;
use App\Http\Api\V1\Admin\DeliveryFailureController as AdminDeliveryFailureController;
use App\Http\Api\V1\Admin\DemoController as AdminDemoController;
use App\Http\Api\V1\Admin\DriverAgreementController as AdminDriverAgreementController;
use App\Http\Api\V1\Admin\DriverController as AdminDriverController;
use App\Http\Api\V1\Admin\DriverLocationController as AdminDriverLocationController;
use App\Http\Api\V1\Admin\DriverPayoutController as AdminDriverPayoutController;
use App\Http\Api\V1\Admin\DriversBoardController;
use App\Http\Api\V1\Admin\FeatureController as AdminFeatureController;
use App\Http\Api\V1\Admin\IntegrationController as AdminIntegrationController;
use App\Http\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Api\V1\Admin\OrderOverviewController;
use App\Http\Api\V1\Admin\PartnerController as AdminPartnerController;
use App\Http\Api\V1\Admin\PricingController as AdminPricingController;
use App\Http\Api\V1\Admin\PromotionController as AdminPromotionController;
use App\Http\Api\V1\Admin\RestaurantApplicationController as AdminRestaurantApplicationController;
use App\Http\Api\V1\Admin\RestaurantController as AdminRestaurantController;
use App\Http\Api\V1\Admin\RestaurantDetailsController;
use App\Http\Api\V1\Admin\RestaurantOverviewController;
use App\Http\Api\V1\Admin\RestaurantsBoardController;
use App\Http\Api\V1\Admin\RiskController as AdminRiskController;
use App\Http\Api\V1\Admin\ShellController;
use App\Http\Api\V1\Auth\LoginController;
use App\Http\Api\V1\Auth\PasswordController;
use App\Http\Api\V1\Auth\TwoFactorController;
use App\Http\Api\V1\Customer\AddressController as CustomerAddressController;
use App\Http\Api\V1\Customer\AuthController as CustomerAuthController;
use App\Http\Api\V1\Customer\DiscoveryController as CustomerDiscoveryController;
use App\Http\Api\V1\Customer\FavouriteController as CustomerFavouriteController;
use App\Http\Api\V1\Customer\HandoverCodeController as CustomerHandoverCodeController;
use App\Http\Api\V1\Customer\LiveActivityController as CustomerLiveActivityController;
use App\Http\Api\V1\Customer\LoyaltyController as CustomerLoyaltyController;
use App\Http\Api\V1\Customer\NotificationController as CustomerNotificationController;
use App\Http\Api\V1\Customer\OrderController as CustomerOrderController;
use App\Http\Api\V1\Customer\PaymentController as CustomerPaymentController;
use App\Http\Api\V1\Devices\DeviceController;
use App\Http\Api\V1\Driver\DriverAgreementController;
use App\Http\Api\V1\Driver\DriverDeliveryController;
use App\Http\Api\V1\Driver\DriverDocumentController;
use App\Http\Api\V1\Driver\DriverEarningsController;
use App\Http\Api\V1\Driver\DriverOfferController;
use App\Http\Api\V1\Driver\DriverPasswordController;
use App\Http\Api\V1\Driver\DriverPayoutController;
use App\Http\Api\V1\Driver\DriverProfileController;
use App\Http\Api\V1\Driver\DriverSignupController;
use App\Http\Api\V1\Owner\BranchController as OwnerBranchController;
use App\Http\Api\V1\Owner\IntegrationController as OwnerIntegrationController;
use App\Http\Api\V1\Owner\MenuController as OwnerMenuController;
use App\Http\Api\V1\Owner\MenusController as OwnerMenusController;
use App\Http\Api\V1\Owner\OnboardingController as OwnerOnboardingController;
use App\Http\Api\V1\Owner\OperationsController as OwnerOperationsController;
use App\Http\Api\V1\Owner\OrderController as OwnerOrderController;
use App\Http\Api\V1\Owner\OrderDetailController as OwnerOrderDetailController;
use App\Http\Api\V1\Owner\ReportController as OwnerReportController;
use App\Http\Api\V1\Owner\RestaurantController as OwnerRestaurantController;
use App\Http\Api\V1\Owner\StaffController as OwnerStaffController;
use App\Http\Api\V1\Partner\PartnerMenuController;
use App\Http\Api\V1\Partner\PartnerOrderController;
use App\Http\Api\V1\Payments\PaymentWebhookController;
use App\Http\Api\V1\Pos\PosLocationController;
use App\Http\Api\V1\Pos\PosMenuController;
use App\Http\Api\V1\Pos\PosOrderController;
use App\Http\Api\V1\Public\DeliveryProofPhotoController;
use App\Http\Api\V1\Public\DisputePhotoController;
use App\Http\Api\V1\Public\RestaurantApplicationController;
use App\Http\Api\V1\Realtime\EventController;
use App\Http\Api\V1\System\AppVersionController;
use App\Http\Api\V1\System\HealthController;
use App\Http\Api\V1\System\MetricsController;
use App\Http\Middleware\RiskCheckpoint;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Support\Facades\Route;

/*
 * /api/v1
 *
 * Every route is either public and rate-limited, or behind auth:sanctum plus
 * `active`, which rejects a suspended account on each request rather than only
 * at login. Authorization beyond that is a policy or a scoped query inside the
 * controller - never a hidden button.
 */

Route::get('health', HealthController::class)->name('health');

/*
 * Two probes for an orchestrator. `live` restarts a stuck process; `ready`
 * takes an instance out of rotation while something it depends on is down.
 * `health` above is the same as `ready`, kept because clients already use it.
 */
Route::get('health/live', [HealthController::class, 'live'])->name('health.live');
Route::get('health/ready', HealthController::class)->name('health.ready');

// Prometheus scrape target, behind METRICS_TOKEN. See config/monitoring.php.
Route::get('system/metrics', MetricsController::class)->name('system.metrics');

// Asked by the apps at launch: is this version still served?
Route::get('app/version', AppVersionController::class)
    ->middleware('throttle:discovery')->name('app.version');

Route::post('auth/login', [LoginController::class, 'store'])
    ->middleware('throttle:login')
    ->name('auth.login');

// The second step for an account with two-factor turned on.
Route::post('auth/login/two-factor', [LoginController::class, 'answerTwoFactor'])
    ->middleware('throttle:login')
    ->name('auth.login.two-factor');

/*
 * Setting a password: from an invitation an owner or staff member was sent,
 * or from a reset link they asked for. Owners and staff are created with a
 * password nobody holds, so without these they could never sign in at all.
 */
Route::post('auth/password/forgot', [PasswordController::class, 'forgot'])
    ->middleware('throttle:password')->name('auth.password.forgot');
Route::post('auth/password/reset', [PasswordController::class, 'reset'])
    ->middleware('throttle:password')->name('auth.password.reset');

/*
 * A proof-of-delivery photo (feature #41), by a short-lived signed link only.
 * The link is the permission: it is handed out by an authenticated endpoint
 * (the admin console, or the customer's own order left at the door) and
 * stops working after config('handover.proof_photo.link_minutes').
 */
Route::get('files/delivery-proofs/{delivery}', DeliveryProofPhotoController::class)
    ->whereUuid('delivery')->middleware(['signed:relative', 'throttle:discovery'])->name('files.delivery-proof');

/*
 * A photo the customer added to a problem report (plan S2), the same way: a
 * short-lived signed link, handed out only in the customer's own reports.
 */
Route::get('files/dispute-photos/{photo}', DisputePhotoController::class)
    ->whereUuid('photo')->middleware(['signed:relative', 'throttle:discovery'])->name('files.dispute-photo');

// A restaurant asking to join (audit G-120). Creates only an application.
Route::post('restaurant-applications', [RestaurantApplicationController::class, 'store'])
    ->middleware('throttle:password')->name('restaurant-applications.store');

/*
 * Customer, unauthenticated.
 *
 * Browsing is open by design: a guest must be able to reach Home, choose a
 * temporary location and see which restaurants can reach them without an
 * account. None of this returns anything private, and coverage is still
 * decided server-side rather than in the app.
 */
Route::prefix('customer')->name('customer.')->group(function (): void {
    Route::post('auth/login/request', [CustomerAuthController::class, 'requestLoginCode'])
        ->middleware(['throttle:otp-request', RiskCheckpoint::class.':otp_request'])->name('auth.login.request');
    Route::post('auth/login/verify', [CustomerAuthController::class, 'verifyLoginCode'])
        ->middleware(['throttle:otp-verify', RiskCheckpoint::class.':sign_in'])->name('auth.login.verify');

    Route::post('auth/signup', [CustomerAuthController::class, 'beginSignup'])
        ->middleware(['throttle:otp-request', RiskCheckpoint::class.':signup'])->name('auth.signup');
    Route::post('auth/signup/verify', [CustomerAuthController::class, 'verifySignup'])
        ->middleware(['throttle:otp-verify', RiskCheckpoint::class.':signup_verify'])->name('auth.signup.verify');

    Route::middleware('throttle:discovery')->group(function (): void {
        Route::get('serviceability', [CustomerDiscoveryController::class, 'check'])->name('serviceability');
        Route::get('restaurants', [CustomerDiscoveryController::class, 'restaurants'])->name('restaurants');
        // Restaurants with a deal on, best first (customer app "Deals").
        Route::get('offers', [CustomerDiscoveryController::class, 'offers'])->name('offers');
        Route::get('search', [CustomerDiscoveryController::class, 'search'])->name('search');
        Route::get('branches/{branch}/menu', [CustomerDiscoveryController::class, 'menu'])
            ->whereUuid('branch')->name('menu');
        // A restaurant's ratings and newest comments (plan R6).
        Route::get('restaurants/{restaurant}/ratings', [CustomerDiscoveryController::class, 'ratings'])
            ->whereUuid('restaurant')->name('restaurants.ratings');
    });

    /*
     * Cart pricing, open to guests.
     *
     * A cart is built before anyone signs in, and the sign-in gate belongs at
     * Confirm rather than at the point of seeing a total. Nothing private is
     * returned - it prices public menu rows against a coordinate the caller
     * already knows - and it writes nothing.
     */
    // The ways to pay, and whether payments are simulated (tracker CA-14).
    Route::get('payment-options', [CustomerPaymentController::class, 'options'])
        ->middleware(['throttle:discovery', 'optional-customer'])->name('payment-options');

    Route::post('cart/validate', [CustomerOrderController::class, 'validateCart'])
        // Open to guests, and better for a customer who has signed in: with a
        // token it can price against one of their saved addresses. Without
        // `optional-customer` the guard is never resolved on a public route,
        // so a perfectly good token looked like no token at all.
        ->middleware(['throttle:cart', 'optional-customer'])->name('cart.validate');

    // Times to order for later at a branch (G-124). Open to guests, like the cart.
    Route::get('branches/{branch}/slots', [CustomerOrderController::class, 'slots'])
        ->whereUuid('branch')->middleware(['throttle:cart', 'optional-customer'])->name('branches.slots');
});

/*
 * A driver who forgot their password (audit NF-106). Sends an SMS, so behind
 * the same limits as a sign-in code.
 */
Route::post('driver/password/forgot', [DriverPasswordController::class, 'forgot'])
    ->middleware(['throttle:otp-request', RiskCheckpoint::class.':otp_request,driver'])->name('driver.password.forgot');
Route::post('driver/password/reset', [DriverPasswordController::class, 'reset'])
    ->middleware('throttle:otp-verify')->name('driver.password.reset');

/*
 * Partner API (tracker G-126, docs/api/partner.md).
 *
 * Read-only, authenticated by a partner API key rather than a person's
 * token, limited per verified key (refused keys per address, NF-161), and
 * scoped: each route names the scope the key's app must hold, and every
 * answer is limited to the app's restaurants.
 */
Route::prefix('partner')->name('partner.')->middleware('throttle:partner')->group(function (): void {
    Route::get('orders', [PartnerOrderController::class, 'index'])->middleware('partner:orders:read')->name('orders.index');
    Route::get('orders/{order}', [PartnerOrderController::class, 'show'])
        ->whereUuid('order')->middleware('partner:orders:read')->name('orders.show');
    Route::get('restaurants', [PartnerMenuController::class, 'restaurants'])->middleware('partner:menu:read')->name('restaurants.index');
    Route::get('restaurants/{restaurant}/menu', [PartnerMenuController::class, 'menu'])
        ->whereUuid('restaurant')->middleware('partner:menu:read')->name('restaurants.menu');
});

/*
 * POS integration API, v1 (docs/integrations/pos-api.md).
 *
 * A restaurant's POS - or an aggregator such as Deliverect - acts on one
 * location: a branch connected to it. Authenticated by a partner API key of
 * a POS provider (pos:integrate), limited per verified key (refused keys
 * per address), every write safe to retry with an Idempotency-Key.
 */
Route::prefix('pos/locations/{location}')->name('pos.')->whereUuid('location')
    ->middleware(['throttle:pos', 'pos', 'pos-idempotency'])->group(function (): void {
        Route::get('/', [PosLocationController::class, 'show'])->name('location.show');
        Route::patch('/', [PosLocationController::class, 'update'])->name('location.update');
        Route::get('store', [PosLocationController::class, 'store'])->name('store.show');
        Route::put('store/status', [PosLocationController::class, 'setStatus'])->name('store.status');
        Route::put('store/busy', [PosLocationController::class, 'setBusy'])->name('store.busy');
        Route::delete('store/busy', [PosLocationController::class, 'endBusy'])->name('store.busy.end');
        Route::post('items/snooze', [PosLocationController::class, 'snooze'])->name('items.snooze');
        Route::post('items/unsnooze', [PosLocationController::class, 'unsnooze'])->name('items.unsnooze');
        Route::get('orders', [PosOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{order}', [PosOrderController::class, 'show'])->whereUuid('order')->name('orders.show');
        Route::post('orders/{order}/accept', [PosOrderController::class, 'accept'])->whereUuid('order')->name('orders.accept');
        Route::post('orders/{order}/delay', [PosOrderController::class, 'delay'])->whereUuid('order')->name('orders.delay');
        Route::post('orders/{order}/reject', [PosOrderController::class, 'reject'])->whereUuid('order')->name('orders.reject');
        Route::post('orders/{order}/status', [PosOrderController::class, 'status'])->whereUuid('order')->name('orders.status');
        Route::post('sandbox/orders', [PosOrderController::class, 'simulate'])->name('sandbox.orders');
        Route::get('menu', [PosMenuController::class, 'show'])->name('menu.show');
        Route::post('menu', [PosMenuController::class, 'push'])->middleware('throttle:pos-menu')->name('menu.push');
        Route::get('menu/imports/{import}', [PosMenuController::class, 'import'])->whereUuid('import')->name('menu.imports.show');
    });

/*
 * Applying to deliver.
 *
 * Open to anyone, behind the same limits as a customer signup because it
 * sends an SMS. The account it creates is pending: it can sign in and upload
 * documents, and cannot go online until an administrator approves it.
 */
Route::middleware('feature:driver-self-signup')->group(function (): void {
    Route::post('driver/signup', [DriverSignupController::class, 'begin'])
        ->middleware('throttle:otp-request')->name('driver.signup');
    Route::post('driver/signup/verify', [DriverSignupController::class, 'verify'])
        ->middleware('throttle:otp-verify')->name('driver.signup.verify');
});

/*
 * Payment providers report outcomes here, authenticated by the signature on
 * the body rather than by a session.
 */
Route::post('payments/webhooks/{provider}', PaymentWebhookController::class)
    ->where('provider', '[a-z_]+')->middleware('throttle:payment-webhooks')->name('payments.webhook');

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::post('auth/logout', [LoginController::class, 'destroy'])->name('auth.logout');
    Route::get('auth/me', [LoginController::class, 'me'])->name('auth.me');

    // Each checks the account's password, so each has a tight limit (review L2).
    Route::post('auth/two-factor', [TwoFactorController::class, 'store'])
        ->middleware('throttle:password-check')->name('auth.two-factor.store');
    Route::post('auth/two-factor/confirm', [TwoFactorController::class, 'confirm'])
        ->middleware('throttle:account-actions')->name('auth.two-factor.confirm');
    Route::delete('auth/two-factor', [TwoFactorController::class, 'destroy'])
        ->middleware(['throttle:account-actions', 'throttle:password-check'])->name('auth.two-factor.destroy');
    // Change the password while signed in (staging report, S16).
    Route::put('auth/password', [PasswordController::class, 'change'])
        ->middleware(['throttle:account-actions', 'throttle:password-check'])->name('auth.password.change');

    /*
     * The realtime polling fallback.
     *
     * Every client reads its events from here, whether or not it holds a
     * socket - a socket is a latency optimisation, not a second source of
     * truth. The audiences are computed from the authenticated account, so a
     * client cannot ask for a channel it is not entitled to.
     */
    Route::get('events', EventController::class)->name('events');

    /*
     * WebSocket channel authorisation.
     *
     * A socket client asks here before joining a private channel, carrying the
     * same bearer token as every other call. The answer comes from
     * routes/channels.php, which applies the same audience rules as the feed
     * above - so a socket can never hear what polling would not have shown.
     */
    Route::post('broadcasting/auth', [BroadcastController::class, 'authenticate'])
        ->name('broadcasting.auth');

    /*
     * Push notifications: an app install says where it can be reached.
     */
    Route::post('devices', [DeviceController::class, 'store'])->name('devices.store');
    Route::delete('devices', [DeviceController::class, 'destroy'])->name('devices.destroy');

    /*
     * Driver.
     *
     * Every route here works from the authenticated user's own driver record,
     * bound by the `driver` middleware. None of them accepts a driver id, so
     * there is no endpoint through which one driver could act as another.
     *
     * Note what is absent: nothing creates an offer or assigns a delivery. A
     * driver can only answer what dispatch has already decided.
     */
    Route::prefix('driver')->name('driver.')->middleware('driver')->group(function (): void {
        Route::get('profile', [DriverProfileController::class, 'show'])->name('profile');
        Route::post('availability', [DriverProfileController::class, 'availability'])->name('availability');
        Route::post('location', [DriverProfileController::class, 'location'])
            ->middleware('throttle:location')->name('location');

        Route::get('offers', [DriverOfferController::class, 'index'])->name('offers.index');

        /*
         * whereUuid on every identifier.
         *
         * Without it a malformed id reaches the database and PostgreSQL
         * rejects it as invalid uuid syntax - which is a 500 carrying the SQL
         * rather than a clean 404, and a way to probe the shape of the schema.
         */
        Route::post('offers/{offer}/accept', [DriverOfferController::class, 'accept'])
            ->whereUuid('offer')->middleware('idempotency')->name('offers.accept');
        Route::post('offers/{offer}/decline', [DriverOfferController::class, 'decline'])
            ->whereUuid('offer')->middleware('idempotency')->name('offers.decline');

        Route::get('delivery/current', [DriverDeliveryController::class, 'current'])->name('delivery.current');
        Route::post('delivery/{delivery}/advance', [DriverDeliveryController::class, 'advance'])
            ->whereUuid('delivery')->middleware('idempotency')->name('delivery.advance');

        /*
         * Handover verification takes an idempotency key (audit DA-17).
         *
         * The Driver app keeps a code typed with no signal and sends it when
         * the signal returns, with the key it was given when typed; a code
         * sent twice that way must not complete the delivery twice. Only a
         * successful answer is ever replayed - EnforcesIdempotency stores
         * nothing for a refusal - so every wrong code still counts against
         * the attempt limit, which is what kept this route unwrapped before.
         */
        Route::post('delivery/{delivery}/handover', [DriverDeliveryController::class, 'handover'])
            ->whereUuid('delivery')->middleware(['throttle:handover', 'idempotency'])->name('delivery.handover');
        // Stuck at the door: ask operations for help (audit NF-102). A request
        // sent again after a lost answer alerts operations once (DA-17).
        Route::post('delivery/{delivery}/help', [DriverDeliveryController::class, 'help'])
            ->whereUuid('delivery')->middleware(['throttle:account-actions', 'idempotency'])->name('delivery.help');
        // Proof of delivery (feature #41): a photo of the hand-over, and
        // leaving the order at the door when the customer asked for that.
        Route::post('delivery/{delivery}/proof-photo', [DriverDeliveryController::class, 'proofPhoto'])
            ->whereUuid('delivery')->middleware('throttle:account-actions')->name('delivery.proof-photo');
        Route::post('delivery/{delivery}/left-at-door', [DriverDeliveryController::class, 'leftAtDoor'])
            ->whereUuid('delivery')->middleware(['throttle:handover', 'idempotency'])->name('delivery.left-at-door');
        // The handover failed: report it with a photo (audit G-131).
        Route::post('delivery/{delivery}/failed', [DriverDeliveryController::class, 'failed'])
            ->whereUuid('delivery')->middleware('throttle:account-actions')->name('delivery.failed');

        // The driver's inbox: document reminders and the like (audit G-121).
        Route::get('notifications', [CustomerNotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [CustomerNotificationController::class, 'readAll'])->name('notifications.read-all');

        Route::get('documents', [DriverDocumentController::class, 'index'])->name('documents.index');
        Route::post('documents', [DriverDocumentController::class, 'store'])
            ->middleware('throttle:account-actions')->name('documents.store');

        // The driver agreement and where the driver is paid (tracker G-121).
        Route::get('agreement', [DriverAgreementController::class, 'show'])->name('agreement.show');
        Route::post('agreement/accept', [DriverAgreementController::class, 'accept'])
            ->middleware('throttle:account-actions')->name('agreement.accept');
        Route::get('payout-account', [DriverPayoutController::class, 'show'])->name('payout-account.show');
        Route::post('payout-account', [DriverPayoutController::class, 'store'])
            ->middleware(['throttle:account-actions', 'idempotency'])->name('payout-account.store');

        Route::get('earnings', [DriverEarningsController::class, 'index'])->name('earnings');
        Route::get('deliveries', [DriverEarningsController::class, 'history'])->name('deliveries');
    });

    /*
     * Customer, authenticated.
     *
     * Every route works from the authenticated customer's own record. None
     * takes a customer id, and owned records are looked up scoped by
     * customer_id rather than fetched and then checked - so another customer's
     * address is indistinguishable from one that does not exist.
     */
    Route::prefix('customer')->name('customer.')->group(function (): void {
        Route::get('me', [CustomerAuthController::class, 'me'])->name('me');
        Route::patch('me', [CustomerAuthController::class, 'update'])
            ->middleware('throttle:account-actions')->name('me.update');
        Route::post('logout', [CustomerAuthController::class, 'logout'])->name('logout');
        // Stay signed in: a new token before the thirty days run out.
        Route::post('auth/refresh', [CustomerAuthController::class, 'refresh'])
            ->middleware('throttle:account-actions')->name('auth.refresh');
        Route::post('account/deletion-code', [CustomerAuthController::class, 'deletionCode'])
            ->middleware('throttle:account-actions')->name('account.deletion-code');
        Route::delete('account', [CustomerAuthController::class, 'destroy'])
            ->middleware('throttle:account-actions')->name('account.destroy');
        // The notifications inbox and its settings (audit G-112).
        Route::get('notifications', [CustomerNotificationController::class, 'index'])->name('notifications.index');
        Route::post('notifications/read-all', [CustomerNotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::post('notifications/{notification}/read', [CustomerNotificationController::class, 'read'])
            ->whereUuid('notification')->name('notifications.read');
        // A campaign message opened from its push (close-out: marketing and push).
        Route::post('campaign-messages/{message}/opened', [CustomerNotificationController::class, 'campaignOpened'])
            ->whereUuid('message')->name('campaign-messages.opened');
        Route::get('notification-settings', [CustomerNotificationController::class, 'settings'])->name('notification-settings.show');
        Route::patch('notification-settings', [CustomerNotificationController::class, 'updateSettings'])
            ->middleware('throttle:cart')->name('notification-settings.update');

        // Favourite restaurants, kept with the account (audit G-103).
        Route::get('favourites', [CustomerFavouriteController::class, 'index'])->name('favourites.index');
        Route::put('favourites/{restaurant}', [CustomerFavouriteController::class, 'store'])
            ->whereUuid('restaurant')->middleware('throttle:cart')->name('favourites.store');
        Route::delete('favourites/{restaurant}', [CustomerFavouriteController::class, 'destroy'])
            ->whereUuid('restaurant')->middleware('throttle:cart')->name('favourites.destroy');

        // Everything held about the customer, for them to keep (audit G-128).
        Route::get('account/export', [CustomerAuthController::class, 'export'])
            ->middleware('throttle:account-actions')->name('account.export');

        Route::get('addresses', [CustomerAddressController::class, 'index'])->name('addresses.index');
        Route::post('addresses', [CustomerAddressController::class, 'store'])
            ->middleware('idempotency')->name('addresses.store');
        Route::patch('addresses/{address}', [CustomerAddressController::class, 'update'])
            ->whereUuid('address')->name('addresses.update');
        Route::delete('addresses/{address}', [CustomerAddressController::class, 'destroy'])
            ->whereUuid('address')->name('addresses.destroy');
        Route::post('addresses/{address}/default', [CustomerAddressController::class, 'makeDefault'])
            ->whereUuid('address')->name('addresses.default');

        /*
         * Ordering.
         *
         * `idempotency:required` on creation: a POST with no key is refused
         * rather than quietly accepted, because a retried request without one
         * is a second order and the person it costs is the customer.
         */
        Route::post('orders', [CustomerOrderController::class, 'store'])
            // Trust and safety checks after the replay check (B4).
            ->middleware(['idempotency:required', RiskCheckpoint::class.':checkout'])->name('orders.store');
        Route::get('orders', [CustomerOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/active', [CustomerOrderController::class, 'active'])->name('orders.active');
        // "Your usual" on Home: dishes ordered again and again.
        Route::get('orders/usual', [CustomerOrderController::class, 'usual'])->name('orders.usual');
        Route::get('orders/{order}', [CustomerOrderController::class, 'show'])
            ->whereUuid('order')->name('orders.show');
        Route::get('orders/{order}/tracking', [CustomerOrderController::class, 'tracking'])
            ->whereUuid('order')->name('orders.tracking');
        Route::post('orders/{order}/cancel', [CustomerOrderController::class, 'cancel'])
            ->whereUuid('order')->middleware('idempotency')->name('orders.cancel');

        // The order card on an iPhone's lock screen: its push token, so it
        // stays up to date while the app is closed.
        Route::put('orders/{order}/live-activity', [CustomerLiveActivityController::class, 'store'])
            ->whereUuid('order')->middleware('throttle:cart')->name('orders.live-activity.store');
        Route::delete('orders/{order}/live-activity', [CustomerLiveActivityController::class, 'destroy'])
            ->whereUuid('order')->name('orders.live-activity.destroy');

        /*
         * The handover code, for the customer's own live delivery.
         *
         * The only endpoint that returns one in plaintext, and it returns it
         * only to the customer whose order it is. Rate-limited because each
         * call rotates the code: without a limit, a loop could invalidate a
         * code faster than a driver could type the one they were just given.
         */
        Route::get('orders/{order}/handover-code', [CustomerHandoverCodeController::class, 'show'])
            ->whereUuid('order')->name('orders.handover-code.show');
        Route::post('orders/{order}/handover-code', [CustomerHandoverCodeController::class, 'store'])
            ->whereUuid('order')->middleware('throttle:handover-issue')
            ->name('orders.handover-code.store');

        Route::post('orders/{order}/payments', [CustomerPaymentController::class, 'store'])
            ->whereUuid('order')->middleware(['feature:mobile-money-payments', 'idempotency:required'])
            ->name('orders.payments.store');
        // A tip for the driver after delivery, paid by mobile money (#54).
        Route::post('orders/{order}/tip', [CustomerPaymentController::class, 'tip'])
            ->whereUuid('order')->middleware(['feature:mobile-money-payments', 'idempotency:required'])
            ->name('orders.tip.store');
        Route::get('payments/{payment}', [CustomerPaymentController::class, 'show'])
            ->whereUuid('payment')->name('payments.show');

        Route::get('loyalty', [CustomerLoyaltyController::class, 'show'])->name('loyalty');
        Route::get('loyalty/ledger', [CustomerLoyaltyController::class, 'ledger'])->name('loyalty.ledger');
    });

    /*
     * Restaurant Owner.
     */
    Route::prefix('owner')->name('owner.')->group(function (): void {
        Route::get('restaurants', [OwnerRestaurantController::class, 'index'])->name('restaurants.index');
        Route::get('branches/{branch}', [OwnerRestaurantController::class, 'showBranch'])
            ->whereUuid('branch')->name('branches.show');

        /*
         * {branch} accepts a uuid or the literal "all".
         *
         * "all" is combined reporting and is read-only: the read endpoints
         * honour it, and every write refuses it server-side rather than
         * trusting the portal to have hidden the controls.
         */
        $branchScope = 'branch';
        $scopePattern = '[0-9a-fA-F-]{36}|all';

        Route::get('branches/{branch}/dashboard', [OwnerBranchController::class, 'dashboard'])->middleware('read-replica')
            ->where($branchScope, $scopePattern)->name('branches.dashboard');
        Route::get('branches/{branch}/orders', [OwnerOrderController::class, 'index'])
            ->where($branchScope, $scopePattern)->name('branches.orders');
        Route::get('branches/{branch}/reports', OwnerReportController::class)->middleware('read-replica')
            ->where($branchScope, $scopePattern)->name('branches.reports');

        Route::get('branches/{branch}/hours', [OwnerBranchController::class, 'hours'])
            ->whereUuid('branch')->name('branches.hours');
        Route::put('branches/{branch}/hours', [OwnerBranchController::class, 'updateHours'])
            ->where($branchScope, $scopePattern)->middleware('idempotency')->name('branches.hours.update');
        Route::post('branches/{branch}/closures', [OwnerBranchController::class, 'closure'])
            ->where($branchScope, $scopePattern)->middleware('idempotency')->name('branches.closures.store');
        Route::post('branches/{branch}/closures/{closure}/end', [OwnerBranchController::class, 'endClosure'])
            ->where($branchScope, $scopePattern)->whereUuid('closure')->middleware('idempotency')->name('branches.closures.end');
        // Busy mode: extra preparation minutes for a while (audit G-131).
        // The branch's POS connection (docs/integrations/pos-api.md).
        Route::get('branches/{branch}/integration', [OwnerIntegrationController::class, 'show'])->whereUuid('branch')->name('branches.integration');
        Route::patch('branches/{branch}/integration', [OwnerIntegrationController::class, 'update'])->whereUuid('branch')->name('branches.integration.update');
        Route::post('branches/{branch}/integration/enable', [OwnerIntegrationController::class, 'enable'])->whereUuid('branch')->name('branches.integration.enable');
        Route::post('branches/{branch}/integration/disable', [OwnerIntegrationController::class, 'disable'])->whereUuid('branch')->name('branches.integration.disable');
        Route::post('branches/{branch}/integration/keys', [OwnerIntegrationController::class, 'issueKey'])->whereUuid('branch')->middleware('idempotency')->name('branches.integration.keys.store');
        Route::post('branches/{branch}/integration/keys/{key}/rotate', [OwnerIntegrationController::class, 'rotateKey'])->whereUuid('branch')->whereUuid('key')->middleware('idempotency')->name('branches.integration.keys.rotate');
        Route::post('branches/{branch}/integration/keys/{key}/revoke', [OwnerIntegrationController::class, 'revokeKey'])->whereUuid('branch')->whereUuid('key')->name('branches.integration.keys.revoke');
        Route::put('branches/{branch}/integration/webhook', [OwnerIntegrationController::class, 'webhook'])->whereUuid('branch')->middleware('idempotency')->name('branches.integration.webhook');
        Route::post('branches/{branch}/integration/webhook/rotate-secret', [OwnerIntegrationController::class, 'rotateSecret'])->whereUuid('branch')->middleware('idempotency')->name('branches.integration.webhook.rotate');
        Route::post('branches/{branch}/integration/test', [OwnerIntegrationController::class, 'test'])->whereUuid('branch')->middleware('idempotency')->name('branches.integration.test');
        Route::get('branches/{branch}/integration/deliveries', [OwnerIntegrationController::class, 'deliveries'])->whereUuid('branch')->name('branches.integration.deliveries');
        Route::post('branches/{branch}/integration/deliveries/{delivery}/resend', [OwnerIntegrationController::class, 'resend'])->whereUuid('branch')->whereUuid('delivery')->middleware('idempotency')->name('branches.integration.resend');
        Route::get('branches/{branch}/integration/attention', [OwnerIntegrationController::class, 'attention'])->whereUuid('branch')->name('branches.integration.attention');

        Route::put('branches/{branch}/busy', [OwnerBranchController::class, 'busy'])
            ->where($branchScope, $scopePattern)->name('branches.busy');
        Route::delete('branches/{branch}/busy', [OwnerBranchController::class, 'endBusy'])
            ->where($branchScope, $scopePattern)->name('branches.busy.end');
        // Pausing, special days and automatic acceptance (restaurant ops,
        // docs/product/restaurant-ops-research.md).
        Route::get('branches/{branch}/operations', [OwnerOperationsController::class, 'show'])
            ->whereUuid('branch')->name('branches.operations');
        Route::post('branches/{branch}/pause', [OwnerOperationsController::class, 'pause'])
            ->where($branchScope, $scopePattern)->middleware('idempotency')->name('branches.pause');
        Route::delete('branches/{branch}/pause', [OwnerOperationsController::class, 'resume'])
            ->where($branchScope, $scopePattern)->name('branches.pause.end');
        Route::post('branches/{branch}/special-days', [OwnerOperationsController::class, 'storeSpecialDay'])
            ->where($branchScope, $scopePattern)->middleware('idempotency')->name('branches.special-days.store');
        Route::delete('branches/{branch}/special-days/{date}', [OwnerOperationsController::class, 'destroySpecialDay'])
            ->where($branchScope, $scopePattern)->where('date', '\d{4}-\d{2}-\d{2}')->name('branches.special-days.destroy');
        Route::put('branches/{branch}/auto-accept', [OwnerOperationsController::class, 'autoAccept'])
            ->where($branchScope, $scopePattern)->name('branches.auto-accept');

        // A restaurant's menus and which branch sells which (restaurant ops, item 4).
        Route::get('branches/{branch}/menus', [OwnerMenusController::class, 'index'])
            ->whereUuid('branch')->name('menus.index');
        Route::post('branches/{branch}/menus', [OwnerMenusController::class, 'store'])
            ->where($branchScope, $scopePattern)->middleware('idempotency')->name('menus.store');
        Route::patch('branches/{branch}/menus/{menu}', [OwnerMenusController::class, 'update'])
            ->where($branchScope, $scopePattern)->whereUuid('menu')->name('menus.update');
        Route::delete('branches/{branch}/menus/{menu}', [OwnerMenusController::class, 'destroy'])
            ->where($branchScope, $scopePattern)->whereUuid('menu')->name('menus.destroy');
        Route::post('branches/{branch}/menus/{menu}/copy', [OwnerMenusController::class, 'copy'])
            ->where($branchScope, $scopePattern)->whereUuid('menu')->middleware('idempotency')->name('menus.copy');
        Route::put('branches/{branch}/menus/{menu}/branches', [OwnerMenusController::class, 'assign'])
            ->where($branchScope, $scopePattern)->whereUuid('menu')->name('menus.branches');
        Route::put('branches/{branch}/menus/{menu}/serving-times', [OwnerMenusController::class, 'servingTimes'])
            ->where($branchScope, $scopePattern)->whereUuid('menu')->name('menus.serving-times');
        Route::patch('branches/{branch}/menu/items/{item}/branch-price', [OwnerMenusController::class, 'branchPrice'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.items.branch-price');

        Route::get('orders/{order}', [OwnerOrderController::class, 'show'])
            ->whereUuid('order')->name('orders.show');
        // The redesigned order page's extra facts (portal redesign, Dec 2026).
        Route::get('orders/{order}/detail', OwnerOrderDetailController::class)->whereUuid('order')->name('orders.detail');
        Route::post('orders/{order}/stage', [OwnerOrderController::class, 'stage'])
            ->whereUuid('order')->middleware('idempotency')->name('orders.stage');
        // Ask TastyLife for another driver ("Change" beside the driver).
        Route::post('orders/{order}/driver-change', [OwnerOrderController::class, 'changeDriver'])
            ->whereUuid('order')->middleware('throttle:account-actions')->name('orders.driver-change');
        // Take an item off after it ran out (audit G-131).
        Route::post('orders/{order}/adjustments', [OwnerOrderController::class, 'adjust'])
            ->whereUuid('order')->middleware('idempotency')->name('orders.adjustments.store');

        // Joining TastyLife: the setup checklist (audit G-120).
        Route::get('restaurants/{restaurant}/setup', [OwnerOnboardingController::class, 'setup'])
            ->whereUuid('restaurant')->name('restaurants.setup');
        Route::patch('restaurants/{restaurant}/profile', [OwnerOnboardingController::class, 'updateProfile'])
            ->whereUuid('restaurant')->name('restaurants.profile');
        Route::post('restaurants/{restaurant}/branches', [OwnerOnboardingController::class, 'storeBranch'])
            ->whereUuid('restaurant')->middleware('idempotency')->name('restaurants.branches.store');
        Route::post('restaurants/{restaurant}/setup/submit', [OwnerOnboardingController::class, 'submit'])
            ->whereUuid('restaurant')->name('restaurants.setup.submit');

        Route::get('branches/{branch}/menu', [OwnerMenuController::class, 'index'])
            ->whereUuid('branch')->name('menu.index');
        Route::post('branches/{branch}/menu/categories', [OwnerMenuController::class, 'storeCategory'])
            ->where($branchScope, $scopePattern)->name('menu.categories.store');
        Route::patch('branches/{branch}/menu/categories/{category}', [OwnerMenuController::class, 'updateCategory'])
            ->where($branchScope, $scopePattern)->whereUuid('category')->name('menu.categories.update');
        Route::delete('branches/{branch}/menu/categories/{category}', [OwnerMenuController::class, 'destroyCategory'])
            ->where($branchScope, $scopePattern)->whereUuid('category')->name('menu.categories.destroy');
        Route::post('branches/{branch}/menu/items', [OwnerMenuController::class, 'storeItem'])
            ->where($branchScope, $scopePattern)->name('menu.items.store');
        Route::patch('branches/{branch}/menu/items/{item}', [OwnerMenuController::class, 'updateItem'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.items.update');
        Route::post('branches/{branch}/menu/items/{item}/image', [OwnerMenuController::class, 'uploadImage'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.items.image');
        Route::delete('branches/{branch}/menu/items/{item}/image', [OwnerMenuController::class, 'removeImage'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.items.image.destroy');
        Route::patch('branches/{branch}/menu/items/{item}/availability', [OwnerMenuController::class, 'setAvailability'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.items.availability');
        Route::patch('branches/{branch}/menu/items/{item}/inventory', [OwnerMenuController::class, 'setInventory'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.items.inventory');

        Route::delete('branches/{branch}/menu/items/{item}', [OwnerMenuController::class, 'destroyItem'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.items.destroy');

        // Option groups and extras (audit NF-027).
        Route::post('branches/{branch}/menu/items/{item}/option-groups', [OwnerMenuController::class, 'storeOptionGroup'])
            ->where($branchScope, $scopePattern)->whereUuid('item')->name('menu.option-groups.store');
        Route::patch('branches/{branch}/menu/option-groups/{group}', [OwnerMenuController::class, 'updateOptionGroup'])
            ->where($branchScope, $scopePattern)->whereUuid('group')->name('menu.option-groups.update');
        Route::delete('branches/{branch}/menu/option-groups/{group}', [OwnerMenuController::class, 'destroyOptionGroup'])
            ->where($branchScope, $scopePattern)->whereUuid('group')->name('menu.option-groups.destroy');
        Route::post('branches/{branch}/menu/option-groups/{group}/options', [OwnerMenuController::class, 'storeOption'])
            ->where($branchScope, $scopePattern)->whereUuid('group')->name('menu.options.store');
        Route::patch('branches/{branch}/menu/options/{option}', [OwnerMenuController::class, 'updateOption'])
            ->where($branchScope, $scopePattern)->whereUuid('option')->name('menu.options.update');
        Route::delete('branches/{branch}/menu/options/{option}', [OwnerMenuController::class, 'destroyOption'])
            ->where($branchScope, $scopePattern)->whereUuid('option')->name('menu.options.destroy');

        Route::get('restaurants/{restaurant}/staff', [OwnerStaffController::class, 'index'])
            ->whereUuid('restaurant')->name('staff.index');
        Route::post('restaurants/{restaurant}/staff', [OwnerStaffController::class, 'store'])
            ->whereUuid('restaurant')->name('staff.store');
        Route::patch('restaurants/{restaurant}/staff/{member}', [OwnerStaffController::class, 'update'])
            ->whereUuid('restaurant')->whereUuid('member')->name('staff.update');
        Route::post('restaurants/{restaurant}/staff/{member}/resend-invitation', [OwnerStaffController::class, 'resendInvitation'])
            ->whereUuid('restaurant')->whereUuid('member')->name('staff.resend-invitation');
        Route::delete('restaurants/{restaurant}/staff/{member}', [OwnerStaffController::class, 'destroy'])
            ->whereUuid('restaurant')->whereUuid('member')->name('staff.destroy');
    });

    /*
     * Administration.
     *
     * Gated on permissions rather than on the administrator role.
     *
     * A role gate is all-or-nothing, and the brief asks for administrators
     * with explicitly defined permissions - a dispatcher who watches the live
     * board and cannot open a driver's identity documents, for instance. Each
     * controller checks the specific permission it needs, so such an account
     * is simply one holding a narrower set; anyone holding none of them is
     * refused by the first check they reach.
     *
     * 'admin-network': only from an address allowed into the admin console,
     * checked again behind Caddy (docs/ops/admin-vpn.md).
     */
    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('dashboard', AdminDashboardController::class)->middleware('read-replica')->name('dashboard');
        // The overview page's operations home (admin design close-out).
        Route::get('dashboard/summary', AdminDashboardSummaryController::class)->middleware('read-replica')->name('dashboard.summary');
        // The console's frame: menu counts, status, cities, and the top bar's search.
        Route::get('shell', [ShellController::class, 'show'])->name('shell');
        Route::get('search', [ShellController::class, 'search'])->middleware('throttle:60,1')->name('search');

        Route::get('restaurants', [AdminRestaurantController::class, 'index'])->middleware('read-replica')->name('restaurants.index');
        // Restaurants as the portal redesign lists them.
        Route::get('restaurants/board', RestaurantsBoardController::class)->middleware('read-replica')->name('restaurants.board');
        Route::get('restaurants/{restaurant}/overview', RestaurantOverviewController::class)->whereUuid('restaurant')->middleware('read-replica')->name('restaurants.overview');
        Route::get('restaurants/{restaurant}/details/{part}', [RestaurantDetailsController::class, 'show'])->whereUuid('restaurant')->where('part', 'menu|money|reviews|audit')->middleware('read-replica')->name('restaurants.details');
        Route::post('restaurants/{restaurant}/branches', [RestaurantDetailsController::class, 'storeBranch'])->whereUuid('restaurant')->middleware('throttle:account-actions')->name('restaurants.branches.store');
        Route::get('restaurants/{restaurant}', [AdminRestaurantController::class, 'show'])
            ->whereUuid('restaurant')->name('restaurants.show');
        Route::post('restaurants/{restaurant}/status', [AdminRestaurantController::class, 'changeStatus'])
            ->whereUuid('restaurant')->middleware('idempotency')->name('restaurants.status');
        Route::post('owners', [AdminRestaurantController::class, 'storeOwner'])->middleware('idempotency')->name('owners.store');
        // TastyLife decides automatic acceptance for a branch (restaurant ops, item 3).
        Route::put('branches/{branch}/auto-accept', [AdminRestaurantController::class, 'autoAccept'])
            ->whereUuid('branch')->name('branches.auto-accept');

        // Restaurant applications (audit G-120).
        Route::get('restaurant-applications', [AdminRestaurantApplicationController::class, 'index'])->name('restaurant-applications.index');
        Route::post('restaurant-applications/{application}/approve', [AdminRestaurantApplicationController::class, 'approve'])
            ->whereUuid('application')->middleware('idempotency')->name('restaurant-applications.approve');
        Route::post('restaurant-applications/{application}/reject', [AdminRestaurantApplicationController::class, 'reject'])
            ->whereUuid('application')->middleware('idempotency')->name('restaurant-applications.reject');

        // Delivery fees and tax (audit G-115).
        Route::get('pricing', [AdminPricingController::class, 'index'])->name('pricing.index');
        Route::post('pricing/fee-rules', [AdminPricingController::class, 'storeRule'])->middleware('idempotency')->name('pricing.fee-rules.store');
        Route::patch('pricing/fee-rules/{rule}', [AdminPricingController::class, 'updateRule'])->whereUuid('rule')->name('pricing.fee-rules.update');
        Route::post('pricing/tax-rates', [AdminPricingController::class, 'storeRate'])->middleware('idempotency')->name('pricing.tax-rates.store');
        Route::patch('pricing/tax-rates/{rate}', [AdminPricingController::class, 'updateRate'])->whereUuid('rate')->name('pricing.tax-rates.update');
        // Busy-time delivery fee (tracker G-124, #59).
        Route::post('pricing/busy-fee-rules', [AdminPricingController::class, 'storeBusyRule'])->middleware('idempotency')->name('pricing.busy-fee-rules.store');
        Route::post('pricing/busy-fee-rules/preview', [AdminPricingController::class, 'previewBusyRule'])->name('pricing.busy-fee-rules.preview');
        Route::patch('pricing/busy-fee-rules/{rule}', [AdminPricingController::class, 'updateBusyRule'])->whereUuid('rule')->name('pricing.busy-fee-rules.update');

        // Fraud and risk (audit G-118).
        Route::get('risk/flags', [AdminRiskController::class, 'flags'])->name('risk.flags.index');
        Route::post('risk/flags/{flag}/resolve', [AdminRiskController::class, 'resolve'])->whereUuid('flag')->name('risk.flags.resolve');
        Route::get('risk/settings', [AdminRiskController::class, 'settings'])->name('risk.settings.show');
        Route::put('risk/settings', [AdminRiskController::class, 'updateSettings'])->name('risk.settings.update');

        // Stopping an account and managing administrators (audit NF-006).
        Route::get('accounts', [AdminAccountController::class, 'index'])->middleware('read-replica')->name('accounts.index');
        Route::middleware('throttle:account-actions')->group(function (): void {
            Route::post('accounts/{user}/suspend', [AdminAccountController::class, 'suspend'])
                ->whereUuid('user')->name('accounts.suspend');
            Route::post('accounts/{user}/reinstate', [AdminAccountController::class, 'reinstate'])
                ->whereUuid('user')->name('accounts.reinstate');
            Route::post('accounts/{user}/sign-out-everywhere', [AdminAccountController::class, 'signOutEverywhere'])
                ->whereUuid('user')->name('accounts.sign-out-everywhere');
            Route::post('accounts/{user}/two-factor/reset', [AdminAccountController::class, 'resetTwoFactor'])
                ->whereUuid('user')->name('accounts.two-factor.reset');
            Route::post('administrators', [AdminAccountController::class, 'storeAdministrator'])
                ->name('administrators.store');
            Route::delete('administrators/{user}', [AdminAccountController::class, 'removeAdministrator'])
                ->whereUuid('user')->name('administrators.destroy');
        });

        Route::get('drivers', [AdminDriverController::class, 'index'])->middleware('read-replica')->name('drivers.index');
        // Drivers and delivery companies on one page (portal redesign).
        Route::get('drivers/board', DriversBoardController::class)->middleware('read-replica')->name('drivers.board');
        // The driver agreement and payout accounts (tracker G-121). Before
        // drivers/{driver}.
        Route::get('drivers/agreements', [AdminDriverAgreementController::class, 'index'])->name('drivers.agreements.index');
        Route::post('drivers/agreements', [AdminDriverAgreementController::class, 'store'])->middleware('idempotency')->name('drivers.agreements.store');
        Route::post('drivers/agreements/{agreement}/publish', [AdminDriverAgreementController::class, 'publish'])
            ->whereUuid('agreement')->middleware('idempotency')->name('drivers.agreements.publish');
        Route::get('drivers/payout-accounts', [AdminDriverPayoutController::class, 'index'])->name('drivers.payout-accounts.index');
        Route::get('drivers/payout-accounts/{account}', [AdminDriverPayoutController::class, 'reveal'])
            ->whereUuid('account')->name('drivers.payout-accounts.show');
        Route::post('drivers/payout-accounts/{account}/verify', [AdminDriverPayoutController::class, 'verify'])
            ->whereUuid('account')->middleware('idempotency')->name('drivers.payout-accounts.verify');
        Route::post('drivers/payout-accounts/{account}/reject', [AdminDriverPayoutController::class, 'reject'])
            ->whereUuid('account')->middleware('idempotency')->name('drivers.payout-accounts.reject');
        Route::get('drivers/{driver}/payout-accounts', [AdminDriverPayoutController::class, 'forDriver'])
            ->whereUuid('driver')->name('drivers.payout-accounts.for-driver');
        // Documents expiring soon or expired (audit G-121). Before drivers/{driver}.
        Route::get('drivers/documents/expiring', [AdminDriverController::class, 'expiringDocuments'])->name('drivers.documents.expiring');
        Route::get('drivers/{driver}', [AdminDriverController::class, 'show'])
            ->whereUuid('driver')->name('drivers.show');
        Route::get('drivers/{driver}/documents/{document}', [AdminDriverController::class, 'document'])
            ->whereUuid('driver')->whereUuid('document')->name('drivers.documents.show');
        Route::post('drivers/{driver}/documents/{document}/review', [AdminDriverController::class, 'reviewDocument'])
            ->whereUuid('driver')->whereUuid('document')->middleware('idempotency')->name('drivers.documents.review');
        Route::post('drivers/{driver}/kyc', [AdminDriverController::class, 'decide'])
            ->whereUuid('driver')->middleware('idempotency')->name('drivers.kyc');

        /*
         * The live driver map, behind its own permission.
         *
         * Separate from the driver roster on purpose: watching where a person
         * is through their working day is a different thing from seeing that
         * they are on shift, and each look is written to the audit trail.
         */
        Route::get('drivers/live-locations', [AdminDriverLocationController::class, 'index'])
            ->name('drivers.live-locations');
        Route::get('drivers/{driver}/location', [AdminDriverLocationController::class, 'show'])
            ->whereUuid('driver')->name('drivers.location');

        /*
         * Orders the kitchen has finished that nobody is carrying.
         *
         * Dispatch does not run on its own when an order is marked ready, so
         * without this queue a finished order is invisible to operations:
         * there is no delivery row for the deliveries list to show.
         */
        Route::get('orders/awaiting-dispatch', [AdminOrderController::class, 'awaitingDispatch'])
            ->name('orders.awaiting-dispatch');
        // Any order, by reference, customer name or phone (audit NF-135).
        Route::get('orders', [AdminOrderController::class, 'index'])->middleware('read-replica')->name('orders.index');
        Route::get('orders/views', [AdminOrderController::class, 'views'])->middleware('read-replica')->name('orders.views');
        Route::get('orders/{order}/overview', OrderOverviewController::class)->whereUuid('order')->name('orders.overview');
        Route::get('orders/{order}', [AdminOrderController::class, 'show'])
            ->whereUuid('order')->name('orders.show');
        Route::post('orders/{order}/dispatch', [AdminOrderController::class, 'dispatchOrder'])
            ->whereUuid('order')->middleware('idempotency')->name('orders.dispatch');
        Route::post('orders/{order}/release-hold', [AdminRiskController::class, 'releaseHold'])
            ->whereUuid('order')->middleware('idempotency')->name('orders.release-hold');

        // Failed deliveries (audit G-131).
        Route::get('delivery-failures', [AdminDeliveryFailureController::class, 'index'])->name('delivery-failures.index');
        Route::get('delivery-failures/{failure}', [AdminDeliveryFailureController::class, 'show'])
            ->whereUuid('failure')->name('delivery-failures.show');
        Route::post('delivery-failures/{failure}/resolve', [AdminDeliveryFailureController::class, 'resolve'])
            ->whereUuid('failure')->middleware('idempotency')->name('delivery-failures.resolve');
        Route::get('delivery-failures/{failure}/evidence', [AdminDeliveryFailureController::class, 'evidence'])
            ->whereUuid('failure')->name('delivery-failures.evidence');

        Route::get('deliveries', [AdminDeliveryController::class, 'index'])->middleware('read-replica')->name('deliveries.index');
        // The driver's hand-over photo (feature #41), audited per view.
        Route::get('deliveries/{delivery}/proof-photo', [AdminDeliveryController::class, 'proofPhoto'])
            ->whereUuid('delivery')->name('deliveries.proof-photo');
        Route::get('deliveries/{delivery}', [AdminDeliveryController::class, 'show'])
            ->whereUuid('delivery')->name('deliveries.show');
        Route::post('deliveries/{delivery}/cancel', [AdminDeliveryController::class, 'cancel'])
            ->whereUuid('delivery')->middleware('idempotency')->name('deliveries.cancel');
        Route::post('deliveries/{delivery}/reassign', [AdminDeliveryController::class, 'reassign'])
            ->whereUuid('delivery')->middleware('idempotency')->name('deliveries.reassign');
        Route::post('deliveries/{delivery}/handover/unlock', [AdminDeliveryController::class, 'unlockHandover'])
            ->whereUuid('delivery')->middleware('idempotency')->name('deliveries.handover.unlock');
        // The food arrived but the handover could not be confirmed (report R5).
        Route::post('deliveries/{delivery}/mark-delivered', [AdminDeliveryController::class, 'markDelivered'])
            ->whereUuid('delivery')->middleware('idempotency')->name('deliveries.mark-delivered');

        Route::get('dispatch/offers', [AdminDeliveryController::class, 'offers'])->name('dispatch.offers');

        Route::get('promotions', [AdminPromotionController::class, 'index'])->middleware('read-replica')->name('promotions.index');
        Route::post('promotions', [AdminPromotionController::class, 'store'])
            ->middleware('idempotency')->name('promotions.store');
        Route::get('promotions/preview', [AdminPromotionController::class, 'preview'])->name('promotions.preview');
        Route::patch('promotions/{promotion}', [AdminPromotionController::class, 'update'])
            ->whereUuid('promotion')->name('promotions.update');
        Route::post('promotions/{promotion}/state', [AdminPromotionController::class, 'changeState'])
            ->whereUuid('promotion')->middleware('idempotency')->name('promotions.state');

        Route::get('audit-logs', AdminAuditController::class)->middleware('read-replica')->name('audit-logs');

        // Partner apps, API keys and webhooks (tracker G-126).
        Route::get('partners', [AdminPartnerController::class, 'index'])->name('partners.index');
        Route::post('partners', [AdminPartnerController::class, 'store'])->middleware('idempotency')->name('partners.store');
        Route::patch('partners/{app}', [AdminPartnerController::class, 'update'])->whereUuid('app')->name('partners.update');
        Route::post('partners/{app}/keys', [AdminPartnerController::class, 'issueKey'])->whereUuid('app')->middleware('idempotency')->name('partners.keys.store');
        Route::post('partners/{app}/keys/{key}/rotate', [AdminPartnerController::class, 'rotateKey'])
            ->whereUuid('app')->whereUuid('key')->middleware('idempotency')->name('partners.keys.rotate');
        Route::post('partners/{app}/keys/{key}/revoke', [AdminPartnerController::class, 'revokeKey'])
            ->whereUuid('app')->whereUuid('key')->middleware('idempotency')->name('partners.keys.revoke');
        Route::post('partners/{app}/webhooks', [AdminPartnerController::class, 'addEndpoint'])->whereUuid('app')->middleware('idempotency')->name('partners.webhooks.store');
        Route::patch('partners/{app}/webhooks/{endpoint}', [AdminPartnerController::class, 'updateEndpoint'])
            ->whereUuid('app')->whereUuid('endpoint')->name('partners.webhooks.update');
        Route::post('partners/{app}/webhooks/{endpoint}/rotate-secret', [AdminPartnerController::class, 'rotateSecret'])
            ->whereUuid('app')->whereUuid('endpoint')->middleware('idempotency')->name('partners.webhooks.rotate-secret');
        Route::delete('partners/{app}/webhooks/{endpoint}', [AdminPartnerController::class, 'removeEndpoint'])
            ->whereUuid('app')->whereUuid('endpoint')->name('partners.webhooks.destroy');
        Route::get('partners/{app}/webhooks/{endpoint}/deliveries', [AdminPartnerController::class, 'deliveries'])
            ->whereUuid('app')->whereUuid('endpoint')->name('partners.webhooks.deliveries');
        Route::post('partner-webhook-deliveries/{delivery}/redeliver', [AdminPartnerController::class, 'redeliver'])
            ->whereUuid('delivery')->middleware('idempotency')->name('partners.deliveries.redeliver');

        // POS integrations (docs/integrations/pos-api.md).
        Route::get('integrations', [AdminIntegrationController::class, 'index'])->name('integrations.index');
        Route::post('integrations/connections', [AdminIntegrationController::class, 'store'])->middleware('idempotency')->name('integrations.connections.store');
        Route::post('integrations/sandbox-credentials', [AdminIntegrationController::class, 'sandboxCredentials'])->middleware('idempotency')->name('integrations.sandbox-credentials');
        Route::get('integrations/connections/{connection}', [AdminIntegrationController::class, 'show'])->whereUuid('connection')->name('integrations.connections.show');
        Route::post('integrations/connections/{connection}/enable', [AdminIntegrationController::class, 'enable'])->whereUuid('connection')->name('integrations.connections.enable');
        Route::post('integrations/connections/{connection}/disable', [AdminIntegrationController::class, 'disable'])->whereUuid('connection')->name('integrations.connections.disable');
        Route::delete('integrations/connections/{connection}', [AdminIntegrationController::class, 'destroy'])->whereUuid('connection')->name('integrations.connections.destroy');
        Route::put('integrations/connections/{connection}/webhook', [AdminIntegrationController::class, 'webhook'])->whereUuid('connection')->middleware('idempotency')->name('integrations.connections.webhook');
        Route::post('integrations/connections/{connection}/keys/{key}/revoke', [AdminIntegrationController::class, 'revokeKey'])->whereUuid('connection')->whereUuid('key')->name('integrations.connections.keys.revoke');
        Route::post('integrations/connections/{connection}/rotate-secret', [AdminIntegrationController::class, 'rotateSecret'])->whereUuid('connection')->middleware('idempotency')->name('integrations.connections.rotate-secret');
        Route::post('integrations/connections/{connection}/test', [AdminIntegrationController::class, 'test'])->whereUuid('connection')->middleware('idempotency')->name('integrations.connections.test');
        Route::post('integrations/connections/{connection}/simulate-order', [AdminIntegrationController::class, 'simulateOrder'])->whereUuid('connection')->middleware('idempotency')->name('integrations.connections.simulate');
        Route::post('integrations/connections/{connection}/deliveries/{delivery}/resend', [AdminIntegrationController::class, 'resend'])->whereUuid('connection')->whereUuid('delivery')->middleware('idempotency')->name('integrations.connections.resend');

        Route::get('features', [AdminFeatureController::class, 'index'])->name('features.index');
        Route::put('features/{feature}', [AdminFeatureController::class, 'update'])
            ->where('feature', '[a-z0-9-]+')->name('features.update');
        // One city's switch (tracker G-124).
        Route::put('features/{feature}/cities/{city}', [AdminFeatureController::class, 'updateCity'])
            ->where('feature', '[a-z0-9-]+')->whereUuid('city')->name('features.cities.update');

        /*
         * Demo affordances, registered only in local and testing.
         *
         * Not "registered everywhere and refusing in production": a 403 still
         * confirms the endpoint exists, and an endpoint that hands out
         * handover codes should not be discoverable at all on a deployment
         * that has no business having one. In production this route is absent
         * from the router, from `route:list`, and from the OpenAPI document.
         *
         * The controller repeats the environment check, so a future refactor
         * that moves this block cannot silently re-expose it.
         */
        if (app()->environment(['local', 'testing']) && config('demo.endpoints_enabled')) {
            Route::get('demo/handover-code/{delivery}', [AdminDemoController::class, 'handoverCode'])
                ->whereUuid('delivery')->name('demo.handover-code');

            /*
             * Run dispatch for an order, for a harness with no terminal.
             *
             * `php artisan demo:dispatch` is the same thing for a human. The
             * acceptance pass drives the journey from inside the app on a
             * simulator, which cannot start a process - so without this the
             * step between "ready" and "a driver has an offer" could not be
             * exercised against real dispatch at all.
             */
            Route::post('demo/dispatch/{order}', [AdminDemoController::class, 'dispatchOrder'])
                ->whereUuid('order')->name('demo.dispatch');
        }
    });
});

// Catalogue, growth, money and support (audit G-111, G-117, G-110, G-123, G-127, G-129).
require __DIR__.'/api_catalogue_growth.php';

// Who may use the admin console, by network address (docs/ops/admin-vpn.md).
require __DIR__.'/api_admin_network.php';

// "Show number": customers' and drivers' full phone numbers, audited.
require __DIR__.'/api_admin_contacts.php';

// In-app calls between customer and driver (docs/ops/in-app-calls.md).
require __DIR__.'/api_calls.php';

// The zone drawing tool (enterprise gaps A4).
require __DIR__.'/api_zones.php';

// Remote settings for the apps and the public status page (enterprise gaps A8).
require __DIR__.'/api_client_config.php';
// Restaurant KYC, contract and payout account (close-out A5).
require __DIR__.'/api_restaurant_kyc.php';

// Privacy choices: consents for marketing, analytics, location (close-out A6).
require __DIR__.'/api_privacy.php';
// After ordering: chat between customer and driver (docs/ops/order-chat.md),
// photos on a problem report and the automatic resolution rules.
require __DIR__.'/api_after_ordering.php';
// The restaurant portal's offers, reviews, bulk menu and report downloads.
require __DIR__.'/api_restaurant_portal.php';
// Restaurant cover photos and promoted banners (owner request, like HungerStation).
require __DIR__.'/api_covers_ads.php';
// Marketing, live operations map, support chat, vouchers, finance overview (close-out).
require __DIR__.'/api_admin_advanced.php';

// Trust and safety v2 (enterprise gaps B4).
require __DIR__.'/api_trust_safety.php';
// Driver cash limit, demand map and the driver's own figures (enterprise gaps B2).
require __DIR__.'/api_driver_ops.php';
// Administrator roles and cities: the console's Team page (tracker B1).
require __DIR__.'/api_admin_team.php';
// Console tools from the staging test report: emails sent, resend invitation.
require __DIR__.'/api_admin_tools.php';

// TastyLife Plus, the points rules and meal deals (docs/ops/tastylife-plus.md).
require __DIR__.'/api_plus.php';
// The customer wallet: balance, top-ups, cards, transfers (docs/ops/wallet.md).
require __DIR__.'/api_wallet.php';
// Fleet partners: the fleet portal and the console's fleet pages (docs/fleet/README.md).
require __DIR__.'/api_fleet.php';
