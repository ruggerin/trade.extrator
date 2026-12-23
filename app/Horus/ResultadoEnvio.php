<?php

namespace App\Horus;

/**
 * Soma dos lotes de uma rota, com os itens recusados (para o log de quem corrige no ERP).
 *
 * Memória (chamado #35): carga com centenas de milhares de recusados (títulos de lojas que ainda
 * não chegaram ao Horus) não cabia guardando cada item. Os recusados de cada lote vão para
 * `$aoRecusar` logo que o Horus responde (o Sincronizador grava no log do dia); aqui ficam só a
 * contagem e uma amostra dos primeiros, para o resumo da tela.
 */
class ResultadoEnvio
{
    public const AMOSTRA_RECUSADOS = 1000;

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

    /** `so_produtos_do_horus`: itens de produtos que não estão no Horus (não enviados). */
    public int $produtosForaDoHorus = 0;

    public int $totalRecusados = 0;

    /**
     * Itens que o Horus aceitou e guardou à espera de outro (`pending`: a entrega de pedido que
     * ainda não chegou, com ENTREGA_AGUARDA_PEDIDO ligado no Horus, docs/196). Não são recusados.
     */
    public int $aguardando = 0;

    /** `historico_loja_nova`: lojas que entraram no Horus e tiveram o histórico da rota reenviado. */
    public int $lojasNovas = 0;

    /**
     * Amostra: os primeiros AMOSTRA_RECUSADOS recusados. A lista inteira foi para `$aoRecusar`.
     *
     * @var list<array{codigo: ?string, mensagem: string, item: array<string, mixed>}>
     */
    public array $recusados = [];

    /** @var (callable(list<array{codigo: ?string, mensagem: string, item: array<string, mixed>}>): void)|null */
    private $aoRecusar;

    public function __construct(public readonly string $rota, ?callable $aoRecusar = null)
    {
        $this->aoRecusar = $aoRecusar;
    }

    /** @param  array<string, mixed>  $resposta  @param  list<array<string, mixed>>  $lote */
    public function somar(array $resposta, array $lote): void
    {
        $this->total += (int) ($resposta['total'] ?? count($lote));
        $this->criados += (int) ($resposta['created'] ?? 0);
        $this->atualizados += (int) ($resposta['updated'] ?? 0);
        $this->semMudanca += (int) ($resposta['unchanged'] ?? 0);
        $this->aguardando += (int) ($resposta['pending'] ?? 0);
        $recusados = [];
        foreach ($resposta['results'] ?? [] as $r) {
            if (($r['result'] ?? null) === 'error') {
                $recusados[] = [
                    'codigo' => $r['codigo_externo'] ?? null,
                    'mensagem' => (string) ($r['message'] ?? 'Recusado.'),
                    'item' => $lote[((int) $r['item']) - 1] ?? [],
                ];
            }
        }
        if (! $recusados) {
            return;
        }
        $this->guardarAmostra($recusados, count($recusados));
        if ($this->aoRecusar) {
            ($this->aoRecusar)($recusados);
        }
    }

    /** Soma outro envio da mesma rota (as inativações vão numa chamada à parte). */
    public function juntar(self $outro): void
    {
        $this->total += $outro->total;
        $this->criados += $outro->criados;
        $this->atualizados += $outro->atualizados;
        $this->semMudanca += $outro->semMudanca;
        $this->aguardando += $outro->aguardando;
        // Os recusados do outro já foram para o `$aoRecusar` dele.
        $this->guardarAmostra($outro->recusados, $outro->totalRecusados);
    }

    /** @param  list<array{codigo: ?string, mensagem: string, item: array<string, mixed>}>  $recusados */
    private function guardarAmostra(array $recusados, int $quantos): void
    {
        $this->totalRecusados += $quantos;
        $vagas = self::AMOSTRA_RECUSADOS - count($this->recusados);
        if ($vagas > 0) {
            array_push($this->recusados, ...array_slice($recusados, 0, $vagas));
        }
    }

    /**
     * Nome da rota no resumo quando ela usa o endpoint de outra (`lojas-rede` vai para `PUT /lojas`):
     * o log e o painel mostram "lojas-rede" e não "lojas", que pareceria o cadastro das lojas (chamado #64).
     */
    public ?string $nome = null;

    public function resumo(): string
    {
        $resumo = sprintf(
            '%s: %d enviados, %d criados, %d atualizados, %d sem mudança, %d recusados',
            $this->nome ?? $this->rota, $this->total, $this->criados, $this->atualizados, $this->semMudanca, $this->totalRecusados,
        );
        if ($this->aguardando) {
            $resumo .= ", {$this->aguardando} aguardando o pedido no Horus (entram quando ele chegar)";
        }
        if ($this->lojasNovas) {
            $resumo .= ", histórico de {$this->lojasNovas} loja(s) nova(s) no Horus reenviado";
        }
        if ($this->iguais) {
            $resumo .= ", {$this->iguais} iguais à última vez (não enviados)";
        }
        if ($this->inativados) {
            $resumo .= ", {$this->inativados} sumiram do ERP (enviados como inativos)";
        }
        if ($this->foraDoHorus) {
            $resumo .= ", {$this->foraDoHorus} de clientes que não estão no Horus (não enviados)";
        }
        if ($this->produtosForaDoHorus) {
            $resumo .= ", {$this->produtosForaDoHorus} de produtos que não estão no Horus (não enviados)";
        }
        if ($this->sumidosRetidos) {
            $resumo .= ", {$this->sumidosRetidos} sumiram do ERP e NÃO foram inativados (sumiço grande demais; confira a consulta e rode com --inativar-sumidos)";
        }

        return $resumo;
    }
}
