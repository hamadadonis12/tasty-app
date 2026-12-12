<?php

declare(strict_types=1);

namespace App\Application\Risk\Integrity;

use InvalidArgumentException;

/**
 * Reads CBOR (RFC 8949), the binary format Apple's App Attest answers come
 * in. Only what those answers use: whole numbers, byte and text strings,
 * arrays and maps, true/false/null. Byte strings come back as PHP strings.
 * Anything else, or data that runs short, is refused rather than guessed.
 */
final class Cbor
{
    private int $at = 0;

    private function __construct(private readonly string $bytes) {}

    public static function decode(string $bytes): mixed
    {
        $reader = new self($bytes);
        $value = $reader->item(0);

        if ($reader->at !== strlen($bytes)) {
            throw new InvalidArgumentException('CBOR: bytes left over.');
        }

        return $value;
    }

    private function item(int $depth): mixed
    {
        if ($depth > 16) {
            throw new InvalidArgumentException('CBOR: nested too deep.');
        }

        $initial = ord($this->take(1));
        $major = $initial >> 5;
        $info = $initial & 0x1F;

        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22, 23 => null,
                default => throw new InvalidArgumentException('CBOR: unsupported simple value.'),
            };
        }

        $length = $this->length($info);

        return match ($major) {
            0 => $length,
            1 => -1 - $length,
            2 => $this->take($length),
            3 => $this->take($length),
            4 => $this->array($length, $depth),
            5 => $this->map($length, $depth),
            default => throw new InvalidArgumentException('CBOR: unsupported type.'),
        };
    }

    private function length(int $info): int
    {
        if ($info < 24) {
            return $info;
        }

        $size = match ($info) {
            24 => 1,
            25 => 2,
            26 => 4,
            27 => 8,
            default => throw new InvalidArgumentException('CBOR: indefinite lengths are not supported.'),
        };

        $value = 0;
        foreach (str_split($this->take($size)) as $byte) {
            $value = ($value << 8) | ord($byte);
        }

        if ($value < 0 || $value > PHP_INT_MAX) {
            throw new InvalidArgumentException('CBOR: length too large.');
        }

        return $value;
    }

    /** @return list<mixed> */
    private function array(int $count, int $depth): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->item($depth + 1);
        }

        return $out;
    }

    /** @return array<int|string, mixed> */
    private function map(int $count, int $depth): array
    {
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $key = $this->item($depth + 1);

            if (! is_int($key) && ! is_string($key)) {
                throw new InvalidArgumentException('CBOR: unsupported map key.');
            }

            $out[$key] = $this->item($depth + 1);
        }

        return $out;
    }

    private function take(int $count): string
    {
        if ($count < 0 || $this->at + $count > strlen($this->bytes)) {
            throw new InvalidArgumentException('CBOR: data ends too soon.');
        }

        $out = substr($this->bytes, $this->at, $count);
        $this->at += $count;

        return $out;
    }
}
