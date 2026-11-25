<?php

namespace App\Horus;

use RuntimeException;

/** Erro que não adianta repetir (401, 403, 422) ou que esgotou as tentativas. Para a rota. */
class ErroHorus extends RuntimeException
{
    public function __construct(string $mensagem, public readonly ?int $status = null)
    {
        parent::__construct($mensagem);
    }
}
