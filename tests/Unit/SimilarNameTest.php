<?php

namespace Tests\Unit;

use App\Support\SimilarName;
use PHPUnit\Framework\TestCase;

class SimilarNameTest extends TestCase
{
    public function test_espaces_et_casse_ignores(): void
    {
        $this->assertSame('Galaxy A 15', SimilarName::find('galaxy a15', ['Galaxy A 15']));
    }

    public function test_une_faute_de_frappe(): void
    {
        $this->assertSame('Galaxy A15', SimilarName::find('Galaxi A15', ['Galaxy A15']));
    }

    public function test_des_chiffres_differents_sont_deux_modeles(): void
    {
        $this->assertNull(SimilarName::find('Galaxy A15', ['Galaxy A16']));
        $this->assertNull(SimilarName::find('iPhone 13', ['iPhone 12']));
    }

    public function test_une_variante_pro_n_est_pas_un_doublon(): void
    {
        $this->assertNull(SimilarName::find('Redmi Note 13 Pro', ['Redmi Note 13']));
    }

    public function test_aucun_nom_proche(): void
    {
        $this->assertNull(SimilarName::find('iPhone 13', ['Galaxy A15', 'Redmi 12']));
    }
}
