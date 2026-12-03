<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use App\Domain\Shared\Exceptions\DomainException;

/**
 * An amount of money: integer minor units and the currency they are in.
 *
 * The whole point of this type is that it cannot add francs to dollars
 * (audit G-122). plus() and minus() refuse a different currency outright;
 * the only way across is an explicit conversion through ExchangeRates, which
 * records the rate it used.
 */
final readonly class Money
{
    public function __construct(public int $minor, public Currency $currency) {}

    public static function of(int $minor, Currency|string $currency): self
    {
        return new self($minor, $currency instanceof Currency ? $currency : Currency::from($currency));
    }

    public static function zero(Currency|string $currency): self
    {
        return self::of(0, $currency);
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    public function isSameCurrency(self $other): bool
    {
        return $this->currency === $other->currency;
    }

    /** @return array{amount_minor: int, currency: string} */
    public function toArray(): array
    {
        return ['amount_minor' => $this->minor, 'currency' => $this->currency->value];
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw DomainException::of(ErrorCode::CurrencyMismatch, [
                'currencies' => [$this->currency->value, $other->currency->value],
            ]);
        }
    }
}
