<?php

declare(strict_types=1);

namespace App\Application\Ratings;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\OrderRating;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A restaurant answering its reviews in public, and reporting abusive ones
 * to administrators (restaurant portal, "Reviews").
 *
 * A reply is shown to every customer under the review, so it is checked
 * before it is saved: between 2 and 600 characters, and no phone number,
 * email address or web link - a reply is not the place to take a customer
 * off TastyLife or to publish anyone's contact details. One reply per
 * review; writing again replaces it.
 *
 * A report does not hide anything by itself: it puts the review in front of
 * an administrator (GET /admin/ratings?reported=1), who decides with the
 * moderation that already exists.
 */
final class ReviewReplies
{
    public const MAX_LENGTH = 600;

    public const MIN_LENGTH = 2;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Why a reply cannot be published, or null when it can.
     */
    public static function problem(string $text): ?string
    {
        $length = mb_strlen($text);

        if ($length < self::MIN_LENGTH) {
            return __('Write a reply of at least :min characters.', ['min' => self::MIN_LENGTH]);
        }
        if ($length > self::MAX_LENGTH) {
            return __('A reply can be at most :max characters.', ['max' => self::MAX_LENGTH]);
        }
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text) === 1) {
            return __('A public reply cannot contain an email address.');
        }
        // Eight or more digits, however they are spaced: a phone number.
        if (preg_match('/(?:\+?\d[\s.\-\/()]*){8,}/', $text) === 1) {
            return __('A public reply cannot contain a phone number.');
        }
        if (preg_match('~(https?://|www\.)\S+~i', $text) === 1) {
            return __('A public reply cannot contain a web link.');
        }

        return null;
    }

    public function reply(OrderRating $rating, string $text, User $author): OrderRating
    {
        $text = trim(preg_replace('/[ \t]+/', ' ', $text) ?? '');
        $problem = self::problem($text);

        if ($problem !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reply' => [$problem]]);
        }

        if ($rating->getAttribute('status') !== 'published') {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reply' => [__('This review has been hidden by TastyLife and cannot be answered.')]]);
        }

        return DB::transaction(function () use ($rating, $text, $author): OrderRating {
            $before = $rating->getAttribute('reply');
            $rating->forceFill(['reply' => $text, 'replied_at' => now(), 'replied_by' => $author->id])->save();
            $this->audit->record('rating.replied', $rating, $author, null, ['reply' => $before], ['reply' => $text]);

            return $rating;
        });
    }

    public function removeReply(OrderRating $rating, User $author): OrderRating
    {
        return DB::transaction(function () use ($rating, $author): OrderRating {
            $before = $rating->getAttribute('reply');
            $rating->forceFill(['reply' => null, 'replied_at' => null, 'replied_by' => null])->save();
            $this->audit->record('rating.reply_removed', $rating, $author, null, ['reply' => $before], null);

            return $rating;
        });
    }

    public function report(OrderRating $rating, string $reason, ?string $note, User $reporter): OrderRating
    {
        if (! in_array($reason, OrderRatings::MODERATION_CODES, true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reason' => [__('Choose a reason.')]]);
        }

        if ($rating->getAttribute('reported_at') !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reason' => [__('This review has already been reported. TastyLife will look at it.')]]);
        }

        return DB::transaction(function () use ($rating, $reason, $note, $reporter): OrderRating {
            $rating->forceFill([
                'reported_at' => now(),
                'reported_by' => $reporter->id,
                'report_reason' => $reason,
                'report_note' => $note === null ? null : mb_substr(trim($note), 0, 500),
            ])->save();
            $this->audit->record('rating.reported', $rating, $reporter, $reason);

            return $rating;
        });
    }
}
