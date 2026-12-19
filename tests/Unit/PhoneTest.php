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

    public function test_affiche_les_numeros_par_paires(): void
    {
        $this->assertSame("07\u{00A0}07\u{00A0}07\u{00A0}07\u{00A0}07", Phone::format('0707070707'));
        $this->assertSame('123', Phone::format('123'));
        $this->assertSame('', Phone::format(null));
    }
}
