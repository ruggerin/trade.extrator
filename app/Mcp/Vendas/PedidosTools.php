<?php

namespace App\Mcp\Vendas;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\ConsultaWinthor;
use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/** Pedidos de venda (PCPEDC) por status e a linha do tempo de um pedido. */
class PedidosTools
{
    public const STATUS = [
        'L' => 'Liberado',
        'M' => 'Montado',
        'B' => 'Bloqueado',
        'P' => 'Pendente',
        'F' => 'Faturado (carga aberta)',
        'E' => 'Entregue (carga fechada)',
        'C' => 'Cancelado',
    ];

    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Quantidade e valor de pedidos de venda por status no período de emissão: Liberado (L), Montado
     * (M), Bloqueado (B), Pendente (P), Faturado (F, carga ainda aberta) e Entregue (E, faturado com a
     * carga fechada). Cancelados ficam fora. Use para totais; a lista pedido a pedido é
     * pedidos_status_listar. codsupervisor é o supervisor gravado no pedido.
     *
     * @param  string  $data_inicio  Início do período (data de emissão, AAAA-MM-DD)
     * @param  string  $data_fim  Fim do período (data de emissão, AAAA-MM-DD)
     * @param  int|null  $codsupervisor  Supervisor gravado no pedido
     * @param  int|null  $codusur  Vendedor (RCA)
     */
    #[McpTool(name: 'pedidos_status_resumo')]
    public function resumo(string $data_inicio, string $data_fim, ?int $codsupervisor = null, ?int $codusur = null): array
    {
        $periodo = A::periodo($data_inicio, $data_fim);
        $linhas = $this->winthor->linhas('pedidos_status_resumo', $periodo + ['codsupervisor' => $codsupervisor, 'codusur' => $codusur]);

        return [
            'periodo' => $periodo,
            'total' => ['pedidos' => (int) array_sum(array_column($linhas, 'pedidos')), 'valor' => A::valor(array_sum(array_column($linhas, 'valor')))],
            'por_status' => array_map(fn ($l) => [
                'status' => $l['status'],
                'descricao' => self::STATUS[$l['status']] ?? $l['status'],
                'pedidos' => (int) $l['pedidos'],
                'valor' => A::valor($l['valor']),
                'clientes' => (int) $l['clientes'],
            ], $linhas),
        ];
    }

    /**
     * Lista pedidos de venda emitidos no período, com cliente, vendedor, valor, plano de pagamento e as
     * datas de emissão, montagem da carga, faturamento e fechamento. status filtra L (liberado), M
     * (montado), B (bloqueado), P (pendente), F (faturado, carga aberta) ou E (entregue, carga fechada);
     * sem status, devolve todos menos os cancelados. Para um pedido só, use pedido_linha_do_tempo.
     *
     * @param  string  $data_inicio  Início do período (data de emissão, AAAA-MM-DD)
     * @param  string  $data_fim  Fim do período (data de emissão, AAAA-MM-DD)
     * @param  int|null  $codsupervisor  Supervisor gravado no pedido
     * @param  int|null  $codusur  Vendedor (RCA)
     * @param  string|null  $status  L, M, B, P, F ou E
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 50)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'pedidos_status_listar')]
    public function listar(
        string $data_inicio,
        string $data_fim,
        ?int $codsupervisor = null,
        ?int $codusur = null,
        #[Schema(enum: ['L', 'M', 'B', 'P', 'F', 'E'])] ?string $status = null,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $periodo = A::periodo($data_inicio, $data_fim);
        $status = filled($status) ? mb_strtoupper(trim($status)) : null;
        if ($status !== null && ! in_array($status, ['L', 'M', 'B', 'P', 'F', 'E'], true)) {
            throw new InvalidArgumentException("status inválido: {$status}. Use L, M, B, P, F ou E.");
        }
        $p = A::paginacao($limite, $pagina, 50);
        $linhas = $this->winthor->linhas('pedidos_status_listar', $periodo + [
            'codsupervisor' => $codsupervisor, 'codusur' => $codusur, 'status' => $status,
            'pular' => $p['offset'], 'limite' => $p['limite'],
        ]);

        return [
            'periodo' => $periodo,
            'paginacao' => A::blocoPaginacao($p, (int) ($linhas[0]['total_linhas'] ?? 0), count($linhas)),
            'pedidos' => array_map(fn ($l) => $this->pedido($l), $linhas),
        ];
    }

    /**
     * Um pedido de venda (numped) com o status e as quatro etapas: emissão, montagem da carga,
     * faturamento e fechamento da carga. Entregue significa faturado com a carga fechada. Etapa ainda
     * não alcançada volta com data nula.
     *
     * @param  int  $numped  Número do pedido de venda
     */
    #[McpTool(name: 'pedido_linha_do_tempo')]
    public function linhaDoTempo(int $numped): array
    {
        $l = $this->winthor->linhas('pedido_linha_do_tempo', ['numped' => $numped])[0]
            ?? throw new InvalidArgumentException("Pedido {$numped} não encontrado.");
        $bloqueado = $l['status'] === 'B';

        return $this->pedido($l) + [
            'codfilial' => A::texto($l['codfilial']),
            'supervisor' => A::texto($l['supervisor']),
            'valor_digitado' => A::valor($l['valor_digitado']),
            'valor_atendido' => A::valor($l['valor_atendido']),
            'previsao_entrega' => A::dia($l['previsao_entrega']),
            'etapas' => [
                ['etapa' => 'emissao', 'data' => A::dia($l['emitido_em'])],
                ['etapa' => 'montagem_carga', 'data' => A::dia($l['montado_em']), 'situacao' => $bloqueado ? 'bloqueado' : null],
                ['etapa' => 'faturamento', 'data' => A::dia($l['faturado_em'])],
                ['etapa' => 'fechamento_carga', 'data' => A::dia($l['fechado_em'])],
            ],
        ];
    }

    private function pedido(array $l): array
    {
        return [
            'numped' => (int) $l['numped'],
            'status' => $l['status'],
            'descricao_status' => self::STATUS[$l['status']] ?? $l['status'],
            'codcli' => A::inteiro($l['codcli']),
            'cliente' => A::texto($l['cliente']),
            'codusur' => A::inteiro($l['codusur']),
            'vendedor' => A::texto($l['vendedor']),
            'codsupervisor' => A::inteiro($l['codsupervisor']),
            'valor' => A::valor($l['valor'] ?? ($l['status'] === 'F' || $l['status'] === 'E' ? $l['valor_atendido'] : $l['valor_digitado'])),
            'plano_pagamento' => A::texto($l['plano_pagamento']),
            'bonificacao' => (int) $l['condvenda'] === 5,
            'emitido_em' => A::dia($l['emitido_em']),
            'montado_em' => A::dia($l['montado_em']),
            'faturado_em' => A::dia($l['faturado_em']),
            'fechado_em' => A::dia($l['fechado_em']),
            'numcar' => A::inteiro($l['numcar']) ?: null,
            'numnota' => A::inteiro($l['numnota']) ?: null,
        ];
    }
}
