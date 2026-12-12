<?php

declare(strict_types=1);

namespace App\Domain\Promotions;

/**
 * Where an offer stands with administrators, when they ask to approve
 * offers before customers see them.
 */
enum OfferReview: string
{
    case Approved = 'approved';
    case Pending = 'pending';
    case Rejected = 'rejected';
}
