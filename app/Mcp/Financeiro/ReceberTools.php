<?php

namespace App\Mcp\Financeiro;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\ConsultaWinthor;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/**
 * Contas a receber (PCPREST). Ficam fora as cobranças que não são crédito (bonificação, devolução,
 * estorno, cancelado, desdobrado), como na carga de títulos. Os resumos têm cache de 10 minutos.
 */
class ReceberTools
{
    private const CACHE_MINUTOS = 10;

    /** titulos_em_aberto_cliente lê de uma vez; acima disso, avisa e manda usar titulos_buscar. */
    private const MAXIMO_DO_CLIENTE = 500;

    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Busca títulos do contas a receber por cliente e/ou período. Precisa do codcli ou de um período
     * (data_inicio e data_fim, até 366 dias) sobre a data escolhida em periodo_campo. Devolve os totais
     * do filtro (valor, vencido) e a lista paginada com dias de atraso e linha digitável.
     *
     * @param  int|null  $codcli  Código do cliente (use cliente_buscar)
     * @param  string|null  $situacao  aberto (padrão), vencido, pago ou todos
     * @param  string|null  $periodo_campo  Data do período: dtvenc (vencimento, padrão), dtemissao ou dtpag
     * @param  string|null  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string|null  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $codfilial  Filial
     * @param  string|null  $codcob  Cobrança (ex.: BK, D, CH)
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 50)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'titulos_buscar')]
    public function buscar(
        ?int $codcli = null,
        #[Schema(enum: ['aberto', 'vencido', 'pago', 'todos'])] ?string $situacao = null,
        #[Schema(enum: ['dtvenc', 'dtemissao', 'dtpag'])] ?string $periodo_campo = null,
        ?string $data_inicio = null,
        ?string $data_fim = null,
        ?string $codfilial = null,
        ?string $codcob = null,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $situacao = A::opcao($situacao, ['aberto', 'vencido', 'pago', 'todos'], 'situacao', 'aberto');
        $campo = A::opcao($periodo_campo, ['dtvenc', 'dtemissao', 'dtpag'], 'periodo_campo', 'dtvenc');
        $periodo = filled($data_inicio) || filled($data_fim) ? A::periodo($data_inicio, $data_fim) : null;
        if ($codcli === null && $periodo === null) {
            throw new InvalidArgumentException('Informe o codcli ou um período (data_inicio e data_fim).');
        }
        $p = A::paginacao($limite, $pagina, 50);
        $linhas = $this->titulos([
            'codcli' => $codcli,
            'codfilial' => A::texto($codfilial),
            'codcob' => filled($codcob) ? mb_strtoupper(trim($codcob)) : null,
            'situacao' => $situacao,
            'periodo_campo' => $campo,
            'data_inicio' => $periodo['data_inicio'] ?? null,
            'data_fim' => $periodo['data_fim'] ?? null,
            'pular' => $p['offset'],
            'limite' => $p['limite'],
        ]);

        return [
            'filtro' => ['codcli' => $codcli, 'situacao' => $situacao] + ($periodo ? ['periodo_campo' => $campo] + $periodo : []),
            'totais' => $this->totais($linhas),
            'paginacao' => A::blocoPaginacao($p, (int) ($linhas[0]['total_linhas'] ?? 0), count($linhas)),
            'titulos' => array_map($this->titulo(...), $linhas),
        ];
    }

    /**
     * Todos os títulos em aberto de um cliente, do vencimento mais antigo ao mais novo, com o total
     * vencido e a vencer, dias de atraso e linha digitável.
     *
     * @param  int  $codcli  Código do cliente (use cliente_buscar)
     */
    #[McpTool(name: 'titulos_em_aberto_cliente')]
    public function emAbertoDoCliente(int $codcli): array
    {
        $linhas = $this->titulos([
            'codcli' => $codcli, 'codfilial' => null, 'codcob' => null, 'situacao' => 'aberto',
            'periodo_campo' => 'dtvenc', 'data_inicio' => null, 'data_fim' => null,
            'pular' => 0, 'limite' => self::MAXIMO_DO_CLIENTE,
        ]);
        $totais = $this->totais($linhas);
        $saida = [
            'codcli' => $codcli,
            'cliente' => A::texto($linhas[0]['cliente'] ?? null),
            'totais' => $totais + ['a_vencer' => round($totais['valor'] - $totais['vencido'], 2)],
            'titulos' => array_map($this->titulo(...), $linhas),
        ];
        if ($totais['titulos'] > count($linhas)) {
            $saida['aviso'] = 'Mostrando '.count($linhas)." de {$totais['titulos']} títulos; use titulos_buscar com codcli para paginar.";
        }

        return $saida;
    }

    /**
     * Títulos em aberto que vencem de hoje até daqui a N dias: total por dia, por cobrança e os 10
     * maiores. Resultado guardado por 10 minutos (campo gerado_em).
     *
     * @param  int|null  $dias  Quantos dias à frente (1–90, padrão 7)
     * @param  string|null  $codfilial  Filial
     * @param  string|null  $codcob  Cobrança
     */
    #[McpTool(name: 'titulos_a_vencer')]
    public function aVencer(?int $dias = null, ?string $codfilial = null, ?string $codcob = null): array
    {
        $parametros = [
            'dias' => max(1, min(90, $dias ?? 7)),
            'codfilial' => A::texto($codfilial),
            'codcob' => filled($codcob) ? mb_strtoupper(trim($codcob)) : null,
        ];

        return $this->guardado('titulos_a_vencer', $parametros, function () use ($parametros) {
            $porDia = $porCobranca = [];
            foreach ($this->winthor->linhas('titulos_a_vencer', $parametros) as $l) {
                $dia = A::dia($l['dtvenc']);
                $porDia[$dia] ??= ['dia' => $dia, 'titulos' => 0, 'valor' => 0.0];
                $porDia[$dia]['titulos'] += (int) $l['titulos'];
                $porDia[$dia]['valor'] = round($porDia[$dia]['valor'] + (float) $l['valor'], 2);
                $cob = (string) $l['codcob'];
                $porCobranca[$cob] ??= ['codcob' => $cob, 'cobranca' => A::texto($l['cobranca']), 'titulos' => 0, 'valor' => 0.0];
                $porCobranca[$cob]['titulos'] += (int) $l['titulos'];
                $porCobranca[$cob]['valor'] = round($porCobranca[$cob]['valor'] + (float) $l['valor'], 2);
            }
            usort($porCobranca, fn ($a, $b) => $b['valor'] <=> $a['valor']);

            return [
                'dias' => $parametros['dias'],
                'total' => ['titulos' => array_sum(array_column($porDia, 'titulos')), 'valor' => round(array_sum(array_column($porDia, 'valor')), 2)],
                'por_dia' => array_values($porDia),
                'por_cobranca' => $porCobranca,
                'maiores' => array_map(fn ($l) => [
                    'duplicata' => A::texto($l['duplic']),
                    'prestacao' => A::texto($l['prest']),
                    'codcli' => A::inteiro($l['codcli']),
                    'cliente' => A::texto($l['cliente']),
                    'codfilial' => A::texto($l['codfilial']),
                    'codcob' => A::texto($l['codcob']),
                    'vencimento' => A::dia($l['dtvenc']),
                    'valor' => A::valor($l['valor']),
                ], $this->winthor->linhas('titulos_a_vencer_maiores', $parametros)),
            ];
        });
    }

    /**
     * Contas a receber em aberto por faixa de atraso (a vencer, 1–30, 31–60, 61–90 e mais de 90 dias),
     * no total ou por filial, supervisor, vendedor ou cobrança. Resultado guardado por 10 minutos.
     *
     * @param  string|null  $agrupar_por  faixa_atraso (só o total, padrão), filial, supervisor, vendedor ou cobranca
     * @param  string|null  $codfilial  Filial
     */
    #[McpTool(name: 'receber_resumo')]
    public function resumo(
        #[Schema(enum: ['faixa_atraso', 'filial', 'supervisor', 'vendedor', 'cobranca'])] ?string $agrupar_por = null,
        ?string $codfilial = null,
    ): array {
        $parametros = [
            'agrupar_por' => A::opcao($agrupar_por, ['faixa_atraso', 'filial', 'supervisor', 'vendedor', 'cobranca'], 'agrupar_por', 'faixa_atraso'),
            'codfilial' => A::texto($codfilial),
        ];

        return $this->guardado('receber_resumo', $parametros, function () use ($parametros) {
            $faixas = ['a_vencer', 'ate_30', 'de_31_a_60', 'de_61_a_90', 'acima_de_90'];
            $grupos = array_map(function ($l) use ($faixas) {
                $grupo = ['codigo' => A::texto($l['codigo']), 'nome' => A::texto($l['nome']), 'titulos' => (int) $l['titulos'], 'total' => A::valor($l['total'])];
                foreach ($faixas as $f) {
                    $grupo[$f] = A::valor($l[$f]);
                }
                $grupo['vencido'] = round($grupo['total'] - $grupo['a_vencer'], 2);
                $grupo['percentual_vencido'] = A::percentual($grupo['vencido'], $grupo['total']);

                return $grupo;
            }, $this->winthor->linhas('receber_resumo', $parametros));

            $total = ['titulos' => array_sum(array_column($grupos, 'titulos')), 'total' => round(array_sum(array_column($grupos, 'total')), 2)];
            foreach ([...$faixas, 'vencido'] as $f) {
                $total[$f] = round(array_sum(array_column($grupos, $f)), 2);
            }
            $total['percentual_vencido'] = A::percentual($total['vencido'], $total['total']);

            return ['agrupar_por' => $parametros['agrupar_por'], 'total' => $total]
                + ($parametros['agrupar_por'] === 'faixa_atraso' ? [] : ['grupos' => $grupos]);
        });
    }

    private function titulos(array $parametros): array
    {
        return $this->winthor->linhas('titulos_buscar', $parametros);
    }

    private function totais(array $linhas): array
    {
        $l = $linhas[0] ?? [];

        return [
            'titulos' => (int) ($l['total_linhas'] ?? 0),
            'valor' => A::valor($l['total_valor'] ?? 0),
            'vencido' => A::valor($l['total_vencido'] ?? 0),
            'titulos_vencidos' => (int) ($l['total_titulos_vencidos'] ?? 0),
        ];
    }

    private function titulo(array $l): array
    {
        return [
            'duplicata' => A::texto($l['duplic']),
            'prestacao' => A::texto($l['prest']),
            'codcli' => A::inteiro($l['codcli']),
            'cliente' => A::texto($l['cliente']),
            'codfilial' => A::texto($l['codfilial']),
            'codcob' => A::texto($l['codcob']),
            'cobranca' => A::texto($l['cobranca']),
            'codusur' => A::inteiro($l['codusur']),
            'emissao' => A::dia($l['dtemissao']),
            'vencimento' => A::dia($l['dtvenc']),
            'pagamento' => A::dia($l['dtpag']),
            'valor' => A::valor($l['valor']),
            'valor_pago' => $l['valor_pago'] === null ? null : A::valor($l['valor_pago']),
            'dias_atraso' => (int) $l['dias_atraso'],
            'linha_digitavel' => A::texto($l['linha_digitavel']),
        ];
    }

    /** Cache de 10 minutos por tool + argumentos; gerado_em diz de quando é o número. */
    private function guardado(string $tool, array $parametros, \Closure $calcular): array
    {
        return Cache::remember('mcp:'.$tool.':'.md5(json_encode($parametros)), now()->addMinutes(self::CACHE_MINUTOS),
            fn () => ['gerado_em' => now()->format('Y-m-d H:i:s')] + $calcular());
    }
}
