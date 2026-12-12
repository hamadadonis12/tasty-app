<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

/**
 * What Google or Apple said about one phone and app: passed or not, by which
 * check, and why not (short codes such as "device_integrity",
 * "nonce_mismatch", for the risk page and the logs).
 */
final class IntegrityVerdict
{
    /** @param  list<string>  $reasons */
    public function __construct(
        public readonly bool $passed,
        public readonly string $method,
        public readonly array $reasons = [],
    ) {}

    public static function pass(string $method): self
    {
        return new self(true, $method);
    }

    public static function fail(string $method, string ...$reasons): self
    {
        return new self(false, $method, array_values($reasons));
    }
}
