<?php

namespace App\Console\Commands;

use App\Sincronizacao\AcompanhamentoIncompleto;
use App\Sincronizacao\EnvioPedidos;
use App\Sincronizacao\ProcessamentoOcupado;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `php artisan horus:enviar-pedidos` — pedidos de venda do Horus para a fila do Winthor e a
 * situação de volta (App\Sincronizacao\EnvioPedidos).
 *
 * Desligado até `ERP_GRAVAR_PEDIDOS=true`, que só se liga com um usuário Oracle com INSERT na
 * PCPEDCFV/PCPEDIFV e depois de homologar. `--simular` funciona desligado: monta as linhas e mostra
 * a primeira, sem gravar no Winthor, e o retorno vai ao Horus com dry_run.
 *
 * Com `ERP_PEDIDOS_ACOMPANHAMENTO=true`, uma terceira etapa manda as críticas e as faltas/cortes
 * por item dos pedidos importados (docs/141).
 *
 * Com `ERP_PEDIDOS_PROCESSAR=automatico`, entre enviar e acompanhar os pedidos parados na fila são
 * importados no Winthor (tarefa #529; manual: horus:processar-pedidos e o painel).
 */
class EnviarPedidosCommand extends Command
{
    protected $signature = 'horus:enviar-pedidos {--simular : monta e valida sem gravar no ERP nem no Horus}';

    protected $description = 'Envia os pedidos de venda do Horus ao ERP e devolve a situação';

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');
        if (! $simular && ! config('extrator.pedidos_venda.gravar')) {
            $this->line('Envio de pedidos ao ERP desligado (ERP_GRAVAR_PEDIDOS). Use --simular para conferir.');

            return self::SUCCESS;
        }

        try {
            $envio = EnvioPedidos::daConfiguracao();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $acompanhamento = (bool) config('extrator.pedidos_venda.acompanhamento');
        // Processar vem antes de acompanhar e já manda o IMPORTADO (ou a crítica) do que importou.
        // O pedido gravado agora espera a carência e entra na próxima execução.
        $processar = $envio->regrasProcessamento()->automatico();

        $falhou = false;
        foreach (array_filter(['enviar', $processar ? 'processar' : null, 'acompanhar', $acompanhamento ? 'acompanhamento' : null]) as $etapa) {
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
                foreach (array_slice($resultado->erros, 0, 5) as $erro) {
                    $this->warn("  {$erro}");
                    Log::warning("[extrator] pedidos ({$etapa}): {$erro}");
                }
            } catch (ProcessamentoOcupado $e) {
                // O painel ou o comando manual está processando: fica para a próxima execução.
                $this->line("pedidos ({$etapa}): {$e->getMessage()}");
            } catch (Throwable $e) {
                $falhou = true;
                // Sem a mensagem crua do driver Oracle (pode ter a conexão e a senha).
                $mensagem = $e instanceof AcompanhamentoIncompleto ? $e->getMessage() : SincronizarCommand::semCredenciais($e->getMessage());
                $this->error("pedidos ({$etapa}): {$mensagem}");
                Log::error("[extrator] pedidos ({$etapa}) falhou", ['erro' => $mensagem]);
            }
        }

        return $falhou ? self::FAILURE : self::SUCCESS;
    }
}
