<?php

namespace App\Sincronizacao;

use App\Horus\ResultadoEnvio;

/** Contas de uma etapa do envio de clientes novos ao ERP, para o log e o terminal. */
class ResultadoClientes
{
    public int $lidos = 0;

    public int $gravados = 0;

    public int $jaNaFila = 0;

    public int $incompletos = 0;

    public int $recusadosPeloErp = 0;

    public int $integrados = 0;

    public int $removidos = 0;

    public int $jaEraCliente = 0;

    /** @var list<array<string, mixed>> valores montados na simulação, para conferir */
    public array $exemplos = [];

    public ?ResultadoEnvio $retorno = null;

    public function __construct(public readonly string $etapa) {}

    public function resumo(): string
    {
        $partes = ["clientes novos ({$this->etapa}): {$this->lidos} lidos"];
        if ($this->etapa === 'enviar') {
            $partes[] = "{$this->gravados} gravados no ERP";
            $partes[] = "{$this->jaNaFila} já estavam na fila";
            $partes[] = "{$this->incompletos} incompletos";
            $partes[] = "{$this->recusadosPeloErp} recusados pelo ERP";
        } elseif ($this->etapa === 'remover') {
            $partes[] = "{$this->removidos} tirados da fila do ERP";
            $partes[] = "{$this->jaEraCliente} já eram cliente (não tirados)";
        } else {
            $partes[] = "{$this->integrados} integrados";
        }
        $partes[] = $this->retorno
            ? "{$this->retorno->total} retornos ao Horus, ".$this->retorno->totalRecusados.' recusados'
            : 'nenhum retorno';

        return implode(', ', $partes);
    }
}
