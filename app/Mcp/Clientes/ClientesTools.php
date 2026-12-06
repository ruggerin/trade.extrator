<?php

namespace App\Mcp\Clientes;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\ConsultaWinthor;
use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/** Cadastro e carteira de clientes (PCCLIENT), posição financeira e mix. SQL em resources/sql/winthor/mcp. */
class ClientesTools
{
    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Localiza clientes por código (codcli), CPF/CNPJ (com ou sem pontuação) ou parte do nome, razão
     * social ou fantasia. Devolve uma lista resumida; use cliente_detalhe com o codcli para o cadastro
     * completo. Clientes excluídos ficam fora, salvo incluir_excluidos=true.
     *
     * @param  string  $termo  Código, CPF/CNPJ ou parte do nome (mínimo 3 letras)
     * @param  bool  $incluir_excluidos  Incluir clientes excluídos (padrão: false)
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 20)
     */
    #[McpTool(name: 'cliente_buscar')]
    public function buscar(string $termo, bool $incluir_excluidos = false, ?int $limite = null): array
    {
        $digitos = preg_replace('/\D/', '', $termo);
        $soNumero = preg_match('/^[\d.\-\/\s]+$/', trim($termo)) === 1 && $digitos !== '';
        $parametros = [
            'codcli' => $soNumero && strlen($digitos) <= 9 ? (int) $digitos : null,
            'documento' => $soNumero && strlen($digitos) >= 11 ? $digitos : null,
            'nome' => $soNumero ? null : '%'.A::termo($termo).'%',
            'incluir_excluidos' => $incluir_excluidos ? 1 : 0,
            'limite' => A::limite($limite, 20),
        ];
        $linhas = $this->winthor->linhas('cliente_buscar', $parametros);

        return ['total' => count($linhas), 'clientes' => array_map(fn ($l) => [
            'codcli' => (int) $l['codcli'],
            'cliente' => A::texto($l['cliente']),
            'fantasia' => A::texto($l['fantasia']),
            'cnpj' => A::texto($l['cnpj']),
            'municipio' => A::texto($l['municipio']),
            'uf' => A::texto($l['uf']),
            'codusur' => A::inteiro($l['codusur']),
            'vendedor' => A::texto($l['vendedor']),
            'bloqueado' => $l['bloqueado'] === 'S',
            'ultima_compra' => A::dia($l['ultima_compra']),
            'excluido' => $l['excluido_em'] !== null,
        ], $linhas)];
    }

    /**
     * Cadastro completo de um cliente: dados fiscais, endereço, contatos, vendedores, supervisor, praça,
     * ramo de atividade, cobrança, plano de pagamento, limite de crédito, bloqueio, datas e observações.
     *
     * @param  int  $codcli  Código do cliente (use cliente_buscar para descobrir)
     */
    #[McpTool(name: 'cliente_detalhe')]
    public function detalhe(int $codcli): array
    {
        $l = $this->winthor->linhas('cliente_detalhe', ['codcli' => $codcli])[0]
            ?? throw new InvalidArgumentException("Cliente {$codcli} não encontrado.");

        $saida = [];
        foreach ($l as $campo => $valor) {
            $saida[$campo] = match (true) {
                str_ends_with($campo, '_em') || $campo === 'ultima_compra' => A::dia($valor),
                $campo === 'bloqueado' => $valor === 'S',
                $campo === 'limite_credito' => A::valor($valor),
                in_array($campo, ['codcli', 'codusur1', 'codusur2', 'codsupervisor', 'codpraca', 'regiao', 'codplpag', 'codrede'], true) => A::inteiro($valor),
                default => A::texto($valor),
            };
        }
        $saida['excluido'] = $saida['excluido_em'] !== null;

        return $saida;
    }

    /**
     * Lista clientes da carteira com filtros: vendedor (codusur, vendedor 1 ou 2 do cliente), supervisor,
     * praça, município, bloqueados, sem compra há N dias e cadastrados desde uma data. Paginado; o campo
     * paginacao.total traz o total encontrado.
     *
     * @param  int|null  $codusur  Vendedor (RCA): vendedor 1 ou 2 do cliente
     * @param  int|null  $codsupervisor  Supervisor do vendedor principal
     * @param  int|null  $codpraca  Código da praça
     * @param  string|null  $municipio  Parte do nome do município
     * @param  bool|null  $bloqueado  true = só bloqueados; false = só desbloqueados
     * @param  int|null  $sem_compra_dias  Sem compra há mais de N dias (ou nunca compraram)
     * @param  string|null  $cadastrados_desde  Cadastrados a partir de (AAAA-MM-DD)
     * @param  bool  $incluir_excluidos  Incluir excluídos (padrão: false)
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 50)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'clientes_listar')]
    public function listar(
        ?int $codusur = null,
        ?int $codsupervisor = null,
        ?int $codpraca = null,
        ?string $municipio = null,
        ?bool $bloqueado = null,
        ?int $sem_compra_dias = null,
        ?string $cadastrados_desde = null,
        bool $incluir_excluidos = false,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $p = A::paginacao($limite, $pagina, 50);
        $linhas = $this->winthor->linhas('clientes_listar', [
            'codusur' => $codusur,
            'codsupervisor' => $codsupervisor,
            'codpraca' => $codpraca,
            'municipio' => filled($municipio) ? '%'.A::termo($municipio, 2).'%' : null,
            'bloqueado' => $bloqueado === null ? null : ($bloqueado ? 'S' : 'N'),
            'sem_compra_dias' => $sem_compra_dias !== null ? max(0, $sem_compra_dias) : null,
            'cadastrados_desde' => A::data($cadastrados_desde, 'cadastrados_desde'),
            'incluir_excluidos' => $incluir_excluidos ? 1 : 0,
            'pular' => $p['offset'],
            'limite' => $p['limite'],
        ]);

        return [
            'paginacao' => A::blocoPaginacao($p, (int) ($linhas[0]['total_linhas'] ?? 0), count($linhas)),
            'clientes' => array_map(fn ($l) => [
                'codcli' => (int) $l['codcli'],
                'cliente' => A::texto($l['cliente']),
                'fantasia' => A::texto($l['fantasia']),
                'municipio' => A::texto($l['municipio']),
                'uf' => A::texto($l['uf']),
                'codusur' => A::inteiro($l['codusur']),
                'vendedor' => A::texto($l['vendedor']),
                'codpraca' => A::inteiro($l['codpraca']),
                'praca' => A::texto($l['praca']),
                'bloqueado' => $l['bloqueado'] === 'S',
                'limite_credito' => A::valor($l['limite_credito']),
                'cadastrado_em' => A::dia($l['cadastrado_em']),
                'ultima_compra' => A::dia($l['ultima_compra']),
            ], $linhas),
        ];
    }

    /**
     * Resumo financeiro de um cliente: limite de crédito, total em aberto, total vencido, limite
     * disponível (limite menos títulos em aberto; o Winthor ainda desconta pedidos não faturados), maior
     * atraso em dias, próximo vencimento e bloqueio.
     *
     * @param  int  $codcli  Código do cliente
     */
    #[McpTool(name: 'cliente_posicao_financeira')]
    public function posicaoFinanceira(int $codcli): array
    {
        $l = $this->winthor->linhas('cliente_posicao_financeira', ['codcli' => $codcli])[0]
            ?? throw new InvalidArgumentException("Cliente {$codcli} não encontrado.");
        $limite = A::valor($l['limite_credito']);
        $aberto = A::valor($l['em_aberto']);

        return [
            'codcli' => (int) $l['codcli'],
            'cliente' => A::texto($l['cliente']),
            'limite_credito' => $limite,
            'em_aberto' => $aberto,
            'vencido' => A::valor($l['vencido']),
            'a_vencer' => A::valor($aberto - (float) $l['vencido']),
            'limite_disponivel' => A::valor($limite - $aberto),
            'titulos' => (int) $l['titulos'],
            'titulos_vencidos' => (int) $l['titulos_vencidos'],
            'maior_atraso_dias' => A::inteiro($l['maior_atraso_dias']),
            'proximo_vencimento' => A::dia($l['proximo_vencimento']),
            'bloqueado' => $l['bloqueado'] === 'S',
        ];
    }

    /**
     * Produtos distintos que o cliente comprou nos últimos N dias (padrão 180), com quantidade, valor,
     * número de notas, departamento e primeira e última compra no período. Só venda efetiva, sem
     * cancelamento: devolução e bonificação não entram. Paginado.
     *
     * @param  int  $codcli  Código do cliente (use cliente_buscar para descobrir)
     * @param  int|null  $dias  Janela em dias até hoje (padrão 180, máximo 366)
     * @param  string|null  $ordenar_por  Ordem (padrão valor_total)
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 50)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'cliente_mix')]
    public function mix(
        int $codcli,
        ?int $dias = null,
        #[Schema(enum: ['valor_total', 'quantidade', 'ultima_compra', 'primeira_compra'])]
        ?string $ordenar_por = null,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $p = A::paginacao($limite, $pagina, 50);
        $dias = max(1, min(A::JANELA_MAXIMA_DIAS, $dias ?? 180));
        $linhas = $this->winthor->linhas('cliente_mix', [
            'codcli' => $codcli, 'dias' => $dias, 'ordenar' => $ordenar_por ?? 'valor_total',
            'pular' => $p['offset'], 'limite' => $p['limite'],
        ]);

        return [
            'codcli' => $codcli,
            'dias' => $dias,
            'paginacao' => A::blocoPaginacao($p, (int) ($linhas[0]['total_linhas'] ?? 0), count($linhas)),
            'produtos' => array_map(fn ($l) => [
                'codprod' => (int) $l['codprod'],
                'produto' => A::texto($l['produto']),
                'departamento' => A::texto($l['departamento']),
                'quantidade' => (float) $l['quantidade'],
                'valor_total' => A::valor($l['valor_total']),
                'notas' => (int) $l['notas'],
                'primeira_compra' => A::dia($l['primeira_compra']),
                'ultima_compra' => A::dia($l['ultima_compra']),
            ], $linhas),
        ];
    }
}
