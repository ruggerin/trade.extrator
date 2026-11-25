<?php

namespace App\Sincronizacao;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Horus\ResultadoEnvio;
use InvalidArgumentException;

/**
 * Uma rota por vez: lê do ERP o que mudou desde a última marca, manda para o Horus em lotes e só
 * então avança a marca (docs/119 §4). A marca nova é o INÍCIO da leitura — o que mudar no ERP
 * durante o envio entra na próxima execução. Simulação (`dry_run`) não avança a marca.
 */
class Sincronizador
{
    public function __construct(
        private readonly FonteErp $fonte,
        private readonly ClienteHorus $horus,
        private readonly Estado $estado,
        private readonly array $rotas,
    ) {}

    /** @return list<string> */
    public function rotasConhecidas(): array
    {
        return array_keys($this->rotas);
    }

    public function sincronizar(string $rota, bool $completa = false, bool $simular = false): ResultadoEnvio
    {
        $config = $this->rotas[$rota] ?? throw new InvalidArgumentException("Rota desconhecida: {$rota}.");
        $inicio = now();
        $desde = ! $completa && ($config['incremental'] ?? false) ? $this->estado->marca($rota) : null;

        $resultado = $this->horus->enviar($rota, $this->fonte->ler($rota, $desde), (int) $config['lote'], $simular);

        if (! $simular) {
            $this->estado->registrarRecusados($rota, $resultado->recusados, $inicio);
            $this->estado->avancar($rota, $inicio);
        }

        return $resultado;
    }
}
