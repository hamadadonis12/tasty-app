<?php

declare(strict_types=1);

use App\Http\Api\V1\Admin\AnalyticsController as AdminAnalyticsController;
use App\Http\Api\V1\Admin\BroadcastController as AdminBroadcastController;
use App\Http\Api\V1\Admin\CatalogueController as AdminCatalogueController;
use App\Http\Api\V1\Admin\CityController as AdminCityController;
use App\Http\Api\V1\Admin\CustomerController as AdminCustomerController;
use App\Http\Api\V1\Admin\CustomerGoodwillController as AdminCustomerGoodwillController;
use App\Http\Api\V1\Admin\CustomersBoardController;
use App\Http\Api\V1\Admin\DisputeController as AdminDisputeController;
use App\Http\Api\V1\Admin\ExportController as AdminExportController;
use App\Http\Api\V1\Admin\FinanceController as AdminFinanceController;
use App\Http\Api\V1\Admin\GrowthController as AdminGrowthController;
use App\Http\Api\V1\Admin\SupportController as AdminSupportController;
use App\Http\Api\V1\Customer\CatalogueController as CustomerCatalogueController;
use App\Http\Api\V1\Customer\DietaryPreferenceController as CustomerDietaryPreferenceController;
use App\Http\Api\V1\Customer\DiscountCodeController as CustomerDiscountCodeController;
use App\Http\Api\V1\Customer\EngagementController as CustomerEngagementController;
use App\Http\Api\V1\Owner\FinanceController as OwnerFinanceController;
use App\Http\Api\V1\Owner\MenuDetailsController as OwnerMenuDetailsController;
use App\Http\Api\V1\Owner\ProfileController as OwnerProfileController;
use Illuminate\Support\Facades\Route;

/*
 * Catalogue, growth, money and support (audit G-111, G-117, G-122, G-125,
 * G-110, G-123, G-127, G-129, G-82). Kept in their own file, loaded from api.php,
 * so the shared route file changes by one line.
 */

