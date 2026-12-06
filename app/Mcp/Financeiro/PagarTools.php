<?php

namespace App\Mcp\Financeiro;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\CacheMcp;
use App\Services\Mcp\ConsultaWinthor;
use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/**
 * Contas a pagar (PCLANC). Valor positivo = débito; negativo = crédito (estornos, juros/multas
 * recebidos, descontos obtidos). Cancelados e os grupos de controle de MCP_PAGAR_GRUPOS_FORA ficam fora.
 */
class PagarTools
{
    private const SITUACOES = ['aberto', 'vencido', 'pago', 'todos'];

    private const CAMPOS = ['dtvenc', 'dtpagto', 'dtemissao', 'dtcompetencia'];

    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Totais do contas a pagar agrupados por grupo de conta (padrão), conta, fornecedor, filial, banco,
     * semana ou mês. situacao: aberto (padrão, tudo que não foi pago), vencido, pago ou todos; pago e
     * todos exigem período, e semana/mês também. O período filtra por vencimento, ou por pagamento
     * quando situacao=pago (periodo_campo muda isso). a_pagar soma só valores positivos; créditos e
     * estornos vêm em creditos_estornos, e liquido = a_pagar + creditos_estornos. Cache de 10 minutos.
     *
     * @param  string|null  $agrupar_por  grupo (padrão), conta, fornecedor, filial, banco, semana ou mes
     * @param  string|null  $situacao  aberto (padrão), vencido, pago ou todos
     * @param  string|null  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string|null  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $periodo_campo  Data filtrada: dtvenc, dtpagto, dtemissao ou dtcompetencia
     * @param  int|null  $codgrupo  Grupo de conta
     * @param  string|null  $codfilial  Filial
     * @param  int|null  $limite  Máximo de grupos (1–200, padrão 30)
     */
    #[McpTool(name: 'pagar_resumo')]
    public function resumo(
        #[Schema(enum: ['grupo', 'conta', 'fornecedor', 'filial', 'banco', 'semana', 'mes'])] ?string $agrupar_por = null,
        #[Schema(enum: self::SITUACOES)] ?string $situacao = null,
        ?string $data_inicio = null,
        ?string $data_fim = null,
        #[Schema(enum: self::CAMPOS)] ?string $periodo_campo = null,
        ?int $codgrupo = null,
        ?string $codfilial = null,
        ?int $limite = null,
    ): array {
        $agrupar = A::opcao($agrupar_por, ['grupo', 'conta', 'fornecedor', 'filial', 'banco', 'semana', 'mes'], 'agrupar_por', 'grupo');
        $filtro = $this->filtro($situacao, $periodo_campo, $data_inicio, $data_fim);
        if (in_array($agrupar, ['semana', 'mes'], true) && $filtro['data_inicio'] === null) {
            throw new InvalidArgumentException("agrupar_por={$agrupar} precisa de período (data_inicio e data_fim).");
        }
        $parametros = $filtro + [
            'agrupar_por' => $agrupar,
            'codgrupo' => $codgrupo,
            'codfilial' => A::texto($codfilial),
            'grupos_fora' => $this->gruposFora(),
            'limite' => A::limite($limite, 30),
        ];

        return CacheMcp::guardado('pagar_resumo', $parametros, function () use ($parametros, $filtro, $agrupar) {
            $linhas = $this->winthor->linhas('pagar_resumo', $parametros);
            $l = $linhas[0] ?? [];
            $aPagar = A::valor($l['total_a_pagar'] ?? 0);
            $creditos = A::valor($l['total_creditos'] ?? 0);

            return [
                'agrupar_por' => $agrupar,
                'filtro' => $filtro,
                'total' => [
                    'grupos' => (int) ($l['total_grupos'] ?? 0),
                    'lancamentos' => (int) ($l['total_lancamentos'] ?? 0),
                    'a_pagar' => $aPagar,
                    'creditos_estornos' => $creditos,
                    'liquido' => round($aPagar + $creditos, 2),
                    'vencido' => A::valor($l['total_vencido'] ?? 0),
                ],
                'grupos' => array_map(fn ($g) => [
                    'codigo' => A::texto($g['codigo']),
                    'nome' => A::texto($g['nome']),
                    'lancamentos' => (int) $g['lancamentos'],
                    'a_pagar' => A::valor($g['a_pagar']),
                    'creditos_estornos' => A::valor($g['creditos']),
                    'liquido' => round(A::valor($g['a_pagar']) + A::valor($g['creditos']), 2),
                    'vencido' => A::valor($g['vencido']),
                ], $linhas),
            ];
        });
    }

