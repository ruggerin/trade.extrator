<?php

namespace App\Erp\Winthor;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Pedido de venda do Horus na fila de força de vendas do Winthor (docs/124 §2.9 no repositório do
 * Horus): cabeçalho na PCPEDCFV e itens na PCPEDIFV com IMPORTADO = 1. Quem transforma a fila em
 * pedido (PCPEDC) é a importação do Winthor (INTEGRADORA.IMPORTARPEDIDO / rotina 2596). Onde ela
 * não roda sozinha para os nossos pedidos (Boa Mesa, tarefa #529), o extrator a chama: processar().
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

    /** Tamanho das colunas de observação na PCPEDCFV (OBS1/OBS2 e OBSENTREGA1..4). */
    private const TAMANHO_OBS = 50;

    private const TAMANHO_OBSENTREGA = 75;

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
        private readonly string $procedure = 'U_C4OZGU_WI.INTEGRADORA.IMPORTARPEDIDO',
        private readonly string $filialImportacao = '99',
    ) {}

    public static function daConfiguracao(): self
    {
        return new self(
            (string) config('extrator.pedidos_venda.conexao'),
            (string) config('extrator.erp.filial'),
            (string) config('app.timezone'),
            self::listaDeSituacoes(config('extrator.pedidos_venda.importado_ok')),
            (string) config('extrator.pedidos_venda.processar_procedure'),
            (string) config('extrator.pedidos_venda.processar_filial'),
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
        // Observações do vendedor: a Integradora leva OBS1/OBS2 e OBSENTREGA* para a PCPEDC, e a
        // equipe vê no Winthor avisos como "não faturar" (tarefa #529).
        $cabecalho += self::colunasDeTexto($pedido['observacao'] ?? null, ['OBS1', 'OBS2'], self::TAMANHO_OBS)
            + self::colunasDeTexto($pedido['observacao_entrega'] ?? null, ['OBSENTREGA1', 'OBSENTREGA2', 'OBSENTREGA3'], self::TAMANHO_OBSENTREGA);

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

    /**
     * O pedido na fila, com o que decide se ele pode ser processado (tarefa #529): IMPORTADO, RCA,
     * se veio da Máxima (DADOSPED preenchido) e há quantos minutos entrou (pelo relógio do banco:
     * o Oracle da Boa Mesa não está no fuso do extrator). Null se não está na fila.
     *
     * @return array{importado: int, codusur: string, origemped: ?string, maxima: bool, idade_min: ?int}|null
     */
    public function paraProcessar(int $numero, string $cnpj): ?array
    {
        $banco = $this->banco();
        $idade = $banco->getDriverName() === 'sqlite'
            ? "CAST((julianday('now') - julianday(DTINCLUSAO)) * 1440 AS INTEGER)"
            : 'FLOOR((SYSDATE - DTINCLUSAO) * 1440)';
        $linha = $banco->table('PCPEDCFV')
            ->where('NUMPEDRCA', $numero)->where('CGCCLI', $cnpj)
            ->selectRaw("IMPORTADO, CODUSUR, ORIGEMPED, CASE WHEN DADOSPED IS NULL THEN 0 ELSE 1 END AS MAXIMA, {$idade} AS IDADE_MIN")
            ->first();
        if (! $linha) {
            return null;
        }
        $linha = array_change_key_case((array) $linha, CASE_LOWER);

        return [
            'importado' => (int) $linha['importado'],
            'codusur' => trim((string) $linha['codusur']),
            'origemped' => filled($linha['origemped'] ?? null) ? trim((string) $linha['origemped']) : null,
            'maxima' => (int) $linha['maxima'] === 1,
            'idade_min' => $linha['idade_min'] !== null ? (int) $linha['idade_min'] : null,
        ];
    }

    /**
     * Chama a importação da fila do Winthor para um pedido (tarefa #529). É o que o job da Máxima
     * faz para os pedidos dela (MAXSOLUCOES.PROCESSA_INTEGRADORA_PC_V2), aqui filtrado pelo RCA e
     * pelo NUMPEDRCA: tipo de leitura 1 = IMPORTADO 1 dos últimos 365 dias por DTINCLUSAO (as datas
     * passadas são ignoradas). A procedure faz COMMIT sozinha e, com o RCA, também importa o que
     * estiver pendente desse RCA na fila de clientes, de pronta entrega e de indenizações (o mesmo
     * que a Máxima dispara para todos os RCAs). Rejeitado fica IMPORTADO 3 com OBSERVACAO_PC.
     */
    public function processar(string $rca, int $numero): void
    {
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_$#]*(\.[A-Za-z][A-Za-z0-9_$#]*){0,2}$/', $this->procedure)) {
            throw new \InvalidArgumentException('ERP_PEDIDOS_PROCESSAR_PROCEDURE inválida.');
        }
        $this->executar(
            "BEGIN {$this->procedure}(1, TRUNC(SYSDATE), TRUNC(SYSDATE), ?, NULL, ?, ?); END;",
            [$this->filialImportacao, (int) $rca, $numero],
        );
    }

    /** Separado para os testes trocarem a chamada da procedure (o SQLite não tem PL/SQL). */
    protected function executar(string $sql, array $valores): void
    {
        $this->banco()->statement($sql, $valores);
    }

    /**
     * Texto livre em colunas de tamanho fixo: sem quebras de linha, cortado em pedaços do tamanho da
     * coluna; o que não cabe fica de fora. Vazio = nenhuma coluna (o Winthor usa o padrão).
     *
     * @param  list<string>  $colunas
     * @return array<string, string>
     */
    public static function colunasDeTexto(mixed $texto, array $colunas, int $tamanho): array
    {
        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $texto));
        if ($texto === '') {
            return [];
        }
        $pedacos = array_slice(mb_str_split($texto, $tamanho), 0, count($colunas));

        return array_combine(array_slice($colunas, 0, count($pedacos)), array_map('trim', $pedacos));
    }

    private function banco(): ConnectionInterface
    {
        return DB::connection($this->conexao);
    }
}
