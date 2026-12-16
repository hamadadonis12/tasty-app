<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/**
 * The stable error vocabulary.
 *
 * Frontends branch on these strings and never on the message. Renaming one is
 * a breaking API change; adding one is not. Messages here are end-user safe -
 * exception text, SQL and provider payloads never reach a client.
 */
enum ErrorCode: string
{
    case Unauthenticated = 'UNAUTHENTICATED';
    case SessionExpired = 'SESSION_EXPIRED';
    case AccountSuspended = 'ACCOUNT_SUSPENDED';
    // The customer deleted this account: support can no longer act on it
    // (PR #60 review, NF-166).
    case AccountDeleted = 'ACCOUNT_DELETED';
    case Forbidden = 'FORBIDDEN';
    case KycNotApproved = 'KYC_NOT_APPROVED';
    case TwoFactorRequired = 'TWO_FACTOR_REQUIRED';
    // The admin console from an address that is not allowed (docs/ops/admin-vpn.md).
    case AdminNetworkNotAllowed = 'ADMIN_NETWORK_NOT_ALLOWED';
    // Trust and safety (enterprise gaps B4): a code sent to the customer's
    // phone is needed first; or this phone or number is blocked.
    case StepUpRequired = 'STEP_UP_REQUIRED';
    case RiskBlocked = 'RISK_BLOCKED';
    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case ValidationFailed = 'VALIDATION_FAILED';
    case IdempotencyKeyReused = 'IDEMPOTENCY_KEY_REUSED';
    case RequestInProgress = 'REQUEST_IN_PROGRESS';
    case OfferExpired = 'OFFER_EXPIRED';
    case OfferTakenByAnotherDriver = 'OFFER_TAKEN_BY_ANOTHER_DRIVER';
    case OfferNoLongerEligible = 'OFFER_NO_LONGER_ELIGIBLE';
    case InvalidStageTransition = 'INVALID_STAGE_TRANSITION';
    case DriverHasActiveDelivery = 'DRIVER_HAS_ACTIVE_DELIVERY';
    case LocationStale = 'LOCATION_STALE';
    case HandoverCodeInvalid = 'HANDOVER_CODE_INVALID';
    case HandoverLocked = 'HANDOVER_LOCKED';
    case BranchNotAccessible = 'BRANCH_NOT_ACCESSIBLE';

    // --- Ordering ----------------------------------------------------------
    case OutsideDeliveryArea = 'OUTSIDE_DELIVERY_AREA';
    case BranchClosed = 'BRANCH_CLOSED';
    case ItemUnavailable = 'ITEM_UNAVAILABLE';
    case ModifierSelectionInvalid = 'MODIFIER_SELECTION_INVALID';
    case PriceChanged = 'PRICE_CHANGED';
    case StockChanged = 'STOCK_CHANGED';
    case InsufficientLoyaltyPoints = 'INSUFFICIENT_LOYALTY_POINTS';
    case OrderAlreadyActive = 'ORDER_ALREADY_ACTIVE';
    // A locked price ran out or was used (audit G-119).
    case QuoteExpired = 'QUOTE_EXPIRED';
    // The restaurant changed a price or option after the customer was quoted.
    case MenuChanged = 'MENU_CHANGED';
    case PaymentAlreadyMade = 'PAYMENT_ALREADY_MADE';
    case PaymentNotPossible = 'PAYMENT_NOT_POSSIBLE';
    // The way to pay chosen at checkout cannot be used now (tracker CA-14).
    case PaymentMethodUnavailable = 'PAYMENT_METHOD_UNAVAILABLE';
    case RestaurantSuspended = 'RESTAURANT_SUSPENDED';
    case DispatchH3Unavailable = 'DISPATCH_H3_UNAVAILABLE';
    case ProviderNotConfigured = 'PROVIDER_NOT_CONFIGURED';
    case RateLimited = 'RATE_LIMITED';

