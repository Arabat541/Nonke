<?php

namespace Tests\Unit;

use App\Support\Imei;
use PHPUnit\Framework\TestCase;

class ImeiTest extends TestCase
{
    public function test_normalize_garde_les_chiffres(): void
    {
        $this->assertSame('352099000000006', Imei::normalize('35 209-9000 000 006'));
    }

    public function test_quinze_chiffres_exactement(): void
    {
        $this->assertTrue(Imei::isWellFormed('352099000000006'));
        $this->assertFalse(Imei::isWellFormed('35209900000000'));
        $this->assertFalse(Imei::isWellFormed('3520990000000061'));
        $this->assertFalse(Imei::isWellFormed('35209900000000a'));
    }

    public function test_cle_de_luhn(): void
    {
        $this->assertTrue(Imei::passesLuhn('490154203237518'));
        $this->assertFalse(Imei::passesLuhn('490154203237519'));
    }
}
