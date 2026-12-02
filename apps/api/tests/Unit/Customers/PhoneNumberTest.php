<?php

declare(strict_types=1);

namespace Tests\Unit\Customers;

use App\Domain\Customers\PhoneNumber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One person, one number, however they type it (audit G-11).
 */
final class PhoneNumberTest extends TestCase
{
    #[Test]
    public function every_common_way_of_writing_a_congolese_number_gives_the_same_result(): void
    {
        foreach (['0812345678', '+243812345678', '+243 0812 345 678', '00243812345678', '243812345678', '812345678'] as $input) {
            $this->assertSame('+243812345678', PhoneNumber::parse($input)->e164, $input);
        }
    }
}
