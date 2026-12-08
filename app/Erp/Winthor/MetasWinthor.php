<?php

namespace App\Erp\Winthor;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Meta mensal do RCA (PCMETA, TIPOMETA M) e o rateio diário dela na PCMETARCA (tarefa #492 no
 * Praxis). Substitui o recálculo em C# feito à mão (planilha → SQL), com as correções:
 *
 * - a filial gravada é a da meta (o C# gravava sempre a 1 e, com meta em 2 filiais, sobrava só a
 *   última);
 * - os centavos do arredondamento vão para o último dia útil (jun/2026 somava 1.474.999,89);
 * - mês sem dia útil cadastrado para com erro, sem dividir por zero;
 * - apagar + inserir numa transação só: se cair no meio, nada muda;
 * - tudo por bind (query builder), datas como DATE, e o mês filtrado por faixa, não por igualdade.
 *
 * Dias úteis: PCDIASUTEIS com DIAVENDAS = 'S' no mês e na filial. NUMCLIPOS (positivação) não é
 * rateado: a Boa Mesa ainda vai decidir se vai por dia ou só no mês.
 *
 * Grava só PCMETA e PCMETARCA. Exceção à regra 1 do CLAUDE.md, autorizada para a Boa Mesa.
 */
class MetasWinthor
{
    public const TIPO_MENSAL = 'M';

    public function __construct(
        private readonly string $conexao,
        private readonly int|string $codigoMeta,
    ) {}

    public static function daConfiguracao(): self
    {
        return new self((string) config('extrator.erp.conexao'), config('mcp.metas.codigo'));
    }

    /**
     * Prévia do que será gravado. Com $metas, lança as metas novas (as que não vêm ficam como estão)
     * e rateia as do lançamento. Sem $metas, só refaz o rateio das metas M que já estão no Winthor
     * (o recálculo do C#), de todos os RCAs da filial ou só do $codusur.
     *
     * @param  list<array{codusur: int, vlvendaprev: float, cliposprev: ?int}>|null  $metas
     * @return array<string, mixed>
     */
    public function planejar(string $mes, string $codfilial, ?array $metas, ?int $codusur = null): array
    {
        [$inicio, $fim] = self::faixaDoMes($mes);
        $dias = $this->diasUteis($inicio, $fim, $codfilial);
        if ($dias === []) {
            throw new InvalidArgumentException("Não há dia útil de venda cadastrado na PCDIASUTEIS (DIAVENDAS = 'S') para a filial {$codfilial} em {$mes}. Cadastre os dias úteis no Winthor antes de ratear.");
        }

        $atuais = $this->metasAtuais($inicio, $fim, $codfilial, $metas !== null ? array_column($metas, 'codusur') : ($codusur !== null ? [$codusur] : null));

        if ($metas !== null) {
            $desconhecidos = array_diff(array_column($metas, 'codusur'), $this->rcasExistentes(array_column($metas, 'codusur')));
            if ($desconhecidos) {
                throw new InvalidArgumentException('RCA não encontrado na PCUSUARI: '.implode(', ', $desconhecidos).'.');
            }
            $rcas = array_map(fn (array $m) => [
                'codusur' => $m['codusur'],
                'meta_atual' => $atuais[$m['codusur']] ?? null,
                'meta_nova' => [
                    'vlvendaprev' => round($m['vlvendaprev'], 2),
                    'cliposprev' => $m['cliposprev'] ?? ($atuais[$m['codusur']]['cliposprev'] ?? null),
                ],
            ], $metas);
        } else {
            if ($atuais === []) {
                throw new InvalidArgumentException("Não há meta mensal (TIPOMETA M) na PCMETA para a filial {$codfilial} em {$mes}".($codusur !== null ? " do RCA {$codusur}" : '').'.');
            }
            $rcas = array_map(fn (array $a) => ['codusur' => $a['codusur'], 'meta_atual' => $a, 'meta_nova' => null], array_values($atuais));
        }

        $totalMes = 0.0;
        foreach ($rcas as &$rca) {
            $valor = $rca['meta_nova']['vlvendaprev'] ?? $rca['meta_atual']['vlvendaprev'];
            $rca['rateio'] = self::ratear($valor, $dias);
            $totalMes += $valor;
        }
        unset($rca);

        return [
            'mes' => $mes,
            'codfilial' => $codfilial,
            'dias_uteis' => count($dias),
            'primeiro_dia' => $dias[0],
            'ultimo_dia' => end($dias),
            'lanca_meta' => $metas !== null,
            'rcas' => $rcas,
            'total_mes' => round($totalMes, 2),
            'linhas_pcmetarca' => count($rcas) * count($dias),
        ];
    }

