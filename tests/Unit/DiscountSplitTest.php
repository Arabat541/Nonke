<?php

namespace Tests\Unit;

use App\Support\DiscountSplit;
use PHPUnit\Framework\TestCase;

class DiscountSplitTest extends TestCase
{
    public function test_la_remise_est_repartie_au_prorata_et_le_reste_va_au_plus_fort_reste(): void
    {
        $this->assertSame([9766, 234], DiscountSplit::split([250000, 6000], 10000));
    }

    public function test_a_egalite_le_reste_va_a_la_premiere_ligne(): void
    {
        $this->assertSame([34, 33, 33], DiscountSplit::split([100, 100, 100], 100));
    }

    public function test_sans_remise_toutes_les_parts_sont_nulles(): void
    {
        $this->assertSame([0, 0], DiscountSplit::split([5000, 1000], 0));
    }

    public function test_une_seule_ligne_porte_toute_la_remise(): void
    {
        $this->assertSame([700], DiscountSplit::split([5000], 700));
    }

    public function test_les_cles_sont_conservees(): void
    {
        $this->assertSame(['a' => 1, 'b' => 2], DiscountSplit::split(['a' => 100, 'b' => 200], 3));
    }

    public function test_une_ligne_ne_recoit_jamais_plus_que_son_total(): void
    {
        $this->assertSame([1000, 1000, 999], DiscountSplit::split([1000, 1000, 1000], 2999));
    }

    public function test_remise_egale_au_total_chaque_part_est_sa_ligne(): void
    {
        $this->assertSame([1000, 333, 7], DiscountSplit::split([1000, 333, 7], 1340));
    }
}
