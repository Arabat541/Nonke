<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /** Une ligne « À faire » de l'accueil : le nombre, puis son libellé accordé. */
    protected function assertTask(TestResponse $home, int $count, string $label): void
    {
        $this->assertMatchesRegularExpression('/>'.$count.'<\/span>\s*<span[^>]*>'.preg_quote($label, '/').'</u', $home->getContent());
    }
}
