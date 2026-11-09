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
    case Forbidden = 'FORBIDDEN';
    case KycNotApproved = 'KYC_NOT_APPROVED';
    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case ValidationFailed = 'VALIDATION_FAILED';
    case IdempotencyKeyReused = 'IDEMPOTENCY_KEY_REUSED';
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
    case InsufficientLoyaltyPoints = 'INSUFFICIENT_LOYALTY_POINTS';
    case OrderAlreadyActive = 'ORDER_ALREADY_ACTIVE';
    case RestaurantSuspended = 'RESTAURANT_SUSPENDED';
    case DispatchH3Unavailable = 'DISPATCH_H3_UNAVAILABLE';
    case ProviderNotConfigured = 'PROVIDER_NOT_CONFIGURED';
    case RateLimited = 'RATE_LIMITED';

    // --- Transport-level refusals that used to surface as 500 ---------------
    case CsrfTokenMismatch = 'CSRF_TOKEN_MISMATCH';
    case PayloadTooLarge = 'PAYLOAD_TOO_LARGE';
    case Maintenance = 'MAINTENANCE';

    case ServerError = 'SERVER_ERROR';

    public function httpStatus(): int
    {
        return match ($this) {
            self::Unauthenticated, self::SessionExpired, self::AccountSuspended => 401,
            self::Forbidden, self::KycNotApproved, self::BranchNotAccessible => 403,
            self::NotFound => 404,
            self::MethodNotAllowed => 405,
            self::ValidationFailed,
            self::HandoverCodeInvalid,
            self::InsufficientLoyaltyPoints,
            self::ModifierSelectionInvalid => 422,
            self::IdempotencyKeyReused,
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
            self::OrderAlreadyActive => 409,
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
            self::Unauthenticated => 'Please sign in to continue.',
            self::SessionExpired => 'Your session has ended. Please sign in again.',
            self::AccountSuspended => 'This account has been suspended. Contact TastyLife support.',
            self::Forbidden => 'You do not have access to this.',
            self::KycNotApproved => 'Your account is still being verified.',
            self::NotFound => 'We could not find that.',
            self::MethodNotAllowed => 'That action is not available here.',
            self::ValidationFailed => 'Please check the highlighted fields.',
            self::IdempotencyKeyReused => 'This request was already sent with different details.',
            self::OfferExpired => 'This offer has expired.',
            self::OfferTakenByAnotherDriver => 'Another driver took this order.',
            self::OfferNoLongerEligible => 'This order is no longer available to you.',
            self::InvalidStageTransition => 'That step is not available yet.',
            self::DriverHasActiveDelivery => 'Finish your current delivery first.',
            self::LocationStale => 'We cannot see your location. Check your GPS and try again.',
            self::HandoverCodeInvalid => 'That code is not correct.',
            self::HandoverLocked => 'Too many incorrect codes. Contact support to continue.',
            self::BranchNotAccessible => 'You do not have access to this branch.',
            self::OutsideDeliveryArea => 'This restaurant does not deliver to that address.',
            self::BranchClosed => 'This restaurant is closed right now.',
            self::ItemUnavailable => 'Something in your order is no longer available.',
            self::ModifierSelectionInvalid => 'Please check the options chosen for your items.',
            self::PriceChanged => 'Prices have changed since you added these items.',
            self::InsufficientLoyaltyPoints => 'You do not have enough points for that.',
            self::OrderAlreadyActive => 'You already have an order on the way.',
            self::RestaurantSuspended => 'This restaurant is suspended.',
            self::DispatchH3Unavailable => 'Dispatch is temporarily unavailable.',
            self::ProviderNotConfigured => 'This service is not available right now.',
            self::RateLimited => 'Too many attempts. Please wait and try again.',
            self::CsrfTokenMismatch => 'This page has expired. Reload it and try again.',
            self::PayloadTooLarge => 'That file is too large.',
            self::Maintenance => 'TastyLife is being updated. Please try again in a few minutes.',
            self::ServerError => 'Something went wrong. Please try again.',
        };
    }
}
