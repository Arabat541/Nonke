<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class FcfaTest extends TestCase
{
    public function test_formate_en_fcfa(): void
    {
        $this->assertSame("0\u{00A0}FCFA", fcfa(0));
        $this->assertSame("1\u{00A0}000\u{00A0}FCFA", fcfa(1000));
        $this->assertSame("125\u{00A0}000\u{00A0}FCFA", fcfa(125000));
        $this->assertSame("-1\u{00A0}500\u{00A0}FCFA", fcfa(-1500));
    }
}