    // Money, growth and support (audit G-122, G-127, G-111, G-123).
    case CurrencyMismatch = 'CURRENCY_MISMATCH';
    case ExchangeRateMissing = 'EXCHANGE_RATE_MISSING';
    // Orders are taken in francs only until currency rules exist (RM-22).
    case CurrencyNotAccepted = 'CURRENCY_NOT_ACCEPTED';
    case DiscountCodeInvalid = 'DISCOUNT_CODE_INVALID';
    case ReferralNotAllowed = 'REFERRAL_NOT_ALLOWED';
    case RatingNotAllowed = 'RATING_NOT_ALLOWED';
    case DisputeNotAllowed = 'DISPUTE_NOT_ALLOWED';
    case StatementAlreadyPaid = 'STATEMENT_ALREADY_PAID';
    // A refund marked as paid back by hand while still owed and idle (NF-151).
    case RefundNotSettleable = 'REFUND_NOT_SETTLEABLE';
    // Orders for later (G-124), tips (#54), proof of delivery (#41).
    case SlotUnavailable = 'SLOT_UNAVAILABLE';
    case TipNotAllowed = 'TIP_NOT_ALLOWED';
    case ProofPhotoRequired = 'PROOF_PHOTO_REQUIRED';
    // In-app calls (docs/ops/in-app-calls.md): details.reason says why.
    case CallNotAllowed = 'CALL_NOT_ALLOWED';
    // Chat between customer and driver (docs/ops/order-chat.md): details.reason says why.
    case ChatNotAllowed = 'CHAT_NOT_ALLOWED';
    // The customer wallet (docs/ops/wallet.md): switched off, not enough
    // money, or over a limit (details.limit says which).
    case WalletUnavailable = 'WALLET_UNAVAILABLE';
    case WalletInsufficientFunds = 'WALLET_INSUFFICIENT_FUNDS';
    case WalletLimitReached = 'WALLET_LIMIT_REACHED';

    // --- Transport-level refusals that used to surface as 500 ---------------
    case CsrfTokenMismatch = 'CSRF_TOKEN_MISMATCH';
    case PayloadTooLarge = 'PAYLOAD_TOO_LARGE';
    case Maintenance = 'MAINTENANCE';

    case ServerError = 'SERVER_ERROR';

    public function httpStatus(): int
    {
        return match ($this) {
            self::Unauthenticated, self::SessionExpired, self::AccountSuspended => 401,
            self::Forbidden, self::KycNotApproved, self::TwoFactorRequired, self::BranchNotAccessible, self::AdminNetworkNotAllowed,
            self::StepUpRequired, self::RiskBlocked => 403,
            self::NotFound => 404,
            self::MethodNotAllowed => 405,
            self::ValidationFailed,
            self::HandoverCodeInvalid,
            self::InsufficientLoyaltyPoints,
            self::ModifierSelectionInvalid,
            self::DiscountCodeInvalid,
            self::ReferralNotAllowed => 422,
            self::IdempotencyKeyReused,
            self::RequestInProgress,
            self::OfferExpired,
            self::OfferTakenByAnotherDriver,
            self::OfferNoLongerEligible,
            self::InvalidStageTransition,
            self::DriverHasActiveDelivery,
            self::LocationStale,
            self::RestaurantSuspended,
            self::OutsideDeliveryArea,
            self::BranchClosed,
            self::ItemUnavailable,
            self::PriceChanged,
            self::StockChanged,
            self::OrderAlreadyActive,
            self::QuoteExpired,
            self::MenuChanged,
            self::PaymentAlreadyMade,
            self::PaymentNotPossible,
            self::PaymentMethodUnavailable,
            self::CurrencyMismatch,
            self::CurrencyNotAccepted,
            self::ExchangeRateMissing,
            self::RatingNotAllowed,
            self::DisputeNotAllowed,
            self::StatementAlreadyPaid,
            self::RefundNotSettleable,
            self::SlotUnavailable,
            self::TipNotAllowed,
            self::ProofPhotoRequired,
            self::CallNotAllowed,
            self::ChatNotAllowed,
            self::WalletUnavailable,
            self::WalletInsufficientFunds,
            self::WalletLimitReached,
            self::AccountDeleted => 409,
            self::HandoverLocked => 423,
            self::RateLimited => 429,
            self::CsrfTokenMismatch => 419,
            self::PayloadTooLarge => 413,
            self::Maintenance => 503,
            self::DispatchH3Unavailable, self::ProviderNotConfigured => 503,
            self::ServerError => 500,
        };
    }

