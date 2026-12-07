<?php

namespace App\Erp\Winthor;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Acompanhamento do pedido de venda no Winthor (docs/141 no repositório do Horus): críticas e
 * faltas/cortes por item, para o `PUT /pedidos-venda/acompanhamento`.
 *
 * As consultas ficam em `resources/sql/winthor/pedidos-venda/` (uma por assunto, com o que está
 * conferido e o que é "A VALIDAR NO WINTHOR"). Esta classe só roda as consultas e monta o item do
 * lote; a regra de cada campo está em `payload()`, que não toca no banco (é o que os testes cobrem).
 *
 * De onde vem cada coisa:
 * - pedido = a quantidade do item no Horus (é a mesma que foi gravada na PCPEDIFV);
 * - atendido = soma de PCPEDI.QT do produto; cortado = pedido − atendido (nunca negativo);
 * - faturado = atendido quando PCPEDC.POSICAO = 'F' (senão vazio), com NUMNOTA e DTFAT;
 * - produto que não aparece na PCPEDI = cortado inteiro ("Não entrou no pedido do Winthor").
 *   Só o NUMPED da fila é lido: pedido desmembrado em outro NUMPED aparece como corte falso
 *   (docs/141 §7). Se o item reaparecer, a API corrige e registra "corte desfeito";
 * - motivo: da consulta de motivos (desligada por padrão), senão CORTE = 'S' / QTFALTA > 0;
 * - críticas: PCPEDCFV.OBSERVACAO_PC (o texto que o Winthor deixa na fila) e o bloqueio ou o
 *   cancelamento da PCPEDC.
 */
class AcompanhamentoWinthor
{
    public const SEM_PEDIDO_NO_WINTHOR = 'Não entrou no pedido do Winthor';

    public function __construct(
        private readonly string $conexao,
        private readonly string $pastaSql,
        private readonly bool $motivos = false,
    ) {}

    public static function daConfiguracao(): self
    {
        return new self(
            (string) config('extrator.pedidos_venda.conexao'),
            rtrim((string) config('extrator.erp.sql'), '/\\').DIRECTORY_SEPARATOR.'pedidos-venda',
            (bool) config('extrator.pedidos_venda.acompanhamento_motivos'),
        );
    }

    /**
     * O que o Winthor tem do pedido liberado (NUMPED).
     *
     * @return array{itens: list<array<string, mixed>>, pedido: ?array<string, mixed>, motivos: list<array<string, mixed>>}
     */
    public function ler(string $numped): array
    {
        return [
            'itens' => $this->consultar('itens', $numped),
            'pedido' => $this->consultar('criticas-pedido', $numped)[0] ?? null,
            'motivos' => $this->motivos ? $this->motivosDoCorte($numped) : [],
        ];
    }

    /**
     * Item do `PUT /pedidos-venda/acompanhamento` para um pedido lido em `GET /pedidos-venda`, ou
     * null quando não há nada a dizer.
     *
     * @param  array<string, mixed>  $pedido  pedido do Horus (uuid, itens)
     * @param  array{itens: list<array<string, mixed>>, pedido: ?array<string, mixed>, motivos: list<array<string, mixed>>}  $winthor  o que ler() devolveu
     * @param  array{importado: int, numped: ?string, observacao: ?string}|null  $fila  PedidosWinthor::situacao()
     * @return array<string, mixed>|null
     */
    public static function payload(array $pedido, array $winthor, ?array $fila): ?array
    {
        $cabecalho = $winthor['pedido'] ? self::minusculas($winthor['pedido']) : null;
        $criticas = self::criticas($cabecalho, $fila);
        $itens = self::itens($pedido['itens'] ?? [], $winthor['itens'], $winthor['motivos']);

        $corpo = ['uuid' => $pedido['uuid']];
        if ($criticas) {
            $corpo['criticas'] = $criticas;
        }
        if ($itens) {
            $corpo['itens'] = $itens;
        }

        return count($corpo) > 1 ? $corpo : null;
    }

    /** @return list<array<string, mixed>> */
    private static function criticas(?array $cabecalho, ?array $fila): array
    {
        $criticas = [];

        $observacao = trim((string) ($fila['observacao'] ?? ''));
        if ($observacao !== '') {
            $criticas[] = [
                'chave' => 'PCPEDCFV.OBSERVACAO_PC:'.md5($observacao),
                'nivel' => (int) ($fila['importado'] ?? 0) === PedidosWinthor::REJEITADO ? 'ERRO' : 'ALERTA',
                'mensagem' => mb_substr($observacao, 0, 2000),
            ];
        }

        $posicao = strtoupper(trim((string) ($cabecalho['posicao'] ?? '')));
        if (in_array($posicao, ['B', 'C'], true)) {
            $motivo = trim((string) ($cabecalho['motivoposicao'] ?? ''));
            $codigo = trim((string) ($cabecalho['codmotivo'] ?? ''));
            if ($posicao === 'B') {
                $tipos = array_keys(array_filter([
                    'financeiro' => strtoupper((string) ($cabecalho['bloqfinanceiro'] ?? '')) === 'S',
                    'comercial' => strtoupper((string) ($cabecalho['bloqcomercial'] ?? '')) === 'S',
                ]));
                $texto = 'Pedido bloqueado no Winthor'.($tipos ? ' ('.implode(' e ', $tipos).')' : '');
            } else {
                $texto = 'Pedido cancelado no Winthor';
            }
            $criticas[] = array_filter([
                'chave' => 'PCPEDC.POSICAO:'.$posicao.':'.$codigo.':'.md5($motivo),
                'nivel' => $posicao === 'C' ? 'ERRO' : 'ALERTA',
                'codigo' => $codigo !== '' ? mb_substr($codigo, 0, 40) : null,
                'mensagem' => $texto.($motivo !== '' ? ': '.$motivo : '').'.',
            ], fn ($v) => $v !== null);
        }

        return $criticas;
    }

