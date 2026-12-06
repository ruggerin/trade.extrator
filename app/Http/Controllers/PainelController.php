<?php

namespace App\Http\Controllers;

use App\Painel\AcessoPainel;
use App\Painel\Agenda;
use App\Painel\RegistroExecucoes;
use App\Sincronizacao\Estado;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * Painel mínimo do extrator: a agenda (última e próxima execução, atraso, trava presa), as últimas
 * execuções com o resumo, a marca de cada rota e a contagem de recusados. A única ação é destravar.
 */
class PainelController extends Controller
{
    public function inicio(): View
    {
        $registro = RegistroExecucoes::daConfiguracao();
        $estado = Estado::daConfiguracao();
        $tarefas = (new Agenda($registro))->tarefas();
        $execucoes = $registro->todas();

        return view('painel.inicio', [
            'tarefas' => $tarefas,
            'execucoes' => array_slice(RegistroExecucoes::agrupar($execucoes), 0, 50),
            'marcas' => $estado->marcas(),
            'recusados' => $estado->contagemRecusados(7),
            'problemas' => $this->problemas($tarefas, $execucoes),
            'perfil' => (string) config('extrator.perfil'),
            'horus' => parse_url((string) config('extrator.horus.url'), PHP_URL_HOST) ?: '—',
            'gravaPedidos' => (bool) config('extrator.pedidos_venda.gravar'),
        ]);
    }

    public function destravar(Request $request, string $chave): RedirectResponse
    {
        $ok = (new Agenda(RegistroExecucoes::daConfiguracao()))->destravar($chave);
        if ($ok) {
            Log::warning('[painel] trava solta à mão', ['tarefa' => $chave, 'ip' => $request->ip()]);
        }

        return redirect()->route('painel')->with('aviso', $ok
            ? 'Trava solta. A tarefa roda no próximo horário dela.'
            : 'Tarefa não encontrada na agenda.');
    }

    public function entrar(): View
    {
        return view('painel.entrar', [
            'comUsuarios' => AcessoPainel::temUsuarios(),
            'comEmergencia' => AcessoPainel::senhaDeEmergencia() !== null,
        ]);
    }

    /**
     * Com e-mail: usuário do painel. Sem e-mail: a `PAINEL_SENHA` (acesso de emergência).
     * 5 tentativas por minuto por e-mail e IP.
     */
    public function autenticar(Request $request): RedirectResponse
    {
        $email = mb_strtolower(trim((string) $request->input('email')));
        $senha = (string) $request->input('senha');
        $chave = 'painel-login:'.$email.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($chave, 5)) {
            return back()->withInput(['email' => $email])
                ->withErrors(['senha' => 'Muitas tentativas. Espere '.RateLimiter::availableIn($chave).' s.']);
        }

        $ok = $email !== ''
            ? AcessoPainel::temUsuarios() && Auth::attempt(['email' => $email, 'password' => $senha])
            : AcessoPainel::senhaDeEmergencia() !== null && hash_equals(AcessoPainel::senhaDeEmergencia(), $senha);

        if (! $ok) {
            RateLimiter::hit($chave, 60);

            return back()->withInput(['email' => $email])
                ->withErrors(['senha' => $email !== '' ? 'E-mail ou senha incorretos.' : 'Senha incorreta.']);
        }

        RateLimiter::clear($chave);
        $request->session()->regenerate();
        if ($email === '') {
            $request->session()->put('painel.emergencia', true);
            Log::warning('[painel] entrada com a PAINEL_SENHA', ['ip' => $request->ip()]);
        }

        return redirect()->intended(route('painel'));
    }

    public function sair(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('painel.entrar');
    }

    /**
     * O que merece atenção, em ordem de gravidade, para a faixa do topo.
     *
     * @return list<string>
     */
    private function problemas(array $tarefas, array $execucoes): array
    {
        $problemas = [];
        foreach ($tarefas as $t) {
            if ($t['trava_presa']) {
                $problemas[] = "{$t['descricao']}: travada. O agendador está pulando essa tarefa. Use \"Destravar\".";
            } elseif ($t['atrasada']) {
                $problemas[] = "{$t['descricao']}: não rodou às {$t['previsto']->format('H:i')}. Conferir se o agendador (schedule:run) está ligado.";
            } elseif (($t['ultima']['situacao'] ?? null) === 'falhou') {
                $problemas[] = "{$t['descricao']}: a última execução falhou. Ver o resumo abaixo.";
            }
        }
        if (! $execucoes) {
            $problemas[] = 'Nenhuma execução registrada ainda. O histórico começa na próxima execução do agendador.';
        }

        return $problemas;
    }
}
