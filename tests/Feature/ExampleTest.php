<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /** A raiz leva ao painel (que responde 404 sem PAINEL_SENHA). */
    public function test_a_raiz_leva_ao_painel(): void
    {
        $this->get('/')->assertRedirect('/painel');
    }
}
