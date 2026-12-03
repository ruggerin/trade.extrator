<?php

namespace App\Sincronizacao;

use App\Horus\ResultadoEnvio;

/** Contas de uma etapa do envio de pedidos ao ERP, para o log e o terminal. */
class ResultadoPedidos
{
    public int $lidos = 0;

    public int $gravados = 0;

    public int $jaNaFila = 0;

    public int $incompletos = 0;

    /** @var list<array<string, mixed>> linhas montadas na simulação, para conferir */
    public array $exemplos = [];

    public ?ResultadoEnvio $retorno = null;

    public function __construct(public readonly string $etapa) {}

    public function resumo(): string
    {
        $partes = ["pedidos ({$this->etapa}): {$this->lidos} lidos"];
        if ($this->etapa === 'enviar') {
            $partes[] = "{$this->gravados} gravados no ERP";
            $partes[] = "{$this->jaNaFila} já estavam na fila";
            $partes[] = "{$this->incompletos} incompletos";
        }
        $partes[] = $this->retorno
            ? "{$this->retorno->total} retornos ao Horus, ".count($this->retorno->recusados).' recusados'
            : 'nenhum retorno';

        return implode(', ', $partes);
    }
}