    /**
     * Grava a prévia numa transação: PCMETA (se for lançamento) e o mês de cada RCA na PCMETARCA.
     * Devolve o "antes" (metas e soma do rateio por RCA) para guardar como cópia de segurança.
     *
     * @param  array<string, mixed>  $plano  o retorno de planejar()
     * @return array{antes: array<string, mixed>}
     */
    public function gravar(array $plano): array
    {
        [$inicio, $fim] = self::faixaDoMes($plano['mes']);
        $codfilial = $plano['codfilial'];
        $codusurs = array_column($plano['rcas'], 'codusur');

        $antes = [
            'pcmeta' => $this->db()->table('PCMETA')->where('TIPOMETA', self::TIPO_MENSAL)->where('CODFILIAL', $codfilial)
                ->whereBetween('DATA', [$inicio, $fim])->whereIn('CODUSUR', $codusurs)->get()->map(fn ($l) => array_change_key_case((array) $l, CASE_LOWER))->all(),
            'pcmetarca' => $this->db()->table('PCMETARCA')->where('CODFILIAL', $codfilial)->whereBetween('DATA', [$inicio, $fim])
                ->whereIn('CODUSUR', $codusurs)->get()->map(fn ($l) => array_change_key_case((array) $l, CASE_LOWER))->all(),
        ];

        $this->db()->transaction(function () use ($plano, $inicio, $fim, $codfilial) {
            foreach ($plano['rcas'] as $rca) {
                if ($plano['lanca_meta']) {
                    $this->gravarMeta($rca['codusur'], $codfilial, $inicio, $fim, $rca['meta_nova']);
                }
                $this->db()->table('PCMETARCA')->where('CODUSUR', $rca['codusur'])->where('CODFILIAL', $codfilial)
                    ->whereBetween('DATA', [$inicio, $fim])->delete();
                $this->db()->table('PCMETARCA')->insert(array_map(fn (array $dia) => [
                    'CODUSUR' => $rca['codusur'],
                    'DATA' => $dia['data'].' 00:00:00',
                    'CODFILIAL' => $codfilial,
                    'VLVENDAPREV' => $dia['valor'],
                ], $rca['rateio']['dias']));
            }
        });

        return ['antes' => $antes];
    }

    /**
     * Valor do mês dividido pelos dias úteis, a 2 casas; a diferença do arredondamento vai para o
     * último dia, para a soma bater com a meta.
     *
     * @param  list<string>  $dias  AAAA-MM-DD
     * @return array{valor_dia: float, ultimo_dia: float, dias: list<array{data: string, valor: float}>}
     */
    public static function ratear(float $valor, array $dias): array
    {
        $centavos = (int) round($valor * 100);
        $porDia = intdiv($centavos, count($dias));
        $ultimo = $centavos - $porDia * (count($dias) - 1);

        $saida = [];
        foreach ($dias as $i => $data) {
            $saida[] = ['data' => $data, 'valor' => ($i === count($dias) - 1 ? $ultimo : $porDia) / 100];
        }

        return ['valor_dia' => $porDia / 100, 'ultimo_dia' => $ultimo / 100, 'dias' => $saida];
    }

