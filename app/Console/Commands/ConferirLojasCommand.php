<?php

namespace App\Console\Commands;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Horus\ErroHorus;
use App\Sincronizacao\ConferenciaLojas;
use Illuminate\Console\Command;
use Throwable;

/**
 * `php artisan horus:conferir-lojas` — antes da primeira carga na empresa de trade (docs/129 §3.2):
 * cruza as lojas do Horus com os clientes do ERP e diz quais vão receber pedidos e carteira e quais
 * não (sem código, código errado, cliente excluído, sem RCA). Só leitura nos dois lados: lê
 * `GET /lojas` e a consulta `conferencia-lojas.sql`; não manda nada ao Horus.
 *
 * Grava a lista completa em CSV (separador ";", abre direto no Excel) na pasta de estado do
 * extrator, para mandar ao cliente corrigir os códigos.
 */
class ConferirLojasCommand extends Command
{
    protected $signature = 'horus:conferir-lojas
        {--inativas : inclui as lojas inativas do Horus}
        {--arquivo= : caminho do CSV (padrão: pasta de estado do extrator)}';

    protected $description = 'Confere se as lojas do Horus casam com os clientes do ERP (só leitura)';

    public function handle(FonteErp $fonte): int
    {
        try {
            $horus = ClienteHorus::daConfiguracao();
            $conferencia = ConferenciaLojas::cruzar(
                $horus->ler('lojas', [], 500),
                $fonte->ler('conferencia-lojas', null),
                soAtivas: ! $this->option('inativas'),
            );
        } catch (ErroHorus $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            // Sem a mensagem crua: o erro do driver Oracle pode trazer a string de conexão.
            preg_match('/ORA-\d+/', $e->getMessage(), $codigo);
            $this->error('Falha ao ler o ERP'.($codigo ? " ({$codigo[0]})" : '').'. Confira a conexão do .env.');

            return self::FAILURE;
        }

        $this->info("Lojas do Horus conferidas: {$conferencia->total()}");
        $this->table(['Situação', 'Lojas'], array_map(
            fn (string $s) => [ConferenciaLojas::DESCRICAO[$s], $conferencia->totais[$s]],
            array_keys(ConferenciaLojas::DESCRICAO),
        ));
        $this->line("Recebem pedidos do ERP: {$conferencia->casadas()} de {$conferencia->total()}.");

        $arquivo = $this->option('arquivo') ?: rtrim((string) config('extrator.estado'), '/\\').DIRECTORY_SEPARATOR.'conferencia-lojas-'.now()->format('Ymd-His').'.csv';
        $this->gravarCsv($arquivo, $conferencia->linhas);
        $this->line("Lista completa: {$arquivo}");

        return self::SUCCESS;
    }

    /** @param  list<array<string, mixed>>  $linhas */
    private function gravarCsv(string $arquivo, array $linhas): void
    {
        if (! is_dir(dirname($arquivo))) {
            mkdir(dirname($arquivo), 0775, true);
        }
        $f = fopen($arquivo, 'w');
        fwrite($f, "\xEF\xBB\xBF");  // BOM: o Excel abre os acentos certos
        fputcsv($f, ['situacao', 'descricao', 'loja', 'cidade', 'cnpj_horus', 'codigo_horus', 'cliente_erp', 'rcas_erp', 'sugestao_codigo_pelo_cnpj', 'uuid_horus'], ';');
        foreach ($linhas as $l) {
            fputcsv($f, [
                $l['situacao'], ConferenciaLojas::DESCRICAO[$l['situacao']], $l['loja'], $l['cidade'], $l['cnpj_horus'],
                $l['codigo_horus'], $l['cliente_erp'], $l['rcas_erp'], $l['sugestao_codigo_pelo_cnpj'], $l['uuid_horus'],
            ], ';');
        }
        fclose($f);
    }
}
