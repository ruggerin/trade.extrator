<?php

namespace App\Mcp\Financeiro;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\CacheMcp;
use App\Services\Mcp\ConsultaWinthor;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/** Fluxo de caixa: contas a receber (PCPREST) × contas a pagar (PCLANC). */
class FluxoCaixaTools
{
    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Entradas (contas a receber) × saídas (contas a pagar) no período, por dia, semana ou mês, com
     * saldo e saldo acumulado. Cada período soma o realizado (recebido/pago, pela data de pagamento) e
     * o previsto (a_receber/a_pagar em aberto, pelo vencimento). recebido inclui baixas sem banco
     * (devoluções, acertos), destacadas em recebido_sem_banco. Também traz recebido e pago por banco.
     * O saldo acumulado parte de zero (não inclui saldo bancário). Até 366 dias; para períodos
     * relativos chame calcular_periodo antes. Cache de 10 minutos.
     *
     * @param  string  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $agrupar_por  dia, semana (padrão) ou mes
     * @param  string|null  $codfilial  Filial
     */
    #[McpTool(name: 'fluxo_caixa')]
    public function fluxo(
        string $data_inicio,
        string $data_fim,
        #[Schema(enum: ['dia', 'semana', 'mes'])] ?string $agrupar_por = null,
        ?string $codfilial = null,
    ): array {
        $grupos = implode(',', config('mcp.cliente.pagar_grupos_fora', []));
        $parametros = A::periodo($data_inicio, $data_fim) + [
            'agrupar_por' => A::opcao($agrupar_por, ['dia', 'semana', 'mes'], 'agrupar_por', 'semana'),
            'codfilial' => A::texto($codfilial),
            'grupos_fora' => $grupos === '' ? null : $grupos,
        ];

        return CacheMcp::guardado('fluxo_caixa', $parametros, function () use ($parametros) {
            $campos = ['recebido', 'recebido_sem_banco', 'a_receber', 'pago', 'a_pagar', 'entradas', 'saidas', 'saldo'];
            $total = array_fill_keys($campos, 0.0);
            $acumulado = 0.0;
            $periodos = [];
            foreach ($this->winthor->linhas('fluxo_caixa', $parametros) as $l) {
                $p = ['inicio' => A::dia($l['periodo'])];
                foreach (['recebido', 'recebido_sem_banco', 'a_receber', 'pago', 'a_pagar'] as $c) {
                    $p[$c] = A::valor($l[$c]);
                }
                $p['entradas'] = round($p['recebido'] + $p['a_receber'], 2);
                $p['saidas'] = round($p['pago'] + $p['a_pagar'], 2);
                $p['saldo'] = round($p['entradas'] - $p['saidas'], 2);
                $acumulado = round($acumulado + $p['saldo'], 2);
                $p['saldo_acumulado'] = $acumulado;
                foreach ($campos as $c) {
                    $total[$c] = round($total[$c] + $p[$c], 2);
                }
                $periodos[] = $p;
            }

            return [
                'data_inicio' => $parametros['data_inicio'],
                'data_fim' => $parametros['data_fim'],
                'agrupar_por' => $parametros['agrupar_por'],
                'total' => $total,
                'periodos' => $periodos,
                'por_banco' => array_map(fn ($b) => [
                    'codbanco' => A::inteiro($b['codbanco']),
                    'banco' => $b['codbanco'] === null ? 'SEM BANCO' : A::texto($b['banco']),
                    'recebido' => A::valor($b['recebido']),
                    'pago' => A::valor($b['pago']),
                ], $this->winthor->linhas('fluxo_caixa_bancos', $parametros)),
            ];
        });
    }
}