    /**
     * Lista lançamentos do contas a pagar com fornecedor/parceiro, conta, grupo, histórico,
     * vencimento, pagamento e banco. situacao: aberto (padrão), vencido, pago ou todos (pago e todos
     * exigem período). tipo: debitos (padrão, o que se paga), creditos (estornos, juros/multas
     * recebidos, descontos obtidos) ou todos. Retorna totais e a lista paginada.
     *
     * @param  string|null  $situacao  aberto (padrão), vencido, pago ou todos
     * @param  string|null  $tipo  debitos (padrão), creditos ou todos
     * @param  string|null  $data_inicio  Início do período (AAAA-MM-DD)
     * @param  string|null  $data_fim  Fim do período (AAAA-MM-DD)
     * @param  string|null  $periodo_campo  Data filtrada (padrão: vencimento; pagamento quando situacao=pago)
     * @param  string|null  $fornecedor  Parte do nome do fornecedor/parceiro
     * @param  int|null  $codfornec  Código do fornecedor/parceiro
     * @param  int|null  $codgrupo  Grupo de conta
     * @param  int|null  $codconta  Conta
     * @param  string|null  $codfilial  Filial
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 50)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'pagar_lancamentos')]
    public function lancamentos(
        #[Schema(enum: self::SITUACOES)] ?string $situacao = null,
        #[Schema(enum: ['debitos', 'creditos', 'todos'])] ?string $tipo = null,
        ?string $data_inicio = null,
        ?string $data_fim = null,
        #[Schema(enum: self::CAMPOS)] ?string $periodo_campo = null,
        ?string $fornecedor = null,
        ?int $codfornec = null,
        ?int $codgrupo = null,
        ?int $codconta = null,
        ?string $codfilial = null,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $filtro = $this->filtro($situacao, $periodo_campo, $data_inicio, $data_fim);
        $tipo = A::opcao($tipo, ['debitos', 'creditos', 'todos'], 'tipo', 'debitos');
        $p = A::paginacao($limite, $pagina, 50);
        $linhas = $this->winthor->linhas('pagar_lancamentos', $filtro + [
            'tipo' => $tipo,
            'fornecedor' => filled($fornecedor) ? '%'.A::termo($fornecedor).'%' : null,
            'codfornec' => $codfornec,
            'codgrupo' => $codgrupo,
            'codconta' => $codconta,
            'codfilial' => A::texto($codfilial),
            'grupos_fora' => $this->gruposFora(),
            'pular' => $p['offset'],
            'limite' => $p['limite'],
        ]);
        $l = $linhas[0] ?? [];
        $debitos = A::valor($l['total_debitos'] ?? 0);
        $creditos = A::valor($l['total_creditos'] ?? 0);

        return [
            'filtro' => $filtro + ['tipo' => $tipo],
            'totais' => ['lancamentos' => (int) ($l['total_linhas'] ?? 0), 'debitos' => $debitos, 'creditos_estornos' => $creditos, 'liquido' => round($debitos + $creditos, 2)],
            'paginacao' => A::blocoPaginacao($p, (int) ($l['total_linhas'] ?? 0), count($linhas)),
            'lancamentos' => array_map(fn ($x) => [
                'recnum' => A::inteiro($x['recnum']),
                'codfilial' => A::texto($x['codfilial']),
                'codconta' => A::inteiro($x['codconta']),
                'conta' => A::texto($x['conta']),
                'codgrupo' => A::inteiro($x['codgrupo']),
                'grupo' => A::texto($x['grupo']),
                'tipo_parceiro' => A::texto($x['tipoparceiro']),
                'codfornec' => A::inteiro($x['codfornec']),
                'parceiro' => A::texto($x['parceiro']),
                'historico' => A::texto($x['historico']),
                'nota' => A::texto($x['numnota']),
                'duplicata' => A::texto($x['duplic']),
                'emissao' => A::dia($x['dtemissao']),
                'vencimento' => A::dia($x['dtvenc']),
                'pagamento' => A::dia($x['dtpagto']),
                'competencia' => A::dia($x['dtcompetencia']),
                'valor' => A::valor($x['valor']),
                'valor_pago' => $x['valor_pago'] === null ? null : A::valor($x['valor_pago']),
                'codbanco' => A::inteiro($x['codbanco']),
                'banco' => A::texto($x['banco']),
                'dias_atraso' => (int) $x['dias_atraso'],
            ], $linhas),
        ];
    }

    /**
     * situacao + período: pago e todos exigem período; o campo padrão é o vencimento, ou o pagamento
     * quando situacao=pago.
     */
    private function filtro(?string $situacao, ?string $campo, ?string $inicio, ?string $fim): array
    {
        $situacao = A::opcao($situacao, self::SITUACOES, 'situacao', 'aberto');
        $campo = A::opcao($campo, self::CAMPOS, 'periodo_campo', $situacao === 'pago' ? 'dtpagto' : 'dtvenc');
        $periodo = filled($inicio) || filled($fim) ? A::periodo($inicio, $fim) : null;
        if ($periodo === null && in_array($situacao, ['pago', 'todos'], true)) {
            throw new InvalidArgumentException("situacao={$situacao} precisa de período (data_inicio e data_fim). Para períodos relativos, chame calcular_periodo antes.");
        }

        return ['situacao' => $situacao, 'periodo_campo' => $campo, 'data_inicio' => $periodo['data_inicio'] ?? null, 'data_fim' => $periodo['data_fim'] ?? null];
    }

    private function gruposFora(): ?string
    {
        $grupos = implode(',', config('mcp.cliente.pagar_grupos_fora', []));

        return $grupos === '' ? null : $grupos;
    }
}
