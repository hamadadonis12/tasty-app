<?php

declare(strict_types=1);

namespace App\Domain\Dispatch\Exceptions;

use RuntimeException;

/**
 * The H3 library is unreachable, so dispatch cannot run.
 *
 * Surfaces as DISPATCH_H3_UNAVAILABLE (503). Deliberately fatal: the only
 * available approximation is matching drivers within a circular radius, and a
 * radius search presented as hexagonal dispatch would make the admin portal's
 * explanations untrue.
 *
 * The reason is carried separately from the message because the three causes
 * have completely different remedies, and "H3 is unavailable" sends whoever is
 * on call looking in the wrong place.
 */
final class H3NotConfiguredException extends RuntimeException
{
    public const EXTENSION_MISSING = 'extension_missing';

    public const FFI_RESTRICTED = 'ffi_restricted';

    public const LIBRARY_UNAVAILABLE = 'library_unavailable';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function extensionMissing(): self
    {
        return new self(
            self::EXTENSION_MISSING,
            'The PHP FFI extension is not loaded. Install it and add extension=ffi to php.ini.'
        );
    }

    /**
     * The one that bites in production.
     *
     * ffi.enable defaults to "preload" in most builds, which permits FFI under
     * the CLI SAPI but blocks it under every web SAPI. The effect is that the
     * whole test suite passes on the command line while the running API
     * answers 503 to every dispatch request - so it is worth naming the SAPI
     * in the message.
     */
    public static function ffiRestricted(): self
    {
        return new self(
            self::FFI_RESTRICTED,
            sprintf(
                'FFI is restricted by ffi.enable="%s" under the %s SAPI. '
                .'Set ffi.enable=1, or preload the H3 bindings with opcache.preload.',
                (string) ini_get('ffi.enable'),
                PHP_SAPI,
            )
        );
    }

    public static function libraryUnavailable(?string $detail = null): self
    {
        return new self(
            self::LIBRARY_UNAVAILABLE,
            'The H3 native library could not be loaded. Install it (brew install h3, or '
            .'libh3 in the container image) and set H3_LIBRARY_PATH if it is not on the default search path.'
            .($detail === null ? '' : ' Underlying error: '.$detail)
        );
    }

    /** Kept for call sites that only need to refuse. */
    public static function make(): self
    {
        return self::libraryUnavailable();
    }
}
