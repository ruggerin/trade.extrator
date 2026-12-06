<?php

namespace App\Mcp\Vendas;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\ConsultaWinthor;
use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/** Faturamento (regras da rotina 1464), ranking de vendas e meta x realizado. */
class FaturamentoTools
{
    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Faturamento bruto, devoluções, faturamento líquido, quantidade vendida, clientes positivados,
     * mix, notas, custo, lucro e % de lucro num período, para a empresa, um vendedor (codusur) ou uma
     * equipe (codsupervisor), opcionalmente filtrado por departamento, seção ou produto. Regras da
     * rotina 1464 do Winthor: custo = custo financeiro x quantidade das vendas e bonificações, menos o
     * das devoluções; lucro = faturamento líquido - custo; percentual_lucro = lucro / faturamento bruto.
     * Devoluções contam pela data de entrada da nota. Para períodos relativos, chame calcular_periodo antes.
     *
     * @param  string  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $origem  empresa | vendedor | equipe (padrão empresa)
     * @param  int|null  $codusur  Vendedor (origem=vendedor)
     * @param  int|null  $codsupervisor  Supervisor (origem=equipe)
     * @param  string|null  $nivel  geral | departamento | secao | produto (padrão geral)
     * @param  int|null  $codigo  Código do departamento, seção ou produto (quando nivel não é geral)
     */
    #[McpTool(name: 'faturamento')]
    public function faturamento(
        string $data_inicio,
        string $data_fim,
        #[Schema(enum: ['empresa', 'vendedor', 'equipe'])] ?string $origem = null,
        ?int $codusur = null,
        ?int $codsupervisor = null,
        #[Schema(enum: ['geral', 'departamento', 'secao', 'produto'])] ?string $nivel = null,
        ?int $codigo = null,
    ): array {
        $periodo = A::periodo($data_inicio, $data_fim);
        $origem = A::origem($origem, $codusur, $codsupervisor);
        $nivel = A::nivel($nivel, $codigo);

        return ['periodo' => $periodo, 'filtros' => $this->filtros($origem, $nivel)]
            + $this->totais($periodo + $origem + $nivel + ['codcli' => null]);
    }

