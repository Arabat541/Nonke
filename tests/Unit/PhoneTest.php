<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    public function test_normalise_les_numeros(): void
    {
        $this->assertSame('0707070707', Phone::normalize('07 07 07 07 07'));
        $this->assertSame('0707070707', Phone::normalize('+225 07 07 07 07 07'));
        $this->assertSame('0707070707', Phone::normalize('00225 0707070707'));
        $this->assertSame('0707070707', Phone::normalize('07.07.07.07.07'));
    }
}
