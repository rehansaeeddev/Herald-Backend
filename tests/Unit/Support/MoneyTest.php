<?php

namespace Tests\Unit\Support;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_two_decimal_currencies(): void
    {
        $this->assertSame(3990, Money::toMinorUnits('39.90', 'USD'));
        $this->assertSame(3990, Money::toMinorUnits('39.9', 'PKR'));   // padded
        $this->assertSame(0, Money::toMinorUnits('0.00', 'USD'));
        $this->assertSame(109900, Money::toMinorUnits('1099.00', 'USD'));
    }

    public function test_zero_decimal_currencies(): void
    {
        $this->assertSame(1000, Money::toMinorUnits('1000', 'JPY'));
        $this->assertSame(1000, Money::toMinorUnits('1000.00', 'JPY')); // fraction ignored
        $this->assertSame(5000, Money::toMinorUnits('5000', 'KRW'));
    }

    public function test_three_decimal_currencies(): void
    {
        $this->assertSame(1234, Money::toMinorUnits('1.234', 'BHD'));
        $this->assertSame(1200, Money::toMinorUnits('1.2', 'KWD'));    // padded to 1.200
    }

    public function test_parses_the_string_without_float_error(): void
    {
        // 0.1 + 0.2 in float is 0.30000000000000004; string parsing must be exact.
        $this->assertSame(30, Money::toMinorUnits('0.30', 'USD'));
        $this->assertSame(10, Money::toMinorUnits('0.1', 'USD'));
    }

    public function test_missing_or_junk_values_are_zero(): void
    {
        $this->assertSame(0, Money::toMinorUnits(null, 'USD'));
        $this->assertSame(0, Money::toMinorUnits('', 'USD'));
        $this->assertSame(0, Money::toMinorUnits('free', 'USD'));
    }

    public function test_unknown_currency_defaults_to_two_decimals(): void
    {
        $this->assertSame(1500, Money::toMinorUnits('15.00', null));
        $this->assertSame(1500, Money::toMinorUnits('15.00', 'ZZZ'));
    }
}
