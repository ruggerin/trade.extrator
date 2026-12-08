<?php

namespace App\Console\Commands;

use App\Sincronizacao\EnvioPedidos;
use App\Sincronizacao\ProcessamentoOcupado;
use App\Sincronizacao\RegrasProcessamento;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `php artisan horus:processar-pedidos` — importa no Winthor os pedidos do Horus parados na fila
 * PCPEDCFV (tarefa #529), chamando a procedure de importação um pedido por vez. É o caminho manual
 * (ERP_PEDIDOS_PROCESSAR=manual) e a reserva do automático; o painel faz o mesmo pelo botão.
 *
 * --pedido=N  só o pedido N do Horus (NUMPEDRCA na fila)
 * --forcar    ignora a carência e o limite de tentativas (ação de uma pessoa)
 * --simular   lista o que seria processado, sem chamar o Winthor
 * --parados=M não processa: conta os pedidos parados há mais de M minutos e sai com erro se houver
 *             (para o monitoramento: cron no servidor + push no Uptime Kuma)
 */
class ProcessarPedidosCommand extends Command
{
    protected $signature = 'horus:processar-pedidos
        {--pedido= : só este número de pedido do Horus}
        {--forcar : ignora a carência e o limite de tentativas}
        {--simular : lista sem chamar o Winthor}
        {--parados= : só conta os parados há mais de N minutos (monitoramento)}';

    protected $description = 'Importa no Winthor os pedidos do Horus parados na fila';

    public function handle(): int
    {
        if (! config('extrator.pedidos_venda.gravar')) {
            $this->line('Envio de pedidos ao ERP desligado (ERP_GRAVAR_PEDIDOS).');

            return self::SUCCESS;
        }
        if (! RegrasProcessamento::daConfiguracao()->ligado()) {
            $this->line('Processamento da fila desligado (ERP_PEDIDOS_PROCESSAR=desligado).');

            return self::SUCCESS;
        }
        try {
            $envio = EnvioPedidos::daConfiguracao();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $numero = filled($this->option('pedido')) ? (int) $this->option('pedido') : null;
        try {
            if ($this->option('parados') !== null) {
                return $this->parados($envio, max(0, (int) $this->option('parados')));
            }
            $resultado = $envio->processar((bool) $this->option('simular'), $numero, (bool) $this->option('forcar'));
        } catch (ProcessamentoOcupado $e) {
            $this->warn($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $mensagem = SincronizarCommand::semCredenciais($e->getMessage());
            $this->error("pedidos (processar): {$mensagem}");
            Log::error('[extrator] pedidos (processar) falhou', ['erro' => $mensagem]);

            return self::FAILURE;
        }

        $this->info($resultado->resumo());
        Log::info('[extrator] '.$resultado->resumo().' (comando)');
        foreach ($resultado->exemplos as $e) {
            $this->line("  pedido {$e['numero']} · RCA {$e['rca']} · na fila há ".($e['na_fila_ha_min'] ?? '?').' min');
        }
        foreach ($resultado->erros as $erro) {
            $this->warn("  {$erro}");
        }

        return $resultado->semResultado ? self::FAILURE : self::SUCCESS;
    }

    private function parados(EnvioPedidos $envio, int $minutos): int
    {
        $parados = [];
        foreach ($envio->paradosNaFila() as ['pedido' => $p, 'fila' => $f]) {
            if ($f['idade_min'] === null || $f['idade_min'] >= $minutos) {
                $parados[] = "{$p['numero']} ({$f['idade_min']} min)";
            }
        }
        $this->line(count($parados).' pedido(s) parado(s) na fila há mais de '.$minutos.' min'.($parados ? ': '.implode(', ', array_slice($parados, 0, 10)) : ''));

        return $parados ? self::FAILURE : self::SUCCESS;
    }
}
