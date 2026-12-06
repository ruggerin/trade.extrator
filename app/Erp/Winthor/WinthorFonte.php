<?php

namespace App\Erp\Winthor;

use App\Erp\FonteErp;
use App\Erp\Mapeador;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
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
 *   (`ERP_TITULOS_CHAVE_TRANSACAO`), senão 'N' (DUPLIC-PREST).
 */
class WinthorFonte implements FonteErp
{
    public function __construct(
        private readonly string $pastaSql,
        private readonly string $conexao,
        private readonly array $parametros = [],
    ) {}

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
            ],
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
        foreach ($linhas as $linha) {
            $item = Mapeador::item($rota, $linha);
            if ($item) {
                yield $item;
            }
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
