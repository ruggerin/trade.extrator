<?php

namespace App\Http\Controllers;

use App\Console\Commands\SincronizarCommand;
use App\Models\McpAdminLog;
use App\Painel\AcessoPainel;
use App\Sincronizacao\EnvioPedidos;
use App\Sincronizacao\ProcessamentoOcupado;
use App\Sincronizacao\RegrasProcessamento;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

/**
 * Pedidos do Horus parados na fila do Winthor e o botão que os importa (tarefa #529). A tela lê o
 * Horus e o Oracle na hora; o botão chama a mesma etapa do horus:processar-pedidos --forcar e fica
 * na auditoria do painel. Só aparece com ERP_GRAVAR_PEDIDOS e ERP_PEDIDOS_PROCESSAR ligados.
 */
class PedidosPainelController extends Controller
{
    public function index(): View
    {
        $envio = $this->envio();
        $parados = [];
        $erro = null;
        try {
            foreach ($envio->paradosNaFila() as $linha) {
                $parados[] = $linha;
            }
        } catch (Throwable $e) {
            $erro = SincronizarCommand::semCredenciais($e->getMessage());
        }

        return view('painel.pedidos', [
            'parados' => $parados,
            'erro' => $erro,
            'regras' => $envio->regrasProcessamento(),
            'podeProcessar' => AcessoPainel::admin(),
        ]);
    }

    public function processar(Request $request): RedirectResponse
    {
        abort_unless(AcessoPainel::admin(), 403, 'Só administradores do painel processam pedidos no Winthor.');
        $numero = filled($request->input('numero')) ? (int) $request->input('numero') : null;

        try {
            $resultado = $this->envio()->processar(false, $numero, true);
        } catch (ProcessamentoOcupado $e) {
            return redirect()->route('painel.pedidos')->with('aviso', $e->getMessage());
        } catch (Throwable $e) {
            $mensagem = SincronizarCommand::semCredenciais($e->getMessage());
            Log::error('[painel] processar pedidos falhou', ['erro' => $mensagem]);

            return redirect()->route('painel.pedidos')->with('aviso', "Falhou: {$mensagem}");
        }

        $alvo = $numero !== null ? "pedido {$numero}" : 'fila';
        Log::warning('[painel] pedidos processados à mão', ['alvo' => $alvo, 'quem' => AcessoPainel::quem(), 'resumo' => $resultado->resumo()]);
        try {
            McpAdminLog::registrar('pedidos.processar', $alvo, ['resumo' => $resultado->resumo(), 'erros' => $resultado->erros]);
        } catch (Throwable $e) {
            report($e);
        }

        $aviso = $resultado->lidos === 0
            ? 'Nada a processar: o pedido já saiu da fila pendente.'
            : $resultado->resumo().($resultado->erros ? '. '.implode(' · ', $resultado->erros) : '');

        return redirect()->route('painel.pedidos')->with('aviso', $aviso);
    }

    private function envio(): EnvioPedidos
    {
        abort_unless(config('extrator.pedidos_venda.gravar') && RegrasProcessamento::daConfiguracao()->ligado(), 404);

        return EnvioPedidos::daConfiguracao();
    }
}
