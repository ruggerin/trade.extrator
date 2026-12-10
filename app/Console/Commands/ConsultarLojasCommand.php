<?php

namespace App\Console\Commands;

use App\Erp\ConsultaLojaErp;
use App\Horus\ClienteHorus;
use App\Horus\ErroHorus;
use App\Sincronizacao\ConsultaLojas;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `php artisan horus:consultar-lojas` — "Completar pelo ERP" do admin do Horus (docs/165 no
 * repositório do Horus): lê a fila de consultas, faz um SELECT por código no Winthor e devolve os dados
 * do cliente. Só leitura no ERP; quem grava na loja é a pessoa, no admin.
 *
 * Desligado até `ERP_CONSULTAR_LOJAS=true`. `--simular` funciona desligado: lê a fila sem reservar,
 * consulta o Winthor, mostra só os nomes dos campos e manda o retorno com dry_run.
 *
 * Sai com erro (o painel e o monitor avisam) em 401/403 do Horus, Oracle fora do ar na rodada inteira
 * ou Horus fora depois das tentativas. Fila vazia não escreve nada no log (o painel tira a execução
 * do histórico, ver RegistroExecucoes::SO_COM_ATIVIDADE).
 */
class ConsultarLojasCommand extends Command
{
    protected $signature = 'horus:consultar-lojas {--simular : lê a fila sem reservar e valida a resposta no Horus sem gravar}';

    protected $description = 'Responde as consultas de loja do admin do Horus ("Completar pelo ERP") com o cadastro do cliente no ERP';

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');
        if (! $simular && ! config('extrator.consulta_lojas.ligado')) {
            $this->line('Consulta de lojas no ERP desligada (ERP_CONSULTAR_LOJAS).');

            return self::SUCCESS;
        }

        try {
            $consultas = new ConsultaLojas(ClienteHorus::daConfiguracao(), app(ConsultaLojaErp::class), (int) config('extrator.consulta_lojas.limite', 20), (int) config('extrator.consulta_lojas.tentativas', 1));
            $resultado = $consultas->processar($simular);
        } catch (ErroHorus $e) {
            $mensagem = in_array($e->status, [401, 403], true)
                ? "Horus {$e->status}: Conferir o token e o escopo consultas_loja:escrever no admin."
                : $e->getMessage();
            $this->error("consultas de loja: {$mensagem}");
            Log::error('[extrator] consultas de loja falharam', ['erro' => $mensagem]);

            return self::FAILURE;
        } catch (Throwable $e) {
            $mensagem = SincronizarCommand::semCredenciais($e->getMessage());
            $this->error("consultas de loja: {$mensagem}");
            Log::error('[extrator] consultas de loja falharam', ['erro' => $mensagem]);

            return self::FAILURE;
        }

        if ($resultado->lidas === 0) {
            $this->line('Nenhuma consulta de loja na fila.');

            return self::SUCCESS;
        }

        // Só nomes de campo e uuid (docs/165 §6.5): os valores são dado de cliente.
        foreach ($resultado->simulacao as $s) {
            $campos = $s['campos'] ? ' — campos: '.implode(', ', $s['campos']) : '';
            $this->line("  {$s['uuid']}: {$s['situacao']}{$campos}");
        }
        $this->info($resultado->resumo());
        Log::info('[extrator] '.$resultado->resumo());
        foreach (array_slice($resultado->recusadas, 0, 5) as $r) {
            $this->warn("  {$r['uuid']}: {$r['mensagem']}");
        }
        if ($resultado->recusadas) {
            Log::warning('[extrator] consultas de loja recusadas pelo Horus: '.implode(', ', array_map(fn ($r) => (string) $r['uuid'], $resultado->recusadas)));
        }

        if ($resultado->erpIndisponivel !== null) {
            $mensagem = "Nenhuma consulta leu o ERP ({$resultado->erpIndisponivel}). Conferir a conexão com o Oracle e a consulta-loja.sql.";
            $this->error("consultas de loja: {$mensagem}");
            Log::error('[extrator] consultas de loja falharam', ['erro' => $mensagem]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