    /**
     * Faturamento do período aberto por cliente, com as regras da tool faturamento (rotina 1464):
     * bruto, devolução, líquido, quantidade, mix, notas, custo, lucro e % de lucro sobre o bruto, além
     * da última venda e do vendedor do cliente. Ordena do maior para o menor (faturamento líquido por
     * padrão) e é paginado; os totais somam todos os clientes. Filtra por empresa, vendedor (codusur) ou
     * equipe (codsupervisor), por departamento, seção ou produto, e por um cliente (codcli, ache com
     * cliente_buscar). Para períodos relativos, chame calcular_periodo antes.
     *
     * @param  string  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $origem  empresa | vendedor | equipe (padrão empresa)
     * @param  int|null  $codusur  Vendedor (origem=vendedor)
     * @param  int|null  $codsupervisor  Supervisor (origem=equipe)
     * @param  string|null  $nivel  geral | departamento | secao | produto (padrão geral)
     * @param  int|null  $codigo  Código do departamento, seção ou produto (quando nivel não é geral)
     * @param  int|null  $codcli  Só este cliente
     * @param  string|null  $ordenar_por  Ordem (padrão faturamento_liquido)
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 20)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'faturamento_por_cliente')]
    public function porCliente(
        string $data_inicio,
        string $data_fim,
        #[Schema(enum: ['empresa', 'vendedor', 'equipe'])] ?string $origem = null,
        ?int $codusur = null,
        ?int $codsupervisor = null,
        #[Schema(enum: ['geral', 'departamento', 'secao', 'produto'])] ?string $nivel = null,
        ?int $codigo = null,
        ?int $codcli = null,
        #[Schema(enum: ['faturamento_liquido', 'faturamento_bruto', 'lucro', 'percentual_lucro', 'devolucao'])] ?string $ordenar_por = null,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $periodo = A::periodo($data_inicio, $data_fim);
        $origem = A::origem($origem, $codusur, $codsupervisor);
        $nivel = A::nivel($nivel, $codigo);
        $p = A::paginacao($limite, $pagina, 20);
        $filtros = $periodo + $origem + $nivel + ['codcli' => $codcli];

        $linhas = $this->winthor->linhas('faturamento_por_cliente', $filtros + [
            'ordenar' => $ordenar_por ?? 'faturamento_liquido', 'pular' => $p['offset'], 'limite' => $p['limite'],
        ]);

        return [
            'periodo' => $periodo,
            'filtros' => $this->filtros($origem, $nivel) + array_filter(['codcli' => $codcli]),
            'totais' => $this->totais($filtros),
            'paginacao' => A::blocoPaginacao($p, (int) ($linhas[0]['total_linhas'] ?? 0), count($linhas)),
            'clientes' => array_map(fn ($l) => [
                'codcli' => (int) $l['codcli'],
                'cliente' => A::texto($l['cliente']),
                'fantasia' => A::texto($l['fantasia']),
                'codusur' => A::inteiro($l['codusur']),
                'vendedor' => A::texto($l['vendedor']),
                'ultima_venda' => A::dia($l['ultima_venda']),
            ] + $this->indicadores($l), $linhas),
        ];
    }

    /**
     * Vendas (pedidos de venda normal, sem cancelados) emitidas no período, agrupadas por vendedor,
     * supervisor, filial ou departamento, do maior para o menor valor. Use para rankings e comparações.
     * É o valor dos pedidos digitados, não o faturamento: para faturamento use faturamento.
     * "codigo" filtra um item da dimensão.
     *
     * @param  string  $dimensao  vendedor | supervisor | filial | departamento
     * @param  string  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $codigo  Filtra um vendedor, supervisor, filial ou departamento
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 10)
     */
    #[McpTool(name: 'vendas_por_dimensao')]
    public function porDimensao(
        #[Schema(enum: ['vendedor', 'supervisor', 'filial', 'departamento'])] string $dimensao,
        string $data_inicio,
        string $data_fim,
        ?string $codigo = null,
        ?int $limite = null,
    ): array {
        if (! in_array($dimensao, ['vendedor', 'supervisor', 'filial', 'departamento'], true)) {
            throw new InvalidArgumentException("dimensao inválida: {$dimensao}. Use vendedor, supervisor, filial ou departamento.");
        }
        $periodo = A::periodo($data_inicio, $data_fim);
        $linhas = $this->winthor->linhas('vendas_por_dimensao', $periodo + [
            'dimensao' => $dimensao,
            'codigo' => filled($codigo) ? trim((string) $codigo) : null,
            'limite' => A::limite($limite, 10),
        ]);
        $total = A::valor($linhas[0]['valor_total'] ?? 0);

        return [
            'periodo' => $periodo,
            'dimensao' => $dimensao,
            'valor_total' => $total,
            'itens_na_dimensao' => (int) ($linhas[0]['total_linhas'] ?? 0),
            'ranking' => array_map(fn ($l) => [
                'codigo' => A::texto($l['chave']),
                'nome' => A::texto($l['nome']),
                'valor' => A::valor($l['valor']),
                'participacao_percentual' => A::percentual((float) $l['valor'], $total),
                'pedidos' => (int) $l['pedidos'],
                'clientes' => (int) $l['clientes'],
            ], $linhas),
        ];
    }

