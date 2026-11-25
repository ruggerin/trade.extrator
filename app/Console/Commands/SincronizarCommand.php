<?php

namespace App\Console\Commands;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Horus\ErroHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `php artisan horus:sincronizar` — manda o ERP para o Horus, rota a rota, na ordem da carga.
 *
 *   horus:sincronizar                     todas as rotas, só o que mudou
 *   horus:sincronizar lojas produtos      só essas
 *   horus:sincronizar --grupo=comercial   um grupo do config (cadastros, comercial, pedidos)
 *   horus:sincronizar --completa          ignora a marca (carga inteira)
 *   horus:sincronizar --simular           dry_run: valida no Horus sem gravar nada
 *
 * Uma rota que falha (ERP fora, 401/403, tentativas esgotadas) não impede as outras; o comando
 * termina com erro para o agendador/monitor avisar.
 */
class SincronizarCommand extends Command
{
    protected $signature = 'horus:sincronizar {rotas?* : rotas na ordem desejada; vazio = todas}
        {--grupo= : cadastros, comercial ou pedidos}
        {--completa : manda tudo, ignorando a última extração}
        {--simular : valida no Horus sem gravar}';

    protected $description = 'Envia os dados do ERP para o Horus (API de integração)';

    public function handle(FonteErp $fonte): int
    {
        try {
            $sincronizador = new Sincronizador($fonte, ClienteHorus::daConfiguracao(), Estado::daConfiguracao(), (array) config('extrator.rotas'));
        } catch (ErroHorus $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rotas = $this->rotasPedidas($sincronizador->rotasConhecidas());
        if ($rotas === null) {
            return self::INVALID;
        }

        $falhou = false;
        foreach ($rotas as $rota) {
            try {
                $resultado = $sincronizador->sincronizar($rota, (bool) $this->option('completa'), (bool) $this->option('simular'));
                $this->info($resultado->resumo());
                Log::info('[extrator] '.$resultado->resumo());
                foreach (array_slice($resultado->recusados, 0, 5) as $r) {
                    $this->warn("  {$r['codigo']}: {$r['mensagem']}");
                }
            } catch (Throwable $e) {
                $falhou = true;
                $this->error("{$rota}: {$e->getMessage()}");
                Log::error("[extrator] {$rota} falhou", ['erro' => $e->getMessage()]);
            }
        }

        return $falhou ? self::FAILURE : self::SUCCESS;
    }

    /** @param  list<string>  $conhecidas  @return list<string>|null */
    private function rotasPedidas(array $conhecidas): ?array
    {
        $pedidas = (array) $this->argument('rotas');
        if ($grupo = $this->option('grupo')) {
            $pedidas = (array) config("extrator.grupos.{$grupo}", []);
            if (! $pedidas) {
                $this->error("Grupo desconhecido: {$grupo}.");

                return null;
            }
        }
        $desconhecidas = array_diff($pedidas, $conhecidas);
        if ($desconhecidas) {
            $this->error('Rota(s) desconhecida(s): '.implode(', ', $desconhecidas).'. Conhecidas: '.implode(', ', $conhecidas).'.');

            return null;
        }

        // Sempre na ordem da carga (config), mesmo que pedidas fora de ordem.
        return $pedidas ? array_values(array_intersect($conhecidas, $pedidas)) : $conhecidas;
    }
}
