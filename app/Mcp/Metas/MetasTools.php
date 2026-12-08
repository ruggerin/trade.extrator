<?php

namespace App\Mcp\Metas;

use App\Erp\Winthor\MetasWinthor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;

/**
 * Lançamento da meta mensal do RCA no Winthor e rateio diário (tarefa #492). As únicas tools que
 * GRAVAM no ERP: grupo próprio ("metas"), que só um token do painel com o grupo marcado recebe.
 *
 * Sempre em dois passos: a primeira chamada devolve a prévia e um código de confirmação; a
 * gravação só acontece numa segunda chamada com o mesmo código, depois que a pessoa conferiu. Se
 * qualquer coisa mudar entre as duas (meta, dia útil, outro lançamento), o código não bate e nada é
 * gravado. Com MCP_METAS_GRAVAR desligado (padrão), só a prévia funciona.
 */
class MetasTools
{
    private const LIMITE_RCAS = 200;

    public function __construct(private readonly MetasWinthor $metas) {}

    /**
     * Lança a meta mensal (PCMETA, tipo M) de um ou mais RCAs e gera o rateio por dia útil na
     * PCMETARCA. Primeira chamada sem confirmacao: devolve a prévia (meta atual x nova, valor por dia,
     * total) e um código. Mostre a prévia à pessoa e, só depois do ok dela, chame de novo com
     * confirmacao = o código para gravar. RCA que não vier na lista não muda.
     *
     * @param  string  $mes  Mês da meta, AAAA-MM
     * @param  string  $codfilial  Filial da meta (CODFILIAL)
     * @param  array  $metas  Lista de {codusur, vlvendaprev, cliposprev}: vlvendaprev = meta de venda do mês em R$, cliposprev = positivação prevista (opcional; sem ela fica a atual)
     * @param  string|null  $confirmacao  Código devolvido pela prévia, só depois do ok da pessoa
     */
    #[McpTool(name: 'metas_lancar')]
    public function lancar(string $mes, string $codfilial, array $metas, ?string $confirmacao = null): array
    {
        $plano = $this->metas->planejar($mes, self::filial($codfilial), self::metas($metas));

        return $this->previaOuGravacao($plano, $confirmacao, 'metas_lancar');
    }

    /**
     * Refaz o rateio por dia útil na PCMETARCA a partir das metas mensais (tipo M) que já estão na
     * PCMETA, sem mudar a meta: o recálculo depois de lançar a meta direto no Winthor ou de mudar os
     * dias úteis. Mesmos dois passos de metas_lancar (prévia e depois confirmacao).
     *
     * @param  string  $mes  Mês, AAAA-MM
     * @param  string  $codfilial  Filial (CODFILIAL)
     * @param  int|null  $codusur  Só este RCA; vazio = todos os RCAs com meta na filial
     * @param  string|null  $confirmacao  Código devolvido pela prévia, só depois do ok da pessoa
     */
    #[McpTool(name: 'metas_ratear')]
    public function ratear(string $mes, string $codfilial, ?int $codusur = null, ?string $confirmacao = null): array
    {
        $plano = $this->metas->planejar($mes, self::filial($codfilial), null, $codusur);

        return $this->previaOuGravacao($plano, $confirmacao, 'metas_ratear');
    }

