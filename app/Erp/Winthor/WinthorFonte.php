<?php

namespace App\Erp\Winthor;

use App\Erp\FonteErp;
use App\Erp\Mapeador;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Winthor (Oracle). Cada rota é um arquivo `<rota>.sql` na pasta das consultas
 * (config `extrator.erp.sql`), com as colunas já com o nome do campo do Horus (ver Mapeador).
 *
 * Parâmetros que a consulta pode usar (só os que aparecem nela são passados):
 * - `:desde`  — data-hora da última extração bem-sucedida (carga completa = 01/01/1900);
 * - `:filial` — filial do estoque (`ERP_FILIAL`);
 * - `:regiao` — região da tabela de preço (`ERP_REGIAO`);
 * - `:so_forca_vendas` — 'S' quando só vale o produto marcado para a força de vendas
 *   (`ERP_PRODUTOS_SO_FORCA_VENDAS`), senão 'N';
 * - `:so_revenda` — 'S' quando só vale o produto de revenda (`ERP_PRODUTOS_SO_REVENDA`), senão 'N';
 * - `:titulos_chave_transacao` — 'S' quando o código do título é NUMTRANSVENDA-PREST
 *   (`ERP_TITULOS_CHAVE_TRANSACAO`), senão 'N' (DUPLIC-PREST);
 * - `:mix_meses` — meses de faturamento do mix comprado da loja (`ERP_MIX_MESES`, Praxis #566);
 * - `:primeira_carga` — data da primeira carga de pedidos e entregas (`ERP_PRIMEIRA_CARGA_DESDE`,
 *   AAAA-MM-DD; vazia = 1900-01-01, sem filtro). A entrega só vai para pedido desta data em diante.
 *
 * Comissão prevista (`ERP_COMISSAO`, docs/163 no repositório do Horus): nas rotas `produtos` e
 * `vendedores`, roda também `comissao/<rota>.sql` ("A VALIDAR NO WINTHOR") e acrescenta o
 * `percentual_comissao` ao item com o mesmo `codigo_externo`. Consulta separada de propósito: se a
 * coluna não existir na base, o cadastro segue indo, só sem o percentual.
 */
class WinthorFonte implements FonteErp
{
    public function __construct(
        private readonly string $pastaSql,
        private readonly string $conexao,
        private readonly array $parametros = [],
        private readonly bool $comissao = false,
    ) {}

    /** Rotas que recebem o % de comissão (consulta em `comissao/<rota>.sql`). */
    public const ROTAS_COMISSAO = ['produtos', 'vendedores'];

    public static function daConfiguracao(): self
    {
        return new self(
            (string) config('extrator.erp.sql'),
            (string) config('extrator.erp.conexao'),
            [
                'filial' => (string) config('extrator.erp.filial'),
                'regiao' => (string) config('extrator.erp.regiao'),
                'so_forca_vendas' => config('extrator.erp.produtos.so_forca_vendas') ? 'S' : 'N',
                'so_revenda' => config('extrator.erp.produtos.so_revenda') ? 'S' : 'N',
                'titulos_chave_transacao' => config('extrator.erp.titulos_chave_transacao') ? 'S' : 'N',
                'mix_meses' => max(1, (int) config('extrator.erp.mix_meses', 6)),
                'primeira_carga' => (string) (config('extrator.erp.primeira_carga_desde') ?: '1900-01-01'),
            ],
            (bool) config('extrator.erp.comissao'),
        );
    }

    public function ler(string $rota, ?CarbonInterface $desde): iterable
    {
        $sql = $this->consulta($rota);
        $binds = $this->binds($sql, $desde);
        $linhas = $this->banco()->cursor($sql, $binds);

        if ($rota === 'pedidos') {
            yield from Mapeador::pedidos($linhas);

            return;
        }
        $percentuais = $this->comissao && in_array($rota, self::ROTAS_COMISSAO, true) ? $this->percentuais($rota) : [];
        foreach ($linhas as $linha) {
            $item = Mapeador::item($rota, $linha);
            if ($item) {
                yield self::comPercentual($item, $percentuais);
            }
        }
    }

    /**
     * Acrescenta o % de comissão ao item pelo código. Sem % para o código, o item vai como antes
     * (campo ausente: a API não mexe no que tem).
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, float>  $percentuais  codigo_externo => %
     * @return array<string, mixed>
     */
    public static function comPercentual(array $item, array $percentuais): array
    {
        $codigo = (string) ($item['codigo_externo'] ?? '');
        if ($codigo !== '' && isset($percentuais[$codigo])) {
            $item['percentual_comissao'] = $percentuais[$codigo];
        }

        return $item;
    }

    /**
     * `comissao/<rota>.sql` como codigo_externo => %. Consulta que falha (coluna ou tabela que não
     * existe) não derruba o cadastro: registra só o código ORA- (o driver põe usuário e senha na
     * mensagem) e segue sem percentual.
     *
     * @return array<string, float>
     */
    public function percentuais(string $rota): array
    {
        try {
            $sql = $this->consulta('comissao'.DIRECTORY_SEPARATOR.$rota);
            $mapa = [];
            foreach ($this->banco()->cursor($sql, $this->binds($sql, null)) as $linha) {
                $l = Mapeador::item($rota, $linha);
                if (isset($l['codigo_externo'], $l['percentual_comissao']) && $l['percentual_comissao'] >= 0 && $l['percentual_comissao'] <= 100) {
                    $mapa[(string) $l['codigo_externo']] = (float) $l['percentual_comissao'];
                }
            }

            return $mapa;
        } catch (QueryException|RuntimeException $e) {
            // Sem o arquivo (pasta de consultas própria do cliente) também segue sem percentual.
            preg_match('/ORA-\d+/', $e->getMessage(), $ora);
            $motivo = $e instanceof QueryException ? ($ora[0] ?? 'erro do banco') : 'consulta não encontrada';
            Log::warning("[extrator] {$rota}: consulta de comissão falhou ({$motivo}), seguindo sem percentual");

            return [];
        }
    }

    public function consulta(string $rota): string
    {
        $arquivo = rtrim($this->pastaSql, '/\\').DIRECTORY_SEPARATOR.$rota.'.sql';
        if (! is_file($arquivo)) {
            throw new RuntimeException("Consulta da rota {$rota} não encontrada: {$arquivo}");
        }

        // Sem o ";" final (o Oracle recusa) e sem os comentários de linha.
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($arquivo));

        return rtrim(trim((string) $sql), ';');
    }

    /** @return array<string, mixed> */
    public function binds(string $sql, ?CarbonInterface $desde): array
    {
        $todos = [
            'desde' => ($desde ?? Carbon::create(1900))->format('Y-m-d H:i:s'),
            ...$this->parametros,
        ];

        return array_filter($todos, fn ($_, $nome) => preg_match('/:'.$nome.'\b/', $sql) === 1, ARRAY_FILTER_USE_BOTH);
    }

    private function banco(): ConnectionInterface
    {
        return DB::connection($this->conexao);
    }
}