    /**
     * "2026-12" → ['2026-12-01 00:00:00', '2026-12-31 23:59:59'], no formato de data da sessão do
     * Oracle (o mesmo que o pedido usa na PCPEDCFV).
     */
    public static function faixaDoMes(string $mes): array
    {
        $mes = trim($mes);
        $data = preg_match('/^\d{4}-\d{2}$/', $mes) === 1 ? CarbonImmutable::createFromFormat('!Y-m', $mes) : false;
        if ($data === false || $data->format('Y-m') !== $mes) {
            throw new InvalidArgumentException("mes precisa estar no formato AAAA-MM (recebi \"{$mes}\").");
        }

        return [$data->startOfMonth()->format('Y-m-d 00:00:00'), $data->endOfMonth()->format('Y-m-d 23:59:59')];
    }

    /** @param  array{vlvendaprev: float, cliposprev: ?int}  $meta */
    private function gravarMeta(int $codusur, string $codfilial, string $inicio, string $fim, array $meta): void
    {
        $existentes = $this->db()->table('PCMETA')->where('CODUSUR', $codusur)->where('CODFILIAL', $codfilial)
            ->where('TIPOMETA', self::TIPO_MENSAL)->whereBetween('DATA', [$inicio, $fim]);

        // Meta M com data fora do dia 1 (o C# não via) sai: o mês fica com uma linha só, no dia 1.
        (clone $existentes)->where('DATA', '!=', $inicio)->delete();

        $valores = ['VLVENDAPREV' => $meta['vlvendaprev'], 'CLIPOSPREV' => $meta['cliposprev']];
        $atualizou = (clone $existentes)->where('DATA', $inicio)->update($valores);
        if ($atualizou === 0) {
            $this->db()->table('PCMETA')->insert([
                'CODUSUR' => $codusur,
                'CODFILIAL' => $codfilial,
                'DATA' => $inicio,
                'TIPOMETA' => self::TIPO_MENSAL,
                'CODIGO' => $this->codigoMeta,
            ] + $valores);
        }
    }

    /** @return list<string> AAAA-MM-DD, em ordem */
    private function diasUteis(string $inicio, string $fim, string $codfilial): array
    {
        return $this->db()->table('PCDIASUTEIS')->where('CODFILIAL', $codfilial)->where('DIAVENDAS', 'S')
            ->whereBetween('DATA', [$inicio, $fim])->orderBy('DATA')->get()
            ->map(fn ($l) => substr((string) array_change_key_case((array) $l, CASE_LOWER)['data'], 0, 10))->unique()->values()->all();
    }

    /**
     * Metas M do mês somadas por RCA (mais de uma linha no mês soma, como no C#).
     *
     * @param  list<int>|null  $codusurs
     * @return array<int, array{codusur: int, vlvendaprev: float, cliposprev: ?int, linhas: int}>
     */
    private function metasAtuais(string $inicio, string $fim, string $codfilial, ?array $codusurs): array
    {
        $consulta = $this->db()->table('PCMETA')->where('TIPOMETA', self::TIPO_MENSAL)->where('CODFILIAL', $codfilial)
            ->whereBetween('DATA', [$inicio, $fim]);
        if ($codusurs !== null) {
            $consulta->whereIn('CODUSUR', $codusurs);
        }

        $saida = [];
        foreach ($consulta->orderBy('CODUSUR')->get() as $linha) {
            $linha = array_change_key_case((array) $linha, CASE_LOWER);
            $codusur = (int) $linha['codusur'];
            $saida[$codusur] ??= ['codusur' => $codusur, 'vlvendaprev' => 0.0, 'cliposprev' => null, 'linhas' => 0];
            $saida[$codusur]['vlvendaprev'] = round($saida[$codusur]['vlvendaprev'] + (float) $linha['vlvendaprev'], 2);
            if ($linha['cliposprev'] !== null) {
                $saida[$codusur]['cliposprev'] = ($saida[$codusur]['cliposprev'] ?? 0) + (int) $linha['cliposprev'];
            }
            $saida[$codusur]['linhas']++;
        }

        return $saida;
    }

    /** @param  list<int>  $codusurs  @return list<int> */
    private function rcasExistentes(array $codusurs): array
    {
        return $this->db()->table('PCUSUARI')->whereIn('CODUSUR', $codusurs)->get()
            ->map(fn ($l) => (int) array_change_key_case((array) $l, CASE_LOWER)['codusur'])->all();
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->conexao);
    }
}