    private function previaOuGravacao(array $plano, ?string $confirmacao, string $tool): array
    {
        $codigo = self::codigo($plano);
        $previa = self::resumo($plano);

        if ($confirmacao === null || trim($confirmacao) === '') {
            return $previa + [
                'gravado' => false,
                'confirmacao' => $codigo,
                'proximo_passo' => (bool) config('mcp.metas.gravar')
                    ? "Mostre a prévia à pessoa. Só com o ok dela, chame {$tool} de novo com os mesmos argumentos e confirmacao = \"{$codigo}\"."
                    : 'A gravação de metas está desligada neste extrator (MCP_METAS_GRAVAR). A prévia serve para conferir; para gravar, o administrador precisa ligar.',
            ];
        }

        if (! hash_equals($codigo, trim($confirmacao))) {
            throw new InvalidArgumentException('O código de confirmação não bate com a prévia atual: algo mudou desde a prévia (meta, dia útil ou outro lançamento). Nada foi gravado. Peça a prévia de novo e confirme com a pessoa.');
        }
        if (! (bool) config('mcp.metas.gravar')) {
            throw new InvalidArgumentException('A gravação de metas está desligada neste extrator (MCP_METAS_GRAVAR). Nada foi gravado.');
        }

        $resultado = $this->metas->gravar($plano);
        $copia = 'metas/antes-'.$plano['mes'].'-filial'.$plano['codfilial'].'-'.now()->format('Ymd-His').'.json';
        Storage::put($copia, json_encode(['plano' => $plano] + $resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        Log::info("MCP: {$tool} gravou {$plano['mes']} filial {$plano['codfilial']}: ".count($plano['rcas'])." RCAs, {$plano['linhas_pcmetarca']} linhas na PCMETARCA, total {$plano['total_mes']}. Cópia do antes: {$copia}");

        return $previa + ['gravado' => true, 'copia_do_antes' => $copia];
    }

    /** Prévia legível: por RCA a meta atual, a nova e o rateio (sem a lista de dias, que é longa). */
    private static function resumo(array $plano): array
    {
        return [
            'mes' => $plano['mes'],
            'codfilial' => $plano['codfilial'],
            'dias_uteis' => $plano['dias_uteis'],
            'periodo' => substr($plano['primeiro_dia'], 0, 10).' a '.substr($plano['ultimo_dia'], 0, 10),
            'lanca_meta' => $plano['lanca_meta'],
            'total_mes' => $plano['total_mes'],
            'linhas_pcmetarca' => $plano['linhas_pcmetarca'],
            'rcas' => array_map(fn (array $r) => [
                'codusur' => $r['codusur'],
                'meta_atual' => $r['meta_atual'] ? ['vlvendaprev' => $r['meta_atual']['vlvendaprev'], 'cliposprev' => $r['meta_atual']['cliposprev']] : null,
                'meta_nova' => $r['meta_nova'],
                'valor_por_dia' => $r['rateio']['valor_dia'],
                'valor_ultimo_dia' => $r['rateio']['ultimo_dia'],
            ], $plano['rcas']),
            'observacao' => 'A positivação (NUMCLIPOS) não é rateada por dia; fica só na meta do mês.',
        ];
    }

    /** O código cobre tudo o que será gravado: muda qualquer coisa, muda o código. */
    private static function codigo(array $plano): string
    {
        return substr(hash('sha256', json_encode($plano)), 0, 12);
    }

    private static function filial(string $codfilial): string
    {
        $codfilial = trim($codfilial);
        if (preg_match('/^\d{1,4}$/', $codfilial) !== 1) {
            throw new InvalidArgumentException("codfilial precisa ser o código numérico da filial (recebi \"{$codfilial}\").");
        }

        return $codfilial;
    }

    /** @return list<array{codusur: int, vlvendaprev: float, cliposprev: ?int}> */
    private static function metas(array $metas): array
    {
        if ($metas === [] || count($metas) > self::LIMITE_RCAS) {
            throw new InvalidArgumentException('metas precisa ter de 1 a '.self::LIMITE_RCAS.' RCAs.');
        }

        $saida = [];
        foreach (array_values($metas) as $i => $m) {
            $n = $i + 1;
            if (! is_array($m)) {
                throw new InvalidArgumentException("metas[{$n}] precisa ser {codusur, vlvendaprev, cliposprev}.");
            }
            $codusur = filter_var($m['codusur'] ?? null, FILTER_VALIDATE_INT);
            if ($codusur === false || $codusur <= 0) {
                throw new InvalidArgumentException("metas[{$n}].codusur precisa ser o código do RCA.");
            }
            if (isset($saida[$codusur])) {
                throw new InvalidArgumentException("O RCA {$codusur} aparece mais de uma vez em metas.");
            }
            $valor = $m['vlvendaprev'] ?? null;
            if (! is_numeric($valor) || (float) $valor < 0) {
                throw new InvalidArgumentException("metas[{$n}].vlvendaprev precisa ser a meta de venda do mês em R$ (número, zero ou mais).");
            }
            $clipos = $m['cliposprev'] ?? null;
            if ($clipos !== null && (filter_var($clipos, FILTER_VALIDATE_INT) === false || (int) $clipos < 0)) {
                throw new InvalidArgumentException("metas[{$n}].cliposprev precisa ser um número inteiro de clientes (zero ou mais).");
            }
            $saida[$codusur] = ['codusur' => $codusur, 'vlvendaprev' => (float) $valor, 'cliposprev' => $clipos !== null ? (int) $clipos : null];
        }

        return array_values($saida);
    }
}