    /**
     * Meta de vendas (PCMETA) de um vendedor (codusur) ou de uma equipe (codsupervisor) no período,
     * comparada ao faturamento líquido realizado (regras da tool faturamento), com o percentual de
     * atingimento. A meta é mensal: o mês de data_inicio entra inteiro, então num mês ainda em curso o
     * atingimento é parcial. tipo: geral, produto, departamento ou secao (os três últimos exigem codigo).
     *
     * @param  string  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $origem  vendedor | equipe (padrão vendedor)
     * @param  int|null  $codusur  Vendedor (origem=vendedor)
     * @param  int|null  $codsupervisor  Supervisor (origem=equipe)
     * @param  string|null  $tipo  geral | produto | departamento | secao (padrão geral)
     * @param  int|null  $codigo  Código do produto, departamento ou seção
     */
    #[McpTool(name: 'meta')]
    public function meta(
        string $data_inicio,
        string $data_fim,
        #[Schema(enum: ['vendedor', 'equipe'])] ?string $origem = null,
        ?int $codusur = null,
        ?int $codsupervisor = null,
        #[Schema(enum: ['geral', 'produto', 'departamento', 'secao'])] ?string $tipo = null,
        ?int $codigo = null,
    ): array {
        $periodo = A::periodo($data_inicio, $data_fim);
        $origem = A::origem($origem, $codusur, $codsupervisor, 'vendedor');
        if ($origem['origem'] === 'empresa') {
            throw new InvalidArgumentException('meta é por vendedor ou equipe. Use origem=vendedor ou origem=equipe.');
        }
        $tipo = $tipo ?: 'geral';
        $nivel = A::nivel($tipo === 'geral' ? 'geral' : $tipo, $codigo);
        $tipometa = ['geral' => 'M', 'produto' => 'P', 'departamento' => 'D', 'secao' => 'S'][$tipo];

        $meses = $this->winthor->linhas('meta_previsto', $periodo + $origem + [
            'tipometa' => $tipometa, 'codigo' => $tipo === 'geral' ? null : $codigo,
        ]);
        $realizado = $this->totais($periodo + $origem + $nivel + ['codcli' => null]);
        $previsto = A::valor(array_sum(array_column($meses, 'valor_previsto')));
        $positivacaoPrevista = (int) array_sum(array_column($meses, 'positivacao_prevista'));

        return [
            'periodo' => $periodo,
            'filtros' => $this->filtros($origem, $nivel),
            'meta' => [
                'valor' => $previsto,
                'quantidade' => (float) array_sum(array_column($meses, 'quantidade_prevista')),
                'positivacao' => $positivacaoPrevista,
                'meses' => array_map(fn ($m) => ['mes' => $m['mes'], 'valor' => A::valor($m['valor_previsto']), 'vendedores' => (int) $m['vendedores']], $meses),
            ],
            'realizado' => [
                'faturamento_liquido' => $realizado['faturamento_liquido'],
                'quantidade' => $realizado['quantidade'],
                'clientes_positivados' => $realizado['clientes_positivados'],
            ],
            'atingimento_percentual' => A::percentual($realizado['faturamento_liquido'], $previsto),
            'atingimento_positivacao_percentual' => A::percentual($realizado['clientes_positivados'], $positivacaoPrevista),
            'aviso' => $meses ? null : 'Nenhuma meta cadastrada no Winthor para esse filtro e período.',
        ];
    }

    /** Uma linha de faturamento.sql já com líquido, lucro e percentuais. */
    private function totais(array $filtros): array
    {
        $l = $this->winthor->linhas('faturamento', $filtros)[0] ?? [];

        return $this->indicadores($l) + [
            'bonificacao' => A::valor($l['bonificacao'] ?? 0),
            'clientes_positivados' => (int) ($l['clientes_positivados'] ?? 0),
        ];
    }

    private function indicadores(array $l): array
    {
        $bruto = A::valor($l['faturamento_bruto'] ?? 0);
        $devolucao = A::valor($l['devolucao'] ?? 0);
        $liquido = A::valor($bruto - $devolucao);
        $custo = A::valor($l['custo'] ?? 0);
        $lucro = A::valor($liquido - $custo);

        return [
            'faturamento_bruto' => $bruto,
            'devolucao' => $devolucao,
            'percentual_devolucao' => A::percentual($devolucao, $bruto),
            'faturamento_liquido' => $liquido,
            'quantidade' => (float) ($l['quantidade'] ?? 0),
            'mix' => (int) ($l['mix'] ?? 0),
            'notas' => (int) ($l['notas'] ?? 0),
            'custo' => $custo,
            'lucro' => $lucro,
            'percentual_lucro' => A::percentual($lucro, $bruto),
        ];
    }

    private function filtros(array $origem, array $nivel): array
    {
        return array_filter($origem + $nivel, fn ($v) => $v !== null);
    }
}
