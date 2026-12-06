<?php

namespace App\Services\Mcp;

use App\Console\Commands\SincronizarCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * SQL das tools do MCP no Winthor: um arquivo `resources/sql/winthor/mcp/<nome>.sql` por consulta,
 * editável na implantação como as rotas do extrator. Só leitura: recusa o que não começa com
 * SELECT/WITH. Só passa os parâmetros que a consulta usa. Erro do Oracle vai para o log sem
 * credenciais, e o Claude recebe uma mensagem genérica.
 */
class ConsultaWinthor
{
    /** @return list<array<string, mixed>> linhas com as colunas em minúsculas */
    public function linhas(string $consulta, array $parametros = []): array
    {
        $sql = $this->sql($consulta);
        $binds = array_filter($parametros, fn ($_, $nome) => preg_match('/:'.preg_quote((string) $nome, '/').'\b/', $sql) === 1, ARRAY_FILTER_USE_BOTH);

        try {
            $linhas = DB::connection((string) config('extrator.erp.conexao'))->select($sql, $binds);
        } catch (Throwable $e) {
            Log::error("MCP: consulta {$consulta} falhou: ".SincronizarCommand::semCredenciais($e->getMessage()));
            throw new RuntimeException('Não foi possível consultar o ERP agora. O erro ficou registrado no log do extrator.');
        }

        return array_map(fn ($l) => array_change_key_case((array) $l, CASE_LOWER), $linhas);
    }

    public function sql(string $consulta): string
    {
        if (preg_match('/^[a-z0-9_-]+$/', $consulta) !== 1) {
            throw new RuntimeException("Nome de consulta inválido: {$consulta}");
        }
        $arquivo = rtrim((string) config('extrator.erp.sql'), '/\\').DIRECTORY_SEPARATOR.'mcp'.DIRECTORY_SEPARATOR.$consulta.'.sql';
        if (! is_file($arquivo)) {
            throw new RuntimeException("Consulta do MCP não encontrada: {$consulta}.sql");
        }
        $sql = rtrim(trim((string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($arquivo))), ';');
        if (preg_match('/^\(?\s*(SELECT|WITH)\b/i', $sql) !== 1) {
            throw new RuntimeException("A consulta {$consulta}.sql precisa ser só leitura (SELECT ou WITH).");
        }

        return $sql;
    }
}
