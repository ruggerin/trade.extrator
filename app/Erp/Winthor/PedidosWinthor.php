<?php

namespace App\Erp\Winthor;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Pedido de venda do Horus na fila de força de vendas do Winthor (docs/124 §2.9 no repositório do
 * Horus): cabeçalho na PCPEDCFV e itens na PCPEDIFV com IMPORTADO = 1. A rotina de importação do
 * Winthor processa a fila sozinha; ninguém grava na PCPEDC. É o que o ImportaFácil já faz nesta
 * base (C:\Projetos\inbounddoc).
 *
 * A chave na fila é NUMPEDRCA + CGCCLI: NUMPEDRCA é o `numero` do pedido no Horus, igual no
 * reenvio. Por isso gravar de novo é seguro.
 *
 * Ainda a conferir na base (docs/124 §2.9): colunas obrigatórias desta versão, CONDVENDA (aqui o
 * tipo de venda do pedido, 1 sem ele), desconto e embalagem na PCPEDIFV.
 */
class PedidosWinthor
{
    /** PCPEDCFV.IMPORTADO */
    public const PENDENTE = 1;

    public const PROCESSANDO = 2;

    public const REJEITADO = 3;

    public const LIBERADO = 4;

    public const EXCLUIDO = 9;

    /**
     * @param  list<int>  $importadoOk  IMPORTADO que, com NUMPED preenchido, quer dizer "virou pedido
     *                                  no Winthor". Na Via Certa é 4 (liberado); na Boa Mesa a rotina
     *                                  deixa 2 com NUMPED e nunca grava 4 (chamado #40).
     */
    public function __construct(
        private readonly string $conexao,
        private readonly string $filialPadrao,
        private readonly string $fuso,
        private readonly array $importadoOk = [self::LIBERADO],
    ) {}

    public static function daConfiguracao(): self
    {
        return new self(
            (string) config('extrator.pedidos_venda.conexao'),
            (string) config('extrator.erp.filial'),
            (string) config('app.timezone'),
            self::listaDeSituacoes(config('extrator.pedidos_venda.importado_ok')),
        );
    }

    /**
     * "2,4" (do .env) ou [2, 4] → [2, 4]. Vazio = só o liberado (4), o comportamento de antes.
     * Rejeitado e excluído nunca entram: têm retorno próprio.
     *
     * @return list<int>
     */
    public static function listaDeSituacoes(mixed $valor): array
    {
        $itens = is_array($valor) ? $valor : explode(',', (string) $valor);
        $lista = array_values(array_unique(array_map('intval', array_filter(array_map('trim', array_map('strval', $itens)), 'is_numeric'))));
        $lista = array_values(array_diff($lista, [self::REJEITADO, self::EXCLUIDO, self::PENDENTE]));

        return $lista ?: [self::LIBERADO];
    }

    /**
     * O pedido virou pedido no Winthor: situação configurada como importada e NUMPED preenchido.
     * Sem NUMPED ainda está processando, qualquer que seja o IMPORTADO.
     *
     * @param  array{importado: int, numped: ?string}  $situacao
     */
    public function importado(array $situacao): bool
    {
        return filled($situacao['numped'] ?? null) && in_array((int) $situacao['importado'], $this->importadoOk, true);
    }

