<?php

declare(strict_types=1);

namespace App\Domain\Shared\Exceptions;

use App\Domain\Shared\ErrorCode;
use RuntimeException;

/**
 * A rule the domain refused to break.
 *
 * Carries an ErrorCode so the HTTP layer needs no knowledge of the domain to
 * render it, and optional details for the frontend to act on - the stages a
 * transition would have allowed, the handover attempts remaining.
 *
 * Named errorCode rather than code because Exception already owns $code as a
 * non-readonly integer.
 */
final class DomainException extends RuntimeException
{
    public function __construct(
        public readonly ErrorCode $errorCode,
        public readonly array $details = [],
        ?string $message = null,
    ) {
        parent::__construct($message ?? $errorCode->message());
    }

    public static function of(ErrorCode $errorCode, array $details = [], ?string $message = null): static
    {
        return new self($errorCode, $details, $message);
    }
}
