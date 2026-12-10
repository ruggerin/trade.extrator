<?php

namespace App\Sincronizacao;

/**
 * Uma rodada do "Completar pelo ERP" (docs/165 §6.3). Só contagens e uuid das consultas: os dados do
 * cliente vão ao Horus e nunca para cá (o resumo vai para o log e o painel, §6.5).
 */
class ResultadoConsultas
{
    public int $lidas = 0;

    public int $encontradas = 0;

    public int $naoEncontradas = 0;

    public int $comErro = 0;

    /** Oracle fora antes da última tentativa (ERP_CONSULTAR_LOJAS_TENTATIVAS): ficam para a rodada seguinte. */
    public int $adiadas = 0;

    /** Respostas que o Horus não aceitou porque a consulta expirou ou já tinha resposta (descartadas). */
    public int $descartadas = 0;

    /** @var list<array{uuid: ?string, mensagem: string}> outras recusas do Horus */
    public array $recusadas = [];

    /** Código ORA- quando nenhuma consulta da rodada conseguiu ler o ERP (Oracle fora, sem a consulta). */
    public ?string $erpIndisponivel = null;

    /**
     * Só no --simular: o que seria respondido, com os NOMES dos campos preenchidos (nunca os valores).
     *
     * @var list<array{uuid: string, situacao: string, campos: list<string>}>
     */
    public array $simulacao = [];

    public function __construct(public readonly bool $simular = false) {}

    public function resumo(): string
    {
        $resumo = sprintf(
            'consultas de loja: %d (%d %s, %d %s, %d com erro)',
            $this->lidas,
            $this->encontradas, $this->encontradas === 1 ? 'encontrada' : 'encontradas',
            $this->naoEncontradas, $this->naoEncontradas === 1 ? 'não encontrada' : 'não encontradas',
            $this->comErro,
        );
        if ($this->adiadas) {
            $resumo .= ", {$this->adiadas} para tentar de novo (ERP fora)";
        }
        if ($this->descartadas) {
            $resumo .= ", {$this->descartadas} descartadas (expiradas ou já respondidas)";
        }
        if ($this->recusadas) {
            $resumo .= ', '.count($this->recusadas).' recusadas pelo Horus';
        }

        return $resumo.($this->simular ? ' (simulação: nada foi gravado)' : '');
    }
}
