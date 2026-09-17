<?php

namespace Tests\Unit\Support;

use App\Support\PhoneMask;
use PHPUnit\Framework\TestCase;

class PhoneMaskTest extends TestCase
{
    public function test_masks_the_middle_keeping_a_prefix_and_the_last_four(): void
    {
        $this->assertSame('+92•••4567', PhoneMask::mask('+923001234567'));
        $this->assertSame('923•••4567', PhoneMask::mask('923001234567'));
    }

    public function test_short_values_are_fully_masked(): void
    {
        $this->assertSame('••••', PhoneMask::mask('1234'));
        $this->assertSame('', PhoneMask::mask(''));
    }

    public function test_never_leaks_the_full_number(): void
    {
        $this->assertStringNotContainsString('923001234567', PhoneMask::mask('923001234567'));
    }
}