    /**
     * Linhas da PCPEDCFV e da PCPEDIFV para um pedido lido em `GET /pedidos-venda`.
     *
     * @param  array<string, mixed>  $pedido
     * @return array{cabecalho: array<string, mixed>, itens: list<array<string, mixed>>}
     *
     * @throws PedidoIncompleto com o que falta, para voltar ao Horus como ERRO
     */
    public function linhas(array $pedido): array
    {
        $faltando = [];
        $exigir = function (string $campo, string $nome) use ($pedido, &$faltando) {
            $valor = $pedido[$campo] ?? null;
            if ($valor === null || $valor === '') {
                $faltando[] = $nome;
            }

            return $valor;
        };

        $numero = $exigir('numero', 'número do pedido');
        $cnpj = $exigir('loja_cnpj', 'CNPJ da loja');
        $cliente = $exigir('loja_codigo_externo', 'código da loja');
        $rca = $exigir('vendedor_codigo_externo', 'código do vendedor');
        $itens = $pedido['itens'] ?? [];
        if (! $itens) {
            $faltando[] = 'itens';
        }
        foreach ($itens as $i => $item) {
            if (blank($item['codigo_externo_produto'] ?? null)) {
                $faltando[] = 'código do produto no item '.($i + 1);
            }
        }
        if ($faltando) {
            throw new PedidoIncompleto('Falta para gravar no Winthor: '.implode(', ', $faltando).'.');
        }

        $aprovado = isset($pedido['aprovado_em']) ? Carbon::parse($pedido['aprovado_em']) : Carbon::now();
        $data = $aprovado->setTimezone($this->fuso)->format('Y-m-d H:i:s');
        $chave = ['NUMPEDRCA' => (int) $numero, 'CGCCLI' => $cnpj, 'CODUSUR' => $rca, 'DTABERTURAPEDPALM' => $data];

        $cabecalho = $chave + [
            'CODCLI' => $cliente,
            'DTFECHAMENTOPEDPALM' => $data,
            'CODFILIAL' => $pedido['filial_codigo_externo'] ?? $this->filialPadrao,
            'CONDVENDA' => $pedido['tipo_venda_codigo_externo'] ?? 1,
            'ORIGEMPED' => 'F',
            'IMPORTADO' => self::PENDENTE,
        ];
        // Sem valor no Horus, a coluna fica de fora e o Winthor usa o padrão do cliente.
        foreach (['CODCOB' => 'cobranca_codigo_externo', 'CODPLPAG' => 'plano_pagamento_codigo_externo', 'NUMPEDCLI' => 'numero_pedido_cliente'] as $coluna => $campo) {
            if (filled($pedido[$campo] ?? null)) {
                $cabecalho[$coluna] = $pedido[$campo];
            }
        }

        // Quantidade e preço no Horus já são por unidade do produto; a embalagem só informa.
        $linhasItens = array_map(fn (array $item, int $i) => $chave + [
            'CODPROD' => $item['codigo_externo_produto'],
            'QT' => (float) $item['quantidade'],
            'PVENDA' => (float) $item['preco'],
            'NUMSEQ' => $i + 1,
            'USAUNIDADEMASTER' => 'N',
        ], $itens, array_keys($itens));

        return ['cabecalho' => $cabecalho, 'itens' => $linhasItens];
    }

    /**
     * Grava na fila. Já existe: não grava de novo (reenvio, ou retorno anterior que não chegou ao
     * Horus), salvo se o Winthor rejeitou. Rejeitado é trocado pelo pedido corrigido.
     *
     * @param  array{cabecalho: array<string, mixed>, itens: list<array<string, mixed>>}  $linhas
     * @return bool se gravou
     */
    public function gravar(array $linhas): bool
    {
        $numero = $linhas['cabecalho']['NUMPEDRCA'];
        $cnpj = $linhas['cabecalho']['CGCCLI'];

        return $this->banco()->transaction(function (ConnectionInterface $banco) use ($linhas, $numero, $cnpj) {
            $existente = $this->situacao($numero, $cnpj);
            if ($existente && (int) $existente['importado'] !== self::REJEITADO) {
                return false;
            }
            if ($existente) {
                $banco->table('PCPEDIFV')->where('NUMPEDRCA', $numero)->where('CGCCLI', $cnpj)->delete();
                $banco->table('PCPEDCFV')->where('NUMPEDRCA', $numero)->where('CGCCLI', $cnpj)->delete();
            }
            $banco->table('PCPEDCFV')->insert($linhas['cabecalho']);
            $banco->table('PCPEDIFV')->insert($linhas['itens']);

            return true;
        });
    }

    /**
     * Situação do pedido na fila: IMPORTADO, NUMPED (número do pedido no Winthor, depois de
     * liberado) e OBSERVACAO_PC (motivo da rejeição). Null se não está na fila.
     *
     * @return array{importado: int, numped: ?string, observacao: ?string}|null
     */
    public function situacao(int $numero, string $cnpj): ?array
    {
        $linha = $this->banco()->table('PCPEDCFV')
            ->where('NUMPEDRCA', $numero)->where('CGCCLI', $cnpj)
            ->select(['IMPORTADO', 'NUMPED', 'OBSERVACAO_PC'])
            ->first();
        if (! $linha) {
            return null;
        }
        $linha = array_change_key_case((array) $linha, CASE_LOWER);

        return [
            'importado' => (int) $linha['importado'],
            'numped' => filled($linha['numped'] ?? null) ? (string) $linha['numped'] : null,
            'observacao' => filled($linha['observacao_pc'] ?? null) ? trim((string) $linha['observacao_pc']) : null,
        ];
    }

    /** Posição do pedido liberado na PCPEDC (L, M, F, C...); null se não achou. */
    public function posicao(string $numped): ?string
    {
        $posicao = $this->banco()->table('PCPEDC')->where('NUMPED', $numped)->value('POSICAO');

        return filled($posicao) ? trim((string) $posicao) : null;
    }

    private function banco(): ConnectionInterface
    {
        return DB::connection($this->conexao);
    }
}
