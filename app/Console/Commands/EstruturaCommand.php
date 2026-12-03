<?php

namespace App\Console\Commands;

use App\Erp\RelatorioEstrutura;
use App\Erp\Winthor\DicionarioOracle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * `php artisan horus:estrutura` — levanta a estrutura das tabelas do ERP (colunas, tipos,
 * comentários, índices, linhas e uma amostra mascarada) num arquivo Markdown, para a equipe do
 * Horus escrever as consultas sem adivinhar coluna. Só leitura; não manda nada para o Horus.
 *
 *   horus:estrutura                        tabelas e trechos do config (extrator.estudo)
 *   horus:estrutura PCROTACLI PCMETA       só essas
 *   horus:estrutura --procurar=ROTA        só procura tabelas com "ROTA" no nome
 *   horus:estrutura --amostra=0            sem amostra de linhas (padrão: 3)
 */
class EstruturaCommand extends Command
{
    protected $signature = 'horus:estrutura {tabelas?* : tabelas a levantar; vazio = as do config}
        {--procurar=* : trechos do nome da tabela a procurar}
        {--amostra=3 : linhas de exemplo por tabela (0 a 20), com dado pessoal mascarado}
        {--saida= : arquivo do relatório; padrão: pasta de estado do extrator}';

    protected $description = 'Levanta a estrutura das tabelas do ERP para escrever as consultas (só leitura)';

    public function handle(): int
    {
        $tabelasPedidas = array_map('strtoupper', (array) $this->argument('tabelas'));
        $procurar = (array) $this->option('procurar');
        $blocos = $tabelasPedidas
            ? ['Tabelas pedidas' => $tabelasPedidas]
            : ($procurar ? [] : (array) config('extrator.estudo.blocos'));
        if (! $tabelasPedidas && ! $procurar) {
            $procurar = (array) config('extrator.estudo.procurar');
        }
        $amostra = max(0, min(20, (int) $this->option('amostra')));

        try {
            $dicionario = new DicionarioOracle(DB::connection((string) config('extrator.erp.conexao')), config('extrator.estudo.esquema'));

            $tabelas = [];
            foreach (array_unique(array_merge(...array_values($blocos ?: [[]]))) as $t) {
                $this->line("Lendo {$t}...");
                $tabelas[$t] = $dicionario->tabela($t, $amostra);
            }
            $procuras = [];
            foreach ($procurar as $trecho) {
                $this->line("Procurando \"{$trecho}\"...");
                $procuras[strtoupper($trecho)] = $dicionario->procurar($trecho);
            }
        } catch (Throwable $e) {
            $this->error('Não deu para ler o ERP: '.$e->getMessage());

            return self::FAILURE;
        }

        $arquivo = (string) ($this->option('saida') ?: rtrim((string) config('extrator.estado'), '/\\').'/estrutura-'.now()->format('Ymd-His').'.md');
        if (! is_dir(dirname($arquivo))) {
            mkdir(dirname($arquivo), 0775, true);
        }
        file_put_contents($arquivo, RelatorioEstrutura::markdown($blocos, $tabelas, $procuras, now()->format('d/m/Y H:i')));

        $achadas = count(array_filter($tabelas));
        $this->info("{$achadas} de ".count($tabelas).' tabelas encontradas. Relatório: '.$arquivo);

        return self::SUCCESS;
    }
}
