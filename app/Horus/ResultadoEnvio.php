<?php

namespace App\Horus;

/** Soma dos lotes de uma rota, com os itens recusados (para o log de quem corrige no ERP). */
class ResultadoEnvio
{
    public int $total = 0;

    public int $criados = 0;

    public int $atualizados = 0;

    public int $semMudanca = 0;

    /** Rotas comparadas: itens iguais ao da última execução, que nem foram mandados. */
    public int $iguais = 0;

    /** Rotas comparadas: itens que sumiram do ERP e foram mandados como inativos. */
    public int $inativados = 0;

    /** Sumidos demais para inativar sem confirmação (ver Sincronizador). Nada foi inativado. */
    public int $sumidosRetidos = 0;

    /** `so_lojas_do_horus`: itens de clientes do ERP que não são lojas do Horus (não enviados). */
    public int $foraDoHorus = 0;

    /** @var list<array{codigo: ?string, mensagem: string, item: array<string, mixed>}> */
    public array $recusados = [];

    public function __construct(public readonly string $rota) {}

    /** @param  array<string, mixed>  $resposta  @param  list<array<string, mixed>>  $lote */
    public function somar(array $resposta, array $lote): void
    {
        $this->total += (int) ($resposta['total'] ?? count($lote));
        $this->criados += (int) ($resposta['created'] ?? 0);
        $this->atualizados += (int) ($resposta['updated'] ?? 0);
        $this->semMudanca += (int) ($resposta['unchanged'] ?? 0);
        foreach ($resposta['results'] ?? [] as $r) {
            if (($r['result'] ?? null) === 'error') {
                $this->recusados[] = [
                    'codigo' => $r['codigo_externo'] ?? null,
                    'mensagem' => (string) ($r['message'] ?? 'Recusado.'),
                    'item' => $lote[((int) $r['item']) - 1] ?? [],
                ];
            }
        }
    }

    /** Soma outro envio da mesma rota (as inativações vão numa chamada à parte). */
    public function juntar(self $outro): void
    {
        $this->total += $outro->total;
        $this->criados += $outro->criados;
        $this->atualizados += $outro->atualizados;
        $this->semMudanca += $outro->semMudanca;
        array_push($this->recusados, ...$outro->recusados);
    }

    public function resumo(): string
    {
        $resumo = sprintf(
            '%s: %d enviados, %d criados, %d atualizados, %d sem mudança, %d recusados',
            $this->rota, $this->total, $this->criados, $this->atualizados, $this->semMudanca, count($this->recusados),
        );
        if ($this->iguais) {
            $resumo .= ", {$this->iguais} iguais à última vez (não enviados)";
        }
        if ($this->inativados) {
            $resumo .= ", {$this->inativados} sumiram do ERP (enviados como inativos)";
        }
        if ($this->foraDoHorus) {
            $resumo .= ", {$this->foraDoHorus} de clientes que não estão no Horus (não enviados)";
        }
        if ($this->sumidosRetidos) {
            $resumo .= ", {$this->sumidosRetidos} sumiram do ERP e NÃO foram inativados (sumiço grande demais; confira a consulta e rode com --inativar-sumidos)";
        }

        return $resumo;
    }
}