// Public reference data, open to guests like the rest of browsing.
Route::prefix('customer')->name('customer.')->middleware('throttle:discovery')->group(function (): void {
    Route::get('cities', [CustomerCatalogueController::class, 'cities'])->name('cities');
    Route::get('catalogue/filters', [CustomerCatalogueController::class, 'filters'])->name('catalogue.filters');
    Route::get('help/articles', [CustomerCatalogueController::class, 'helpArticles'])->name('help.articles');
});

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::prefix('customer')->name('customer.')->group(function (): void {
        Route::get('orders/{order}/rating', [CustomerEngagementController::class, 'showRating'])
            ->whereUuid('order')->name('orders.rating.show');
        Route::post('orders/{order}/rating', [CustomerEngagementController::class, 'rate'])
            ->whereUuid('order')->middleware('throttle:account-actions')->name('orders.rating.store');
        // The rating screen was shown once on its own (package "After ordering").
        Route::post('orders/{order}/rating/seen', [CustomerEngagementController::class, 'ratingPromptSeen'])
            ->whereUuid('order')->middleware('throttle:account-actions')->name('orders.rating.seen');
        Route::post('orders/{order}/help', [CustomerEngagementController::class, 'help'])
            ->whereUuid('order')->middleware(['throttle:account-actions', 'idempotency'])->name('orders.help');
        // Dietary preferences and allergies, kept with the account (TL-005).
        Route::get('dietary-preferences', [CustomerDietaryPreferenceController::class, 'show'])->name('dietary-preferences.show');
        Route::put('dietary-preferences', [CustomerDietaryPreferenceController::class, 'update'])
            ->middleware('throttle:account-actions')->name('dietary-preferences.update');
        // Contact us, and the customer's requests with support's replies (TL-011).
        Route::get('support/cases', [CustomerEngagementController::class, 'supportCases'])->name('support.cases.index');
        Route::post('support/cases', [CustomerEngagementController::class, 'openSupportCase'])
            ->middleware(['throttle:account-actions', 'idempotency'])->name('support.cases.store');
        Route::get('support/cases/{case}', [CustomerEngagementController::class, 'supportCase'])->whereUuid('case')->name('support.cases.show');
        Route::post('support/cases/{case}/messages', [CustomerEngagementController::class, 'addSupportMessage'])
            ->whereUuid('case')->middleware(['throttle:account-actions', 'idempotency'])->name('support.cases.messages.store');
        Route::get('dispute-reasons', [CustomerEngagementController::class, 'disputeReasons'])->name('dispute-reasons');
        Route::post('orders/{order}/disputes', [CustomerEngagementController::class, 'openDispute'])
            ->whereUuid('order')->middleware(['throttle:account-actions', 'idempotency'])->name('orders.disputes.store');
        Route::get('disputes', [CustomerEngagementController::class, 'disputes'])->name('disputes.index');
        // A photo on the customer's own open report (plan S2), one per request.
        Route::post('disputes/{dispute}/photos', [CustomerEngagementController::class, 'addDisputePhoto'])
            ->whereUuid('dispute')->middleware(['throttle:account-actions', 'idempotency'])->name('disputes.photos.store');
        Route::get('disputes/{dispute}', [CustomerEngagementController::class, 'showDispute'])->whereUuid('dispute')->name('disputes.show');
        Route::get('referral', [CustomerEngagementController::class, 'referral'])->name('referral.show');
        // Ten tries a minute: guessing other people's codes is not a strategy.
        Route::post('referral', [CustomerEngagementController::class, 'applyReferral'])
            ->middleware('throttle:account-actions')->name('referral.apply');
        // "My codes": the discount codes this customer can use now (plan A2).
        Route::get('discount-codes', [CustomerDiscountCodeController::class, 'index'])->name('discount-codes.index');
    });

    Route::prefix('owner')->name('owner.')->group(function (): void {
        $scope = '[0-9a-fA-F-]{36}|all';

        Route::get('restaurants/{restaurant}/profile', [OwnerProfileController::class, 'show'])->whereUuid('restaurant')->name('profile.show');
        Route::put('restaurants/{restaurant}/profile', [OwnerProfileController::class, 'update'])->whereUuid('restaurant')->name('profile.update');
        Route::put('restaurants/{restaurant}/status-look', [OwnerProfileController::class, 'setStatusLook'])->whereUuid('restaurant')->name('profile.status-look');
        Route::put('branches/{branch}/district', [OwnerProfileController::class, 'setDistrict'])->where('branch', $scope)->name('branches.district');
        Route::get('restaurants/{restaurant}/ratings', [OwnerProfileController::class, 'ratings'])->whereUuid('restaurant')->name('ratings.index');

        Route::put('branches/{branch}/menu/categories/{category}/serving-times', [OwnerMenuDetailsController::class, 'categoryWindows'])
            ->where('branch', $scope)->whereUuid('category')->name('menu.categories.serving-times');
        Route::put('branches/{branch}/menu/items/{item}/serving-times', [OwnerMenuDetailsController::class, 'itemWindows'])
            ->where('branch', $scope)->whereUuid('item')->name('menu.items.serving-times');
        Route::post('branches/{branch}/menu/items/{item}/photos', [OwnerMenuDetailsController::class, 'addPhoto'])
            ->where('branch', $scope)->whereUuid('item')->name('menu.items.photos.store');
        Route::delete('branches/{branch}/menu/photos/{photo}', [OwnerMenuDetailsController::class, 'deletePhoto'])
            ->where('branch', $scope)->whereUuid('photo')->name('menu.photos.destroy');
        Route::get('branches/{branch}/menu/combos', [OwnerMenuDetailsController::class, 'combos'])->whereUuid('branch')->name('menu.combos.index');
        Route::post('branches/{branch}/menu/combos', [OwnerMenuDetailsController::class, 'storeCombo'])->where('branch', $scope)->name('menu.combos.store');
        Route::patch('branches/{branch}/menu/combos/{combo}', [OwnerMenuDetailsController::class, 'updateCombo'])
            ->where('branch', $scope)->whereUuid('combo')->name('menu.combos.update');
        Route::delete('branches/{branch}/menu/combos/{combo}', [OwnerMenuDetailsController::class, 'destroyCombo'])
            ->where('branch', $scope)->whereUuid('combo')->name('menu.combos.destroy');

        Route::get('restaurants/{restaurant}/statements', [OwnerFinanceController::class, 'statements'])->whereUuid('restaurant')->name('statements.index');
        Route::get('statements/{statement}', [OwnerFinanceController::class, 'statement'])->whereUuid('statement')->name('statements.show');
        Route::get('statements/{statement}/download', [OwnerFinanceController::class, 'download'])->whereUuid('statement')->name('statements.download');
        Route::get('restaurants/{restaurant}/commission', [OwnerFinanceController::class, 'commission'])->whereUuid('restaurant')->name('commission.show');
        Route::get('restaurants/{restaurant}/disputes', [OwnerFinanceController::class, 'disputes'])->whereUuid('restaurant')->name('disputes.index');
        Route::get('disputes/{dispute}', [OwnerFinanceController::class, 'dispute'])->whereUuid('dispute')->name('disputes.show');
        Route::post('orders/{order}/disputes', [OwnerFinanceController::class, 'openDispute'])
            ->whereUuid('order')->middleware('idempotency')->name('orders.disputes.store');
        Route::post('disputes/{dispute}/comments', [OwnerFinanceController::class, 'comment'])->whereUuid('dispute')->name('disputes.comment');
    });

    Route::prefix('admin')->name('admin.')->middleware(['admin-network', 'admin-two-factor'])->group(function (): void {
        Route::get('cities', [AdminCityController::class, 'index'])->name('cities.index');
        Route::post('cities', [AdminCityController::class, 'store'])->name('cities.store');
        Route::patch('cities/{city}', [AdminCityController::class, 'update'])->whereUuid('city')->name('cities.update');
        Route::post('cities/{city}/districts', [AdminCityController::class, 'storeDistrict'])->whereUuid('city')->name('districts.store');
        Route::patch('districts/{district}', [AdminCityController::class, 'updateDistrict'])->whereUuid('district')->name('districts.update');
        Route::put('{kind}/{id}/city', [AdminCityController::class, 'assign'])
            ->where('kind', 'restaurants|drivers|delivery-zones')->whereUuid('id')->name('city.assign');
        Route::get('exchange-rates', [AdminCityController::class, 'rates'])->name('exchange-rates.index');
        Route::post('exchange-rates', [AdminCityController::class, 'storeRate'])->middleware('idempotency')->name('exchange-rates.store');

        Route::get('catalogue/{list}', [AdminCatalogueController::class, 'index'])->where('list', 'cuisines|tags')->name('catalogue.index');
        Route::post('catalogue/{list}', [AdminCatalogueController::class, 'store'])->where('list', 'cuisines|tags')->name('catalogue.store');
        Route::patch('catalogue/{list}/{id}', [AdminCatalogueController::class, 'update'])->where('list', 'cuisines|tags')->whereUuid('id')->name('catalogue.update');
        Route::get('ratings', [AdminCatalogueController::class, 'ratings'])->name('ratings.index');
        Route::post('ratings/{rating}/moderation', [AdminCatalogueController::class, 'moderate'])->whereUuid('rating')->name('ratings.moderate');

        Route::get('restaurants/{restaurant}/commission', [AdminFinanceController::class, 'rules'])->whereUuid('restaurant')->name('commission.index');
        Route::post('restaurants/{restaurant}/commission', [AdminFinanceController::class, 'storeRule'])
            ->whereUuid('restaurant')->middleware('idempotency')->name('commission.store');
        Route::get('statements', [AdminFinanceController::class, 'statements'])->name('statements.index');
        Route::post('statements/generate', [AdminFinanceController::class, 'generate'])->middleware('idempotency')->name('statements.generate');
        Route::get('statements/{statement}', [AdminFinanceController::class, 'statement'])->whereUuid('statement')->name('statements.show');
        Route::get('statements/{statement}/download', [AdminFinanceController::class, 'download'])->whereUuid('statement')->name('statements.download');
        Route::post('statements/{statement}/paid', [AdminFinanceController::class, 'markPaid'])
            ->whereUuid('statement')->middleware('idempotency')->name('statements.paid');
        Route::get('adjustments', [AdminFinanceController::class, 'adjustments'])->name('adjustments.index');
        Route::post('adjustments', [AdminFinanceController::class, 'storeAdjustment'])->middleware('idempotency')->name('adjustments.store');
        // Payments owed back: late successes, refunds due or refused (review F11).
        Route::get('payments', [AdminFinanceController::class, 'payments'])->name('payments.index');
        // Paid back outside TastyLife, so no automatic refund pays it again (NF-151).
        Route::post('payments/{payment}/refunded-by-hand', [AdminFinanceController::class, 'refundedByHand'])
            ->whereUuid('payment')->middleware('idempotency')->name('payments.refunded-by-hand');
        // The cash a driver holds for TastyLife, and hand-ins (review F4).
        Route::get('drivers/{driver}/cash', [AdminFinanceController::class, 'driverCash'])->whereUuid('driver')->name('drivers.cash');
        Route::post('drivers/{driver}/cash/hand-ins', [AdminFinanceController::class, 'storeCashHandIn'])
            ->whereUuid('driver')->middleware('idempotency')->name('drivers.cash.hand-ins');
        Route::get('reconciliation', [AdminFinanceController::class, 'reconciliations'])->name('reconciliation.index');
        Route::post('reconciliation', [AdminFinanceController::class, 'runReconciliation'])->name('reconciliation.run');
        Route::get('reconciliation/{report}', [AdminFinanceController::class, 'reconciliation'])->whereUuid('report')->name('reconciliation.show');

        Route::get('disputes', [AdminDisputeController::class, 'index'])->name('disputes.index');
        Route::get('disputes/{dispute}', [AdminDisputeController::class, 'show'])->whereUuid('dispute')->name('disputes.show');
        // A customer's photo on a report (plan S2), for the console; each view is audited.
        Route::get('disputes/{dispute}/photos/{photo}', [AdminDisputeController::class, 'photo'])
            ->whereUuid(['dispute', 'photo'])->name('disputes.photos.show');
        Route::post('disputes/{dispute}/status', [AdminDisputeController::class, 'transition'])
            ->whereUuid('dispute')->middleware('idempotency')->name('disputes.status');
        Route::post('disputes/{dispute}/assignee', [AdminDisputeController::class, 'assign'])->whereUuid('dispute')->name('disputes.assign');
        Route::post('disputes/{dispute}/comments', [AdminDisputeController::class, 'comment'])->whereUuid('dispute')->name('disputes.comment');

        Route::get('discount-codes', [AdminGrowthController::class, 'codes'])->name('discount-codes.index');
        Route::post('discount-codes', [AdminGrowthController::class, 'storeCode'])->middleware('idempotency')->name('discount-codes.store');
        Route::patch('discount-codes/{code}', [AdminGrowthController::class, 'updateCode'])->whereUuid('code')->name('discount-codes.update');
        Route::get('loyalty-tiers', [AdminGrowthController::class, 'tiers'])->name('loyalty-tiers.index');
        Route::patch('loyalty-tiers/{tier}', [AdminGrowthController::class, 'updateTier'])->whereUuid('tier')->name('loyalty-tiers.update');
        Route::get('referrals', [AdminGrowthController::class, 'referrals'])->name('referrals.index');

        Route::get('support/cases', [AdminSupportController::class, 'cases'])->name('support.cases.index');
        Route::get('support/cases/{case}', [AdminSupportController::class, 'show'])->whereUuid('case')->name('support.cases.show');
        Route::post('support/cases/{case}/actions', [AdminSupportController::class, 'act'])->whereUuid('case')->name('support.cases.act');
        Route::get('support/teams', [AdminSupportController::class, 'teams'])->name('support.teams.index');
        Route::post('support/teams', [AdminSupportController::class, 'storeTeam'])->name('support.teams.store');
        Route::put('support/teams/{team}/members', [AdminSupportController::class, 'setMembers'])->whereUuid('team')->name('support.teams.members');
        Route::put('support/targets', [AdminSupportController::class, 'updateTargets'])->name('support.targets.update');
        // Customer lookup and goodwill points (tracker G-129).
        Route::get('customers', [AdminCustomerController::class, 'index'])->middleware('read-replica')->name('customers.index');
        Route::get('customers/board', CustomersBoardController::class)->middleware('read-replica')->name('customers.board');
        Route::get('customers/{customer}', [AdminCustomerController::class, 'show'])->whereUuid('customer')->name('customers.show');
        Route::get('customers/{customer}/loyalty', [AdminCustomerController::class, 'loyalty'])->whereUuid('customer')->name('customers.loyalty');
        Route::post('customers/{customer}/goodwill', [AdminCustomerGoodwillController::class, 'store'])
            ->whereUuid('customer')->middleware(['throttle:account-actions', 'idempotency:required'])->name('customers.goodwill');

        // Lists as spreadsheet files (G-129). Streamed; see the controller for the replica.
        Route::get('exports/{kind}', AdminExportController::class)
            ->where('kind', 'orders|deliveries|drivers|restaurants|customers')->middleware('throttle:exports')->name('exports.download');

        // Business figures for a period and a city (G-82, G-74).
        Route::get('analytics', AdminAnalyticsController::class)->middleware('read-replica')->name('analytics');

        // Messages to many customers or drivers (G-127, #51).
        Route::get('broadcasts', [AdminBroadcastController::class, 'index'])->name('broadcasts.index');
        Route::get('broadcasts/preview', [AdminBroadcastController::class, 'preview'])->name('broadcasts.preview');
        // A retried send without a key would send everyone the message twice (review M2).
        Route::post('broadcasts', [AdminBroadcastController::class, 'store'])
            ->middleware(['throttle:broadcasts', 'idempotency:required'])->name('broadcasts.store');
        Route::post('broadcasts/{broadcast}/resume', [AdminBroadcastController::class, 'resume'])
            ->whereUuid('broadcast')->middleware(['throttle:broadcasts', 'idempotency:required'])->name('broadcasts.resume');

        Route::get('help-articles', [AdminSupportController::class, 'articles'])->name('help-articles.index');
        Route::post('help-articles', [AdminSupportController::class, 'storeArticle'])->name('help-articles.store');
        Route::patch('help-articles/{article}', [AdminSupportController::class, 'updateArticle'])->whereUuid('article')->name('help-articles.update');
        Route::delete('help-articles/{article}', [AdminSupportController::class, 'destroyArticle'])->whereUuid('article')->name('help-articles.destroy');
    });
});
