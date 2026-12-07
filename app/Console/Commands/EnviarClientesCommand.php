<?php

namespace App\Console\Commands;

use App\Erp\Winthor\ClientesWinthor;
use App\Horus\ClienteHorus;
use App\Sincronizacao\EnvioClientes;
use App\Sincronizacao\Estado;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `php artisan horus:enviar-clientes` — clientes novos pedidos pelo vendedor no Horus para a fila de
 * clientes do Winthor (PCCLIENTFV) e o código do cliente de volta (App\Sincronizacao\EnvioClientes,
 * docs/143 no repositório do Horus).
 *
 * Desligado até `ERP_GRAVAR_CLIENTES=true`, que só se liga depois de validar a PCCLIENTFV na base
 * (resources/sql/winthor/cliente-fv, "A VALIDAR NO WINTHOR") com um usuário Oracle com INSERT nela.
 * `--simular` funciona desligado: monta os valores e mostra o primeiro, sem gravar no Winthor, e o
 * retorno vai ao Horus com dry_run.
 */
class EnviarClientesCommand extends Command
{
    protected $signature = 'horus:enviar-clientes {--simular : monta e valida sem gravar no ERP nem no Horus}';

    protected $description = 'Envia os clientes novos do Horus ao ERP e devolve o código do cliente';

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');
        if (! $simular && ! config('extrator.clientes_novos.gravar')) {
            $this->line('Envio de clientes novos ao ERP desligado (ERP_GRAVAR_CLIENTES). Use --simular para conferir.');

            return self::SUCCESS;
        }

        try {
            $envio = new EnvioClientes(ClienteHorus::daConfiguracao(), ClientesWinthor::daConfiguracao(), Estado::daConfiguracao(), (string) config('app.timezone'));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $falhou = false;
        foreach (['enviar', 'acompanhar', 'remover'] as $etapa) {
            try {
                $resultado = $envio->{$etapa}($simular);
                $this->info($resultado->resumo());
                Log::info('[extrator] '.$resultado->resumo());
                if ($simular && $resultado->exemplos) {
                    $this->line(json_encode($resultado->exemplos[0], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                }
                foreach (array_slice($resultado->retorno?->recusados ?? [], 0, 5) as $r) {
                    $this->warn("  {$r['codigo']}: {$r['mensagem']}");
                }
            } catch (Throwable $e) {
                $falhou = true;
                $this->error("clientes novos ({$etapa}): {$e->getMessage()}");
                Log::error("[extrator] clientes novos ({$etapa}) falhou", ['erro' => $e->getMessage()]);
            }
        }

        return $falhou ? self::FAILURE : self::SUCCESS;
    }
}