    /**
     * The default user-facing sentence. Written for the person reading it - a
     * driver in traffic, an owner mid-service - not for a developer.
     */
    public function message(): string
    {
        return match ($this) {
            self::Unauthenticated => __('Please sign in to continue.'),
            self::SessionExpired => __('Your session has ended. Please sign in again.'),
            self::AccountSuspended => __('This account has been suspended. Contact TastyLife support.'),
            self::AccountDeleted => __('This account was deleted by its owner. It cannot be reinstated or changed, and nothing can be given to it.'),
            self::Forbidden => __('You do not have access to this.'),
            self::KycNotApproved => __('Your account is still being verified.'),
            self::TwoFactorRequired => __('Turn on two-factor sign-in to use the admin console.'),
            self::AdminNetworkNotAllowed => __('The admin console cannot be used from this network address.'),
            self::StepUpRequired => __('For your safety, confirm it is you with the code we send to your phone.'),
            self::RiskBlocked => __('We cannot accept this from this phone right now. Contact TastyLife support.'),
            self::NotFound => __('We could not find that.'),
            self::MethodNotAllowed => __('That action is not available here.'),
            self::ValidationFailed => __('Please check the highlighted fields.'),
            self::IdempotencyKeyReused => __('This request was already sent with different details.'),
            self::RequestInProgress => __('This request is still being processed. Try again in a moment.'),
            self::OfferExpired => __('This offer has expired.'),
            self::OfferTakenByAnotherDriver => __('Another driver took this order.'),
            self::OfferNoLongerEligible => __('This order is no longer available to you.'),
            self::InvalidStageTransition => __('That step is not available yet.'),
            self::DriverHasActiveDelivery => __('Finish your current delivery first.'),
            self::LocationStale => __('We cannot see your location. Check your GPS and try again.'),
            self::HandoverCodeInvalid => __('That code is not correct.'),
            self::HandoverLocked => __('Too many incorrect codes. Contact support to continue.'),
            self::BranchNotAccessible => __('You do not have access to this branch.'),
            self::OutsideDeliveryArea => __('This restaurant does not deliver to that address.'),
            self::BranchClosed => __('This restaurant is closed right now.'),
            self::ItemUnavailable => __('Something in your order is no longer available.'),
            self::ModifierSelectionInvalid => __('Please check the options chosen for your items.'),
            self::PriceChanged => __('Prices have changed since you added these items.'),
            self::StockChanged => __('Orders have changed this stock since you looked. Check the new number and save again.'),
            self::InsufficientLoyaltyPoints => __('You do not have enough points for that.'),
            self::OrderAlreadyActive => __('You already have an order on the way.'),
            self::QuoteExpired => __('This price has expired. Check the new total before confirming.'),
            self::MenuChanged => __('The restaurant changed its menu since you were shown this price. Check the new total before confirming.'),
            self::PaymentAlreadyMade => __('This order has already been paid.'),
            self::PaymentNotPossible => __('This order can no longer be paid for.'),
            self::PaymentMethodUnavailable => __('This way to pay is not available right now. Choose another.'),
            self::RestaurantSuspended => __('This restaurant is suspended.'),
            self::DispatchH3Unavailable => __('Dispatch is temporarily unavailable.'),
            self::ProviderNotConfigured => __('This service is not available right now.'),
            self::RateLimited => __('Too many attempts. Please wait and try again.'),
            self::CurrencyMismatch => __('Amounts in different currencies cannot be added together.'),
            self::ExchangeRateMissing => __('No exchange rate has been entered for these currencies.'),
            self::CurrencyNotAccepted => __('TastyLife takes orders in Congolese francs only for now.'),
            self::DiscountCodeInvalid => __('That discount code cannot be used on this order.'),
            self::ReferralNotAllowed => __('That referral code cannot be used on this account.'),
            self::RatingNotAllowed => __('This order cannot be rated.'),
            self::DisputeNotAllowed => __('A dispute cannot be opened on this order.'),
            self::StatementAlreadyPaid => __('This statement has already been marked as paid.'),
            self::RefundNotSettleable => __('This refund is being made or is already settled. Wait for it, or check the payment.'),
            self::SlotUnavailable => __('That time is not available. Choose another time.'),
            self::TipNotAllowed => __('A tip cannot be added to this order.'),
            self::ProofPhotoRequired => __('Take a photo of the delivery before finishing it.'),
            self::CallNotAllowed => __('This call cannot be made right now.'),
            self::ChatNotAllowed => __('Messages cannot be sent right now.'),
            self::WalletUnavailable => __('The wallet is not available right now.'),
            self::WalletInsufficientFunds => __('There is not enough money in your wallet.'),
            self::WalletLimitReached => __('This goes over a wallet limit.'),
            self::CsrfTokenMismatch => __('This page has expired. Reload it and try again.'),
            self::PayloadTooLarge => __('That file is too large.'),
            self::Maintenance => __('TastyLife is being updated. Please try again in a few minutes.'),
            self::ServerError => __('Something went wrong. Please try again.'),
        };
    }
}