    /**
     * @param  list<array<string, mixed>>  $doHorus
     * @param  list<array<string, mixed>>  $linhas  PCPEDI (itens.sql)
     * @param  list<array<string, mixed>>  $motivos  motivos-corte.sql
     * @return list<array<string, mixed>>
     */
    private static function itens(array $doHorus, array $linhas, array $motivos): array
    {
        // Sem linha nenhuma na PCPEDI (pedido não achado...): não dá para dizer que tudo foi
        // cortado. Nada vai. Com alguma linha, o produto que falta vira corte, inclusive quando foi
        // para outro NUMPED (desmembramento, docs/141 §7: limitação conhecida).
        if (! $linhas) {
            return [];
        }
        $linhas = array_map(self::minusculas(...), $linhas);
        $posicao = strtoupper(trim((string) ($linhas[0]['posicao'] ?? '')));
        if ($posicao === 'C') {
            return [];
        }
        $faturado = $posicao === 'F';
        $nota = $faturado && filled($linhas[0]['numnota'] ?? null) && (string) $linhas[0]['numnota'] !== '0'
            ? (string) $linhas[0]['numnota'] : null;
        $dataNota = $nota && filled($linhas[0]['dtfat'] ?? null) ? Carbon::parse($linhas[0]['dtfat'])->toDateString() : null;

        $porProduto = [];
        foreach ($linhas as $l) {
            $codigo = trim((string) $l['codprod']);
            $porProduto[$codigo] ??= ['qt' => 0.0, 'falta' => 0.0, 'corte' => false];
            $porProduto[$codigo]['qt'] += (float) $l['qt'];
            $porProduto[$codigo]['falta'] += (float) ($l['qtfalta'] ?? 0);
            $porProduto[$codigo]['corte'] = $porProduto[$codigo]['corte'] || strtoupper(trim((string) ($l['corte'] ?? ''))) === 'S';
        }
        $motivoPorProduto = [];
        foreach (array_map(self::minusculas(...), $motivos) as $m) {
            $codigo = trim((string) ($m['codprod'] ?? ''));
            if ($codigo !== '' && ! isset($motivoPorProduto[$codigo]) && filled($m['motivo'] ?? null)) {
                $motivoPorProduto[$codigo] = ['motivo' => trim((string) $m['motivo']), 'codigo' => filled($m['codmotivo'] ?? null) ? trim((string) $m['codmotivo']) : null];
            }
        }

        $itens = [];
        foreach ($doHorus as $item) {
            $codigo = trim((string) ($item['codigo_externo_produto'] ?? ''));
            if ($codigo === '') {
                continue;
            }
            $pedida = (float) ($item['quantidade'] ?? 0);
            $w = $porProduto[$codigo] ?? null;
            $atendida = round($w['qt'] ?? 0.0, 3);
            $cortada = round(max(0.0, $pedida - $atendida), 3);

            [$motivo, $codigoMotivo] = match (true) {
                $cortada <= 0 => [null, null],
                isset($motivoPorProduto[$codigo]) => [$motivoPorProduto[$codigo]['motivo'], $motivoPorProduto[$codigo]['codigo']],
                $w === null => [self::SEM_PEDIDO_NO_WINTHOR, 'NAO_IMPORTADO'],
                $w['corte'] => ['Corte no Winthor', 'CORTE'],
                $w['falta'] > 0 => ['Falta no Winthor', 'FALTA'],
                default => [null, null],
            };

            $itens[] = [
                'codigo_externo_produto' => $codigo,
                'quantidade_atendida' => $atendida,
                'quantidade_faturada' => $faturado ? $atendida : null,
                'quantidade_cortada' => $cortada,
                'motivo' => $motivo !== null ? mb_substr($motivo, 0, 255) : null,
                'motivo_codigo' => $codigoMotivo !== null ? mb_substr($codigoMotivo, 0, 40) : null,
                'numero_nf' => $nota,
                'data_nf' => $dataNota,
            ];
        }

        return $itens;
    }

    /** @return list<array<string, mixed>> */
    private function motivosDoCorte(string $numped): array
    {
        try {
            return $this->consultar('motivos-corte', $numped);
        } catch (QueryException $e) {
            // Consulta "A VALIDAR": tabela ou coluna que não existe não derruba o acompanhamento.
            // No log, só o código ORA- (o driver põe usuário e senha na mensagem).
            preg_match('/ORA-\d+/', $e->getMessage(), $ora);
            Log::warning('[extrator] pedidos (acompanhamento): consulta de motivos do corte falhou ('.($ora[0] ?? 'erro do banco').'), seguindo sem motivo');

            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private function consultar(string $consulta, string $numped): array
    {
        $arquivo = rtrim($this->pastaSql, '/\\').DIRECTORY_SEPARATOR.$consulta.'.sql';
        if (! is_file($arquivo)) {
            throw new RuntimeException("Consulta {$consulta} não encontrada: {$arquivo}");
        }
        $sql = rtrim(trim((string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($arquivo))), ';');

        return array_map(fn ($l) => self::minusculas((array) $l), $this->banco()->select($sql, ['numped' => $numped]));
    }

    /** @return array<string, mixed> */
    private static function minusculas(array $linha): array
    {
        return array_change_key_case($linha, CASE_LOWER);
    }

    private function banco(): ConnectionInterface
    {
        return DB::connection($this->conexao);
    }
}
