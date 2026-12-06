<?php

namespace App\Mcp\Estoque;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\ConsultaWinthor;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/**
 * Estoque (rotina 105): PCEST por produto e filial, com custo financeiro e preço da região. Sem
 * codfilial, soma as filiais de MCP_ESTOQUE_FILIAIS (vazio = todas); sem numregiao, o preço é da
 * região MCP_REGIAO_PRECO. Valor a custo e a preço contam só o estoque positivo.
 */
class EstoqueTools
{
    private const SITUACOES = ['todos', 'com_estoque', 'sem_estoque', 'negativo'];

    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Estoque de produtos por filial: disponível, reservado, bloqueado, pendente de entrada, custo
     * financeiro, preço da região, valor a custo e a preço, última entrada e saída. Busca por código,
     * código de barras, código de fábrica ou parte da descrição; ou filtra por departamento, seção e
     * fornecedor. Paginado.
     *
     * @param  string|null  $termo  Código, código de barras, código de fábrica ou parte da descrição (mínimo 3)
     * @param  string|null  $codfilial  Filial (sem ela, as filiais padrão da empresa)
     * @param  int|null  $numregiao  Região de preço (sem ela, a padrão da empresa)
     * @param  int|null  $codepto  Departamento
     * @param  int|null  $codsec  Seção
     * @param  int|null  $codfornec  Fornecedor
     * @param  string|null  $situacao  todos (padrão), com_estoque, sem_estoque (zero ou negativo) ou negativo
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 50)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'estoque_produto')]
    public function produto(
        ?string $termo = null,
        ?string $codfilial = null,
        ?int $numregiao = null,
        ?int $codepto = null,
        ?int $codsec = null,
        ?int $codfornec = null,
        #[Schema(enum: self::SITUACOES)] ?string $situacao = null,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $busca = ['codigo' => null, 'termo_exato' => null, 'termo_like' => null];
        if (filled($termo)) {
            $texto = A::termo($termo);
            $busca = [
                'codigo' => ctype_digit($texto) && strlen($texto) <= 9 ? (int) $texto : null,
                'termo_exato' => $texto,
                'termo_like' => '%'.$texto.'%',
            ];
        }
        $p = A::paginacao($limite, $pagina, 50);
        $linhas = $this->winthor->linhas('estoque_produto', $busca + $this->filtros($codfilial, $numregiao, $codepto, $codsec, $codfornec, $situacao) + [
            'pular' => $p['offset'],
            'limite' => $p['limite'],
        ]);

        return [
            'paginacao' => A::blocoPaginacao($p, (int) ($linhas[0]['total_linhas'] ?? 0), count($linhas)),
            'itens' => array_map(fn ($l) => [
                'codprod' => (int) $l['codprod'],
                'descricao' => A::texto($l['descricao']),
                'codigo_barras' => A::texto($l['codigo_barras']),
                'codigo_fabrica' => A::texto($l['codigo_fabrica']),
                'codepto' => A::inteiro($l['codepto']),
                'departamento' => A::texto($l['departamento']),
                'codsec' => A::inteiro($l['codsec']),
                'secao' => A::texto($l['secao']),
                'codfornec' => A::inteiro($l['codfornec']),
                'fornecedor' => A::texto($l['fornecedor']),
                'codfilial' => A::texto($l['codfilial']),
                'estoque' => (float) $l['estoque'],
                'disponivel' => (float) $l['disponivel'],
                'reservado' => (float) $l['reservado'],
                'bloqueado' => (float) $l['bloqueado'],
                'pendente' => (float) $l['pendente'],
                'custo' => $l['custo'] === null ? null : round((float) $l['custo'], 4),
                'preco' => $l['preco'] === null ? null : A::valor($l['preco']),
                'valor_custo' => A::valor($l['valor_custo']),
                'valor_venda' => $l['valor_venda'] === null ? null : A::valor($l['valor_venda']),
                'ultima_entrada' => A::dia($l['ultima_entrada']),
                'ultima_saida' => A::dia($l['ultima_saida']),
            ], $linhas),
        ];
    }

    /**
     * Estoque somado por filial, departamento (padrão), seção, fornecedor ou produto, do maior valor a
     * custo para o menor: produtos, com estoque, negativos, quantidade, valor a custo, valor a preço de
     * venda e margem potencial. sem_preco conta produtos com estoque e sem preço na região.
     *
     * @param  string|null  $agrupar_por  filial, departamento (padrão), secao, fornecedor ou produto
     * @param  string|null  $codfilial  Filial (sem ela, as filiais padrão da empresa)
     * @param  int|null  $numregiao  Região de preço (sem ela, a padrão da empresa)
     * @param  int|null  $codepto  Departamento
     * @param  int|null  $codsec  Seção
     * @param  int|null  $codfornec  Fornecedor
     * @param  string|null  $situacao  todos (padrão), com_estoque, sem_estoque ou negativo
     * @param  int|null  $limite  Máximo de grupos (1–200, padrão 30)
     */
    #[McpTool(name: 'estoque_resumo')]
    public function resumo(
        #[Schema(enum: ['filial', 'departamento', 'secao', 'fornecedor', 'produto'])] ?string $agrupar_por = null,
        ?string $codfilial = null,
        ?int $numregiao = null,
        ?int $codepto = null,
        ?int $codsec = null,
        ?int $codfornec = null,
        #[Schema(enum: self::SITUACOES)] ?string $situacao = null,
        ?int $limite = null,
    ): array {
        $agrupar = A::opcao($agrupar_por, ['filial', 'departamento', 'secao', 'fornecedor', 'produto'], 'agrupar_por', 'departamento');
        $filtros = $this->filtros($codfilial, $numregiao, $codepto, $codsec, $codfornec, $situacao);
        $linhas = $this->winthor->linhas('estoque_resumo', $filtros + ['agrupar_por' => $agrupar, 'limite' => A::limite($limite, 30)]);

        $custo = A::valor($linhas[0]['total_valor_custo'] ?? 0);
        $venda = A::valor($linhas[0]['total_valor_venda'] ?? 0);

        return [
            'agrupar_por' => $agrupar,
            'filiais' => $filtros['filiais'],
            'numregiao' => $filtros['numregiao'],
            'total' => [
                'grupos' => (int) ($linhas[0]['total_grupos'] ?? 0),
                'valor_custo' => $custo,
                'valor_venda' => $venda,
                'margem_potencial' => round($venda - $custo, 2),
                'percentual_margem' => A::percentual($venda - $custo, $venda),
            ],
            'grupos' => array_map(function ($l) {
                $custo = A::valor($l['valor_custo']);
                $venda = A::valor($l['valor_venda']);

                return [
                    'codigo' => A::texto($l['codigo']),
                    'nome' => A::texto($l['nome']),
                    'produtos' => (int) $l['produtos'],
                    'com_estoque' => (int) $l['com_estoque'],
                    'negativos' => (int) $l['negativos'],
                    'sem_preco' => (int) $l['sem_preco'],
                    'estoque' => (float) $l['estoque'],
                    'disponivel' => (float) $l['disponivel'],
                    'valor_custo' => $custo,
                    'valor_venda' => $venda,
                    'margem_potencial' => round($venda - $custo, 2),
                    'percentual_margem' => A::percentual($venda - $custo, $venda),
                ];
            }, $linhas),
        ];
    }

    /** Filtros comuns, com as filiais e a região padrão da empresa (config mcp.cliente). */
    private function filtros(?string $codfilial, ?int $numregiao, ?int $codepto, ?int $codsec, ?int $codfornec, ?string $situacao): array
    {
        $filiais = filled($codfilial) ? trim($codfilial) : implode(',', config('mcp.cliente.estoque_filiais', []));
        $regiao = $numregiao ?? config('mcp.cliente.regiao_preco');

        return [
            'filiais' => $filiais === '' ? null : $filiais,
            'numregiao' => filled($regiao) ? (int) $regiao : null,
            'codepto' => $codepto,
            'codsec' => $codsec,
            'codfornec' => $codfornec,
            'situacao' => A::opcao($situacao, self::SITUACOES, 'situacao', 'todos'),
        ];
    }
}
