<?php

namespace App\Erp;

use Carbon\CarbonInterface;

/** De onde vêm os dados: o ERP do cliente. Cada item já no formato da rota da API do Horus. */
interface FonteErp
{
    /**
     * @param  CarbonInterface|null  $desde  só o que mudou desde então; null = tudo
     * @return iterable<array<string, mixed>>
     */
    public function ler(string $rota, ?CarbonInterface $desde): iterable;
}
