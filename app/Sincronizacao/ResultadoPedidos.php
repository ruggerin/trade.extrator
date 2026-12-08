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

    /** Etapa processar (tarefa #529): chamados na importação e o que ficou para depois. */
    public int $processados = 0;

    public int $semResultado = 0;

    public int $naCarencia = 0;

    public int $desistidos = 0;

    public int $adiados = 0;

    /** @var list<string> erros da importação, sem credenciais, para o terminal e o painel */
    public array $erros = [];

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
        if ($this->etapa === 'processar') {
            $partes[] = "{$this->processados} processados no ERP";
            foreach (['semResultado' => 'sem resultado', 'naCarencia' => 'na carência', 'adiados' => 'para a próxima execução', 'desistidos' => 'sem novas tentativas'] as $campo => $rotulo) {
                if ($this->{$campo}) {
                    $partes[] = "{$this->{$campo}} {$rotulo}";
                }
            }
        }
        $partes[] = $this->retorno
            ? "{$this->retorno->total} retornos ao Horus, ".$this->retorno->totalRecusados.' recusados'
            : 'nenhum retorno';

        return implode(', ', $partes);
    }
}
